<?php

namespace App\Http\Controllers;

use App\Models\Orden;
use App\Models\User;
use App\Services\OrdenDestinoService;
use App\Services\ServicioColaboracionService;
use App\Services\TableroDeliveryService;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TableroDeliveryController extends Controller
{
    public function index(Request $request, TableroDeliveryService $delivery): JsonResponse
    {
        $mesero = $request->user('api');
        $delivery->verificarMesero($mesero);
        $fecha = $request->validate(['fecha' => ['required', 'date_format:Y-m-d']])['fecha'];
        $ubicaciones = DB::table('servicio_delivery_ubicaciones')->where('mesero_id', $mesero->id)
            ->orderBy('id')->get(['id', 'nombre']);
        $ordenes = $delivery->pedidos($mesero, $fecha)
            ->with(['cliente:id,nombre,direccion', 'detalles:id,orden_id,destino_entrega,producto_id,cantidad',
                'detalles.producto:id,nombre', 'detalles.historialCambios.user:id,name', 'asignacionesServicio'])
            ->withSum('pagos as pagado_neto', 'monto_pagado')->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn (Orden $orden) => $delivery->esResponsable($orden, $mesero));
        $tarjetas = DB::table('servicio_delivery_tarjetas')->whereIn('orden_id', $ordenes->modelKeys())->get()->keyBy('orden_id');
        $comentarios = DB::table('servicio_delivery_comentarios')->whereIn('orden_id', $ordenes->modelKeys())
            ->orderBy('created_at')->orderBy('id')->get(['orden_id', 'id', 'texto'])->groupBy('orden_id');
        $destinos = app(OrdenDestinoService::class);
        $colaboracion = app(ServicioColaboracionService::class);
        $pedidos = $ordenes->map(function (Orden $orden) use ($tarjetas, $ubicaciones, $comentarios, $destinos, $colaboracion) {
            $tarjeta = $tarjetas->get($orden->id);
            $ubicacion = $tarjeta?->ubicacion_id;
            $saldo = round(max(0, (float) $orden->total - (float) $orden->pagado_neto), 2);

            return [
                'id' => (int) $orden->id,
                'numero_orden' => (int) $orden->numero_orden,
                'cliente' => $orden->cliente?->nombre,
                'direccion' => $orden->cliente?->direccion,
                'saldo' => $saldo,
                'pago' => $saldo <= 0 ? 'pagado' : ((float) $orden->pagado_neto > 0 ? 'parcial' : 'pendiente'),
                'ubicacion_id' => $ubicacion !== null && $ubicaciones->contains('id', $ubicacion) ? (int) $ubicacion : null,
                'platos_devueltos' => (bool) $tarjeta?->platos_devueltos,
                'comentarios' => $comentarios->get($orden->id, collect())->map(fn ($nota) => [
                    'id' => $nota->id, 'texto' => $nota->texto,
                ])->values(),
                'resumen_productos' => $this->resumirProductos($orden, $destinos, $colaboracion),
            ];
        })->sortBy(fn (array $pedido) => $tarjetas->get($pedido['id'])?->posicion ?? PHP_INT_MAX)->values();

        return response()->json(['ubicaciones' => $ubicaciones, 'pedidos' => $pedidos])
            ->header('Cache-Control', 'no-store');
    }

    public function sincronizar(Request $request, TableroDeliveryService $delivery): JsonResponse
    {
        $mesero = $request->user('api');
        $delivery->verificarMesero($mesero);
        $cabecera = $request->validate([
            'id' => ['required', 'uuid'],
            'tipo' => ['required', 'in:ubicacion,renombrar,mover,ordenar,platos,comentario'],
        ]);
        $datos = $request->validate(match ($cabecera['tipo']) {
            'ubicacion' => ['nombre' => ['required', 'string', 'max:60']],
            'renombrar' => ['ubicacion_id' => ['required', 'integer'], 'nombre' => ['required', 'string', 'max:60']],
            'ordenar' => [
                'orden_id' => ['required', 'integer'], 'ubicacion_id' => ['present', 'nullable', 'integer'],
                'antes_de' => ['present', 'nullable', 'integer', 'different:orden_id'],
                'fecha' => ['required', 'date_format:Y-m-d'],
            ],
            'mover' => ['orden_id' => ['required', 'integer'], 'ubicacion_id' => ['present', 'nullable', 'integer']],
            'platos' => ['orden_id' => ['required', 'integer'], 'platos_devueltos' => ['required', 'boolean']],
            'comentario' => ['orden_id' => ['required', 'integer'], 'texto' => ['required', 'string', 'max:500']],
        });

        $resultado = DB::transaction(function () use ($cabecera, $datos, $delivery, $mesero) {
            // Serializa los reintentos de la misma cuenta. El recibo se confirma con el cambio.
            $actual = User::query()->lockForUpdate()->findOrFail($mesero->id);
            $delivery->verificarMesero($actual);
            ksort($datos);
            $huella = hash('sha256', json_encode([$cabecera['tipo'], $datos], JSON_THROW_ON_ERROR));
            $anterior = DB::table('servicio_delivery_operaciones')->where('mesero_id', $actual->id)
                ->where('operacion_id', $cabecera['id'])->first();
            if ($anterior) {
                abort_unless($anterior->huella === $huella, 409, 'Ese identificador corresponde a un cambio distinto.');
                return json_decode($anterior->resultado, true, flags: JSON_THROW_ON_ERROR);
            }

            if ($cabecera['tipo'] === 'ubicacion') {
                DB::table('servicio_delivery_ubicaciones')->insertOrIgnore([
                    'mesero_id' => $actual->id, 'nombre' => $datos['nombre'], 'created_at' => now(), 'updated_at' => now(),
                ]);
                $ubicacion = DB::table('servicio_delivery_ubicaciones')->where('mesero_id', $actual->id)
                    ->where('nombre', $datos['nombre'])->first(['id', 'nombre']);
                abort_unless($ubicacion, 422, 'No se pudo crear la ubicación.');
                $resultado = ['ubicacion' => $ubicacion];
            } elseif ($cabecera['tipo'] === 'renombrar') {
                $ubicacion = $this->ubicacionDelMesero($actual->id, $datos['ubicacion_id']);
                abort_unless($ubicacion->exists(), 404, 'Ya no existe esa ubicación.');
                try {
                    $ubicacion->update(['nombre' => $datos['nombre'], 'updated_at' => now()]);
                } catch (UniqueConstraintViolationException) {
                    abort(422, 'Ya existe una ubicación con ese nombre.');
                }
                $resultado = ['guardado' => true];
            } else {
                $orden = Orden::query()->lockForUpdate()->findOrFail($datos['orden_id']);
                $delivery->verificarPedido($orden, $actual);
                if ($cabecera['tipo'] === 'comentario') {
                    DB::table('servicio_delivery_comentarios')->insert([
                        'id' => $cabecera['id'], 'orden_id' => $orden->id, 'mesero_id' => $actual->id,
                        'texto' => $datos['texto'], 'created_at' => now(),
                    ]);
                } elseif ($cabecera['tipo'] === 'ordenar') {
                    $this->ordenarTarjeta($orden, $actual, $datos, $delivery);
                } else {
                    unset($datos['orden_id']);
                    $this->guardarTarjeta($orden->id, $actual->id, $datos);
                }
                $resultado = ['guardado' => true];
            }

            DB::table('servicio_delivery_operaciones')->insert([
                'mesero_id' => $actual->id, 'operacion_id' => $cabecera['id'],
                'huella' => $huella, 'resultado' => json_encode($resultado, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);

            return $resultado;
        }, 3);

        return response()->json($resultado)->header('Cache-Control', 'no-store');
    }

    public function crearUbicacion(Request $request, TableroDeliveryService $delivery): JsonResponse
    {
        $mesero = $request->user('api');
        $delivery->verificarMesero($mesero);
        $nombre = $request->validate(['nombre' => ['required', 'string', 'max:60']])['nombre'];
        $ubicacion = DB::table('servicio_delivery_ubicaciones')->insertOrIgnore([
            'mesero_id' => $mesero->id, 'nombre' => $nombre, 'created_at' => now(), 'updated_at' => now(),
        ]);

        abort_unless($ubicacion === 1, 422, 'Ya existe una ubicación con ese nombre.');

        return response()->json(['mensaje' => 'Ubicación creada.'], 201);
    }

    public function actualizarTarjeta(Request $request, int $orden, TableroDeliveryService $delivery): JsonResponse
    {
        $datos = $request->validate([
            'ubicacion_id' => ['sometimes', 'nullable', 'integer'],
            'platos_devueltos' => ['sometimes', 'required', 'boolean'],
        ]);
        abort_if($datos === [], 422, 'Indica qué deseas cambiar.');
        $mesero = $request->user('api');
        $delivery->verificarMesero($mesero);

        DB::transaction(function () use ($orden, $delivery, $mesero, $datos) {
            $actual = User::query()->lockForUpdate()->findOrFail($mesero->id);
            $pedido = Orden::query()->lockForUpdate()->findOrFail($orden);
            $delivery->verificarPedido($pedido, $actual);
            $this->guardarTarjeta($orden, $actual->id, $datos);
        }, 3);

        return response()->json(null, 204);
    }

    private function ubicacionDelMesero(int $mesero, int $ubicacion): Builder
    {
        return DB::table('servicio_delivery_ubicaciones')->where('mesero_id', $mesero)->where('id', $ubicacion);
    }

    private function ordenarTarjeta(Orden $orden, User $mesero, array $datos, TableroDeliveryService $delivery): void
    {
        $ubicacion = $datos['ubicacion_id'] === null ? null : (int) $datos['ubicacion_id'];
        $this->verificarUbicacion($mesero->id, $ubicacion);
        $pedidos = $delivery->pedidos($mesero, $datos['fecha'])
            ->with(['detalles', 'asignacionesServicio'])->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn (Orden $pedido) => $delivery->esResponsable($pedido, $mesero));
        abort_unless($pedidos->contains($orden), 422, 'El pedido ya no aparece en el tablero de esa fecha.');

        $tarjetas = DB::table('servicio_delivery_tarjetas')->whereIn('orden_id', $pedidos->modelKeys())
            ->get()->keyBy('orden_id');
        $ubicacionesPropias = DB::table('servicio_delivery_ubicaciones')->where('mesero_id', $mesero->id)
            ->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $lista = collect($pedidos->modelKeys())->filter(function (int $id) use ($orden, $ubicacion, $tarjetas, $ubicacionesPropias) {
            $actual = (int) $tarjetas->get($id)?->ubicacion_id;
            // Una ubicación de otro mesero (por reasignación) se presenta como «Sin ubicación».
            $actual = $ubicacionesPropias->has($actual) ? $actual : null;
            return $id !== (int) $orden->id && $actual === $ubicacion;
        })->sortBy(fn (int $id) => $tarjetas->get($id)?->posicion ?? PHP_INT_MAX)->values()->all();

        $indice = $datos['antes_de'] === null ? false : array_search((int) $datos['antes_de'], $lista, true);
        array_splice($lista, $indice === false ? count($lista) : $indice, 0, [(int) $orden->id]);
        $this->guardarTarjeta($orden->id, $mesero->id, ['ubicacion_id' => $ubicacion]);
        $cambios = [];
        $ahora = now();
        foreach ($lista as $posicion => $id) {
            if ($tarjetas->get($id)?->posicion !== $posicion || $id === (int) $orden->id) {
                $cambios[] = ['orden_id' => $id, 'posicion' => $posicion, 'created_at' => $ahora, 'updated_at' => $ahora];
            }
        }
        foreach (array_chunk($cambios, 200) as $lote) {
            DB::table('servicio_delivery_tarjetas')->upsert($lote, ['orden_id'], ['posicion', 'updated_at']);
        }
    }

    private function verificarUbicacion(int $mesero, ?int $ubicacion): void
    {
        abort_unless($ubicacion === null || $this->ubicacionDelMesero($mesero, $ubicacion)->exists(),
            422, 'Elige una de tus ubicaciones.');
    }

    private function guardarTarjeta(int $orden, int $mesero, array $datos): void
    {
        if (array_key_exists('ubicacion_id', $datos)) {
            $this->verificarUbicacion($mesero, $datos['ubicacion_id']);
            $datos['posicion'] = null;
        }
        DB::table('servicio_delivery_tarjetas')->upsert(
            [['orden_id' => $orden, ...$datos, 'created_at' => now(), 'updated_at' => now()]],
            ['orden_id'], [...array_keys($datos), 'updated_at']
        );
    }

    public function productos(Request $request, int $orden, TableroDeliveryService $delivery,
        OrdenDestinoService $destinos, ServicioColaboracionService $colaboracion): JsonResponse
    {
        $mesero = $request->user('api');
        $delivery->verificarMesero($mesero);
        $pedido = Orden::with(['asignacionesServicio', 'detalles.producto:id,nombre'])->findOrFail($orden);
        $delivery->verificarPedido($pedido, $mesero);

        $pedido->detalles->load('historialCambios.user:id,name');

        return response()->json($this->resumirProductos($pedido, $destinos, $colaboracion))->header('Cache-Control', 'no-store');
    }

    private function resumirProductos(Orden $pedido, OrdenDestinoService $destinos, ServicioColaboracionService $colaboracion): array
    {
        $predeterminado = $destinos->destinoPredeterminado($pedido);
        $detalles = $pedido->detalles->filter(fn ($detalle) => ($detalle->destino_entrega ?: $predeterminado) === 'delivery');
        $productos = $detalles->groupBy('producto_id')->map(fn ($filas, $id) => [
            'id' => (int) $id,
            'nombre' => $filas->first()->producto?->nombre ?? 'Producto',
            'cantidad' => (int) $filas->sum('cantidad'),
            'entregadas' => (int) $filas->sum(fn ($detalle) => $pedido->estado === 'entregado' || $colaboracion->estado($detalle)['servido']
                ? $detalle->cantidad : 0),
        ])->sortBy('nombre')->values();

        return [
            'productos' => $productos,
            'cantidad' => $productos->sum('cantidad'),
            'entregadas' => $productos->sum('entregadas'),
        ];
    }

    public function detalleCobro(Request $request, int $orden, TableroDeliveryService $delivery): JsonResponse
    {
        $mesero = $request->user('api');
        $delivery->verificarMesero($mesero);
        $pedido = Orden::with(['detalles' => fn ($q) => $q->withSum('opciones as extras', 'precio_extra'),
            'detalles.producto:id,nombre', 'pagos'])->findOrFail($orden);
        $delivery->verificarPedido($pedido, $mesero);

        return response()->json([
            'total' => (float) $pedido->total,
            'saldo' => round((float) $pedido->saldo_pendiente, 2),
            'efectivo_habilitado' => $delivery->cajaEfectivo() !== null,
            'productos' => $pedido->detalles->map(fn ($detalle) => [
                'id' => (int) $detalle->id,
                'producto' => $detalle->producto?->nombre ?? 'Producto',
                'cantidad' => (int) $detalle->cantidad,
                'precio' => round((float) $detalle->precio_unitario + (float) $detalle->extras, 2),
                'descuento' => (float) $detalle->descuento_unitario,
            ])->values(),
        ])->header('Cache-Control', 'no-store');
    }
}
