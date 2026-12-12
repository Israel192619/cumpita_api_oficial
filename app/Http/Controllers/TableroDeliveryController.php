<?php

namespace App\Http\Controllers;

use App\Models\CobroDeliveryOffline;
use App\Models\Orden;
use App\Models\User;
use App\Services\AnotacionesCobroDelivery;
use App\Services\ConfiguracionService;
use App\Services\OrdenDestinoService;
use App\Services\ServicioColaboracionService;
use App\Services\TableroDeliveryService;
use App\Services\UbicacionesDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TableroDeliveryController extends Controller
{
    public function __construct(private UbicacionesDeliveryService $ubicaciones) {}

    public function index(Request $request, TableroDeliveryService $delivery, ConfiguracionService $configuracion): JsonResponse
    {
        $mesero = $request->user('api');
        $delivery->verificarMesero($mesero);
        $fecha = $request->validate(['fecha' => ['required', 'date_format:Y-m-d']])['fecha'];
        $catalogo = $this->ubicaciones->paraFecha($mesero->id, $fecha);
        $recorridos = $this->ubicaciones->recorridosParaFecha($catalogo, $fecha);
        foreach ($catalogo as $ubicacion) {
            $ubicacion->recorrido = $recorridos->get($ubicacion->id);
        }
        $ubicaciones = $catalogo->filter(fn ($item) => !$item->archivada);
        $ordenes = $delivery->pedidos($mesero, $fecha)
            ->with(['cliente:id,nombre,direccion', 'detalles:id,orden_id,destino_entrega,producto_id,cantidad',
                'detalles.producto:id,nombre', 'detalles.historialCambios.user:id,name', 'asignacionesServicio'])
            ->withSum('pagos as pagado_neto', 'monto_pagado')->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn (Orden $orden) => $delivery->esResponsable($orden, $mesero));
        $tarjetas = DB::table('servicio_delivery_tarjetas')->whereIn('orden_id', $ordenes->modelKeys())->get()->keyBy('orden_id');
        $recuerdos = $this->ubicaciones->recuerdos($mesero->id, $fecha, $ordenes->pluck('cliente_id'));
        $anotaciones = app(AnotacionesCobroDelivery::class)->paraPedidos($mesero->id, $ordenes->modelKeys());
        $comentarios = DB::table('servicio_delivery_comentarios')->whereIn('orden_id', $ordenes->modelKeys())
            ->orderBy('created_at')->orderBy('id')->get(['orden_id', 'id', 'texto'])->groupBy('orden_id');
        $destinos = app(OrdenDestinoService::class);
        $colaboracion = app(ServicioColaboracionService::class);
        $pedidos = $ordenes->map(function (Orden $orden) use ($tarjetas, $ubicaciones, $catalogo, $recuerdos, $comentarios, $anotaciones, $destinos, $colaboracion) {
            $tarjeta = $tarjetas->get($orden->id);
            $ubicacion = $tarjeta?->ubicacion_id;
            $recuerdo = $this->recuerdoDeTarjeta($tarjeta, $catalogo) ?? $recuerdos->get($orden->cliente_id);
            $referencia = $catalogo->get($recuerdo?->ubicacion_id);
            $saldo = round(max(0, (float) $orden->total - (float) $orden->pagado_neto), 2);

            return [
                'id' => (int) $orden->id,
                'numero_orden' => (int) $orden->numero_orden,
                'cliente' => $orden->cliente?->nombre,
                'direccion' => $orden->cliente?->direccion,
                'saldo' => $saldo,
                'pago' => $saldo <= 0 ? 'pagado' : ((float) $orden->pagado_neto > 0 ? 'parcial' : 'pendiente'),
                'ubicacion_id' => $ubicacion !== null && $ubicaciones->has($ubicacion) ? (int) $ubicacion : null,
                'ubicacion_manual' => (bool) $tarjeta?->ubicacion_manual && ($ubicacion === null || $ubicaciones->has($ubicacion)),
                'ultima_ubicacion' => $referencia ? [
                    'id' => (int) $referencia->id, 'nombre' => $referencia->nombre,
                    'posicion' => $recuerdo->posicion === null ? null : (int) $recuerdo->posicion,
                    'archivada' => (bool) $referencia->archivada,
                ] : null,
                'anotacion_cobro' => $anotaciones->get($orden->id),
                'platos_devueltos' => (bool) $tarjeta?->platos_devueltos,
                'comentarios' => $comentarios->get($orden->id, collect())->map(fn ($nota) => [
                    'id' => $nota->id, 'texto' => $nota->texto,
                ])->values(),
                'resumen_productos' => $this->resumirProductos($orden, $destinos, $colaboracion),
            ];
        })->sortBy(fn (array $pedido) => $tarjetas->get($pedido['id'])?->posicion ?? PHP_INT_MAX)->values();

        // Conserva los cobros que requieren revisión aunque el mesero cambie de fecha.
        $cobros = CobroDeliveryOffline::query()->where('mesero_id', $mesero->id)
            ->where('estado', 'por_revisar')->orderBy('created_at')->get()
            ->map(fn (CobroDeliveryOffline $cobro) => $cobro->resumen());

        return response()->json([
            'ubicaciones' => $ubicaciones->values(), 'pedidos' => $pedidos, 'cobros_pendientes' => $cobros,
            'ultima_vez_activa' => $this->ultimaVezActiva($mesero),
            'origen_restaurante' => $configuracion->ubicacionRestaurante(),
            'ubicaciones_archivadas' => $catalogo->filter(fn ($item) => $item->archivada)->values(),
        ])
            ->header('Cache-Control', 'no-store');
    }

    public function sincronizar(Request $request, TableroDeliveryService $delivery): JsonResponse
    {
        $mesero = $request->user('api');
        $delivery->verificarMesero($mesero);
        $cabecera = $request->validate([
            'id' => ['required', 'uuid'],
            'tipo' => ['required', 'in:ubicacion,renombrar,eliminar_ubicacion,restaurar_ubicacion,recorrido_ubicacion,preferencia_ultima_vez,ultima_vez,mover,ordenar,ordenar_grupo,platos,comentario,anotacion_cobro'],
        ]);
        $datos = $request->validate(match ($cabecera['tipo']) {
            'ubicacion' => ['nombre' => ['required', 'string', 'max:60'], 'fecha' => ['sometimes', 'date_format:Y-m-d']],
            'renombrar' => ['ubicacion_id' => ['required', 'integer'], 'nombre' => ['required', 'string', 'max:60'],
                'fecha' => ['sometimes', 'date_format:Y-m-d']],
            'restaurar_ubicacion' => ['ubicacion_id' => ['required', 'integer'], 'fecha' => ['required', 'date_format:Y-m-d']],
            'recorrido_ubicacion' => [
                'ubicacion_id' => ['required', 'integer'], 'fecha' => ['required', 'date_format:Y-m-d'],
                'puntos' => ['present', 'array', 'list', 'max:200'], 'puntos.*' => ['required', 'array:latitud,longitud,es_origen_restaurante'],
                'puntos.*.latitud' => ['required', 'numeric', 'between:-85.051128,85.051128'],
                'puntos.*.longitud' => ['required', 'numeric', 'between:-180,180'],
                'puntos.*.es_origen_restaurante' => ['sometimes', 'boolean'],
            ],
            'preferencia_ultima_vez' => ['fecha' => ['required', 'date_format:Y-m-d'], 'activa' => ['required', 'boolean']],
            'ultima_vez' => ['fecha' => ['required', 'date_format:Y-m-d'], 'ordenes' => ['required', 'array', 'list', 'min:1'],
                'ordenes.*' => ['required', 'integer', 'distinct']],
            'eliminar_ubicacion' => [
                'ubicacion_id' => ['required', 'integer'], 'confirmado' => ['required', 'boolean'], 'fecha' => ['sometimes', 'date_format:Y-m-d'],
            ],
            'ordenar_grupo' => [
                'ordenes' => ['required', 'array', 'list', 'min:2'],
                'ordenes.*' => ['required', 'integer', 'distinct'],
                'ubicacion_id' => ['present', 'nullable', 'integer'],
                'antes_de' => ['present', 'nullable', 'integer'],
                'fecha' => ['required', 'date_format:Y-m-d'],
            ],
            'ordenar' => [
                'orden_id' => ['required', 'integer'], 'ubicacion_id' => ['present', 'nullable', 'integer'],
                'antes_de' => ['present', 'nullable', 'integer', 'different:orden_id'],
                'fecha' => ['required', 'date_format:Y-m-d'],
            ],
            'mover' => ['orden_id' => ['required', 'integer'], 'ubicacion_id' => ['present', 'nullable', 'integer']],
            'platos' => ['orden_id' => ['required', 'integer'], 'platos_devueltos' => ['required', 'boolean']],
            'anotacion_cobro' => [
                'revision_base' => ['present', 'nullable', 'uuid'],
                'orden_id' => ['required', 'integer'], 'recibido' => ['required', 'boolean'],
                'monto_centavos' => ['required', 'integer', 'min:0', 'max:9999999999'],
                'saldo_centavos' => ['required', 'integer', 'min:0', 'max:9999999999'],
            ],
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

            $fecha = $datos['fecha'] ?? today()->toDateString();
            if ($cabecera['tipo'] === 'ubicacion') {
                $resultado = ['ubicacion' => $this->ubicaciones->crear($actual->id, $fecha, $datos['nombre'])];
            } elseif (in_array($cabecera['tipo'], ['renombrar', 'eliminar_ubicacion', 'restaurar_ubicacion'], true)) {
                $this->cambiarUbicacion($actual, $fecha, $cabecera['tipo'], $datos, $delivery);
                $resultado = ['guardado' => true];
            } elseif ($cabecera['tipo'] === 'recorrido_ubicacion') {
                $this->ubicaciones->guardarRecorrido($actual->id, $datos['ubicacion_id'], $fecha, $datos['puntos']);
                $resultado = ['guardado' => true];
            } elseif ($cabecera['tipo'] === 'preferencia_ultima_vez') {
                $activa = (bool) $datos['activa'];
                DB::table('servicio_delivery_preferencias')->upsert(
                    [['mesero_id' => $actual->id, 'ultima_vez_activa' => $activa]], ['mesero_id'], ['ultima_vez_activa']
                );
                $resultado = ['ordenes_reiniciadas' => $activa ? [] : $this->reiniciarUbicacionesAutomaticas($actual, $fecha, $delivery)];
            } elseif ($cabecera['tipo'] === 'ultima_vez') {
                $resultado = ['ubicaciones_aplicadas' => $this->ultimaVezActiva($actual) ? $this->ultimaVez($actual, $datos, $delivery) : []];
            } elseif (in_array($cabecera['tipo'], ['ordenar', 'ordenar_grupo'], true)) {
                $ids = array_map('intval', $datos['ordenes'] ?? [$datos['orden_id']]);
                $ordenes = Orden::query()->whereKey($ids)->with(['detalles', 'asignacionesServicio'])
                    ->orderBy('id')->lockForUpdate()->get();
                abort_unless($ordenes->count() === count($ids), 404, 'Una ficha del grupo ya no está disponible.');
                foreach ($ordenes as $orden) {
                    $delivery->verificarPedido($orden, $actual);
                }
                $this->ordenarTarjetas($ids, $actual, $datos, $delivery);
                $resultado = ['guardado' => true];
            } else {
                $orden = Orden::query()->lockForUpdate()->findOrFail($datos['orden_id']);
                $delivery->verificarPedido($orden, $actual);
                if ($cabecera['tipo'] === 'anotacion_cobro') {
                    app(AnotacionesCobroDelivery::class)->guardar($orden, $actual->id, $cabecera['id'], $datos);
                } elseif ($cabecera['tipo'] === 'comentario') {
                    DB::table('servicio_delivery_comentarios')->insert([
                        'id' => $cabecera['id'], 'orden_id' => $orden->id, 'mesero_id' => $actual->id,
                        'texto' => $datos['texto'], 'created_at' => now(),
                    ]);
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
        DB::transaction(function () use ($mesero, $nombre) {
            User::query()->lockForUpdate()->findOrFail($mesero->id);
            $this->ubicaciones->crear($mesero->id, today()->toDateString(), $nombre, false);
        });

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

    private function cambiarUbicacion(User $mesero, string $fecha, string $tipo, array $datos, TableroDeliveryService $delivery): void
    {
        $catalogo = $this->ubicaciones->paraFecha($mesero->id, $fecha);
        $ubicacion = $catalogo->get($datos['ubicacion_id']);
        abort_unless($ubicacion, 404, 'Ya no existe esa ubicación.');
        $nombre = $datos['nombre'] ?? $ubicacion->nombre;

        if ($tipo === 'eliminar_ubicacion') {
            $pedidos = $delivery->pedidos($mesero, $fecha)->with(['detalles', 'asignacionesServicio'])->get()
                ->filter(fn (Orden $pedido) => $delivery->esResponsable($pedido, $mesero));
            $tarjetas = DB::table('servicio_delivery_tarjetas')->where('ubicacion_id', $ubicacion->id)
                ->whereIn('orden_id', $pedidos->modelKeys());
            if (!$datos['confirmado'] && $tarjetas->exists()) {
                abort(response()->json([
                    'message' => 'Hay fichas de este día en esta ubicación. Confirma para devolverlas a Sin ubicación.',
                    'requiere_confirmacion' => true,
                ], 409));
            }
            $tarjetas->update(['ubicacion_id' => null, 'posicion' => null, 'ubicacion_manual' => false, 'updated_at' => now()]);
        } else {
            abort_if($catalogo->contains(fn ($item) => $item->id !== $ubicacion->id
                && mb_strtolower($item->nombre) === mb_strtolower($nombre)), 422, 'Ya existe una ubicación con ese nombre.');
        }
        $this->ubicaciones->guardarVersion($ubicacion->id, $fecha, $nombre, $tipo === 'eliminar_ubicacion');
    }

    private function ultimaVezActiva(User $mesero): bool
    {
        return (bool) (DB::table('servicio_delivery_preferencias')->where('mesero_id', $mesero->id)
            ->value('ultima_vez_activa') ?? true);
    }

    private function reiniciarUbicacionesAutomaticas(User $mesero, string $fecha, TableroDeliveryService $delivery): array
    {
        $pedidos = $delivery->pedidos($mesero, $fecha)->with(['detalles', 'asignacionesServicio'])
            ->orderBy('id')->lockForUpdate()->get()->filter(fn (Orden $pedido) => $delivery->esResponsable($pedido, $mesero));
        $ubicaciones = DB::table('servicio_delivery_ubicaciones')->where('mesero_id', $mesero->id)->select('id');
        $tarjetas = DB::table('servicio_delivery_tarjetas')->whereIn('orden_id', $pedidos->modelKeys())
            ->where('ubicacion_manual', false)->whereIn('ubicacion_id', $ubicaciones);
        $ids = $tarjetas->lockForUpdate()->pluck('orden_id')->map(fn ($id) => (int) $id)->all();
        if ($ids !== []) {
            $tarjetas->whereIn('orden_id', $ids)->update(['ubicacion_id' => null, 'posicion' => null, 'updated_at' => now()]);
        }

        return $ids;
    }

    private function ultimaVez(User $mesero, array $datos, TableroDeliveryService $delivery): array
    {
        $fecha = $datos['fecha'];
        $catalogo = $this->ubicaciones->paraFecha($mesero->id, $fecha);
        $ubicaciones = $catalogo->reject(fn ($item) => $item->archivada);
        $pedidos = $delivery->pedidos($mesero, $fecha)
            ->with(['detalles', 'asignacionesServicio'])->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (Orden $pedido) => $delivery->esResponsable($pedido, $mesero));
        $tarjetas = DB::table('servicio_delivery_tarjetas')->whereIn('orden_id', $pedidos->modelKeys())->get()->keyBy('orden_id');
        $recuerdos = $this->ubicaciones->recuerdos($mesero->id, $fecha, $pedidos->pluck('cliente_id'));
        $solicitadas = array_fill_keys($datos['ordenes'], true);
        $existentes = [];
        $destinos = [];
        $prioridad = [];
        foreach ($pedidos as $pedido) {
            $id = $pedido->id;
            $tarjeta = $tarjetas->get($id);
            $recuerdo = $this->recuerdoDeTarjeta($tarjeta, $catalogo) ?? $recuerdos->get($pedido->cliente_id);
            $actual = $tarjeta?->ubicacion_id;
            $prioridad[$id] = $actual === null || (int) $recuerdo?->ubicacion_id === (int) $actual
                || !$ubicaciones->has($actual) ? ($recuerdo?->posicion ?? PHP_INT_MAX) : PHP_INT_MAX;
            if ($actual !== null && $ubicaciones->has($actual)) {
                $existentes[$actual][$id] = $tarjeta->posicion ?? PHP_INT_MAX;
                continue;
            }
            if (!isset($solicitadas[$id]) || ($actual === null && $tarjeta?->ubicacion_manual)
                || !$recuerdo || !$ubicaciones->has($recuerdo->ubicacion_id)) continue;
            $destinos[$recuerdo->ubicacion_id][] = $id;
        }
        $aplicadas = [];
        foreach ($destinos as $ubicacion => $ids) {
            $columna = $existentes[$ubicacion] ?? [];
            asort($columna, SORT_NUMERIC);
            $orden = [...array_keys($columna), ...$ids];
            // Las llegadas nuevas se ordenan entre las automáticas. Las posiciones manuales quedan fijas.
            $automaticas = array_values(array_filter($orden, fn (int $id) => !$tarjetas->get($id)?->ubicacion_manual
                || !isset($columna[$id])));
            usort($automaticas, fn (int $a, int $b) => [$prioridad[$a], $a] <=> [$prioridad[$b], $b]);
            $siguiente = 0;
            foreach ($orden as $indice => $id) {
                if (!isset($columna[$id]) || !$tarjetas->get($id)->ubicacion_manual) {
                    $orden[$indice] = $automaticas[$siguiente++];
                }
            }

            $this->guardarOrdenTarjetas($orden, $ids, $ubicacion, $tarjetas, false);
            $aplicadas[] = ['ubicacion_id' => $ubicacion, 'ordenes' => array_values(array_intersect($orden, $ids)), 'orden_columna' => $orden];
        }
        return $aplicadas;
    }

    private function recuerdoDeTarjeta(?object $tarjeta, Collection $catalogo): ?object
    {
        $id = $tarjeta?->ubicacion_recordada_id;
        return $id !== null && $catalogo->has($id)
            ? (object) ['ubicacion_id' => $id, 'posicion' => $tarjeta->posicion_recordada]
            : null;
    }

    private function ordenarTarjetas(array $ids, User $mesero, array $datos, TableroDeliveryService $delivery): void
    {
        $ubicacion = $datos['ubicacion_id'] === null ? null : (int) $datos['ubicacion_id'];
        $this->verificarUbicacion($mesero->id, $ubicacion, $datos['fecha']);
        $pedidos = $delivery->pedidos($mesero, $datos['fecha'])
            ->with(['detalles', 'asignacionesServicio'])->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn (Orden $pedido) => $delivery->esResponsable($pedido, $mesero));
        abort_if(array_diff($ids, $pedidos->modelKeys()) !== [], 422, 'Una ficha ya no aparece en el tablero de esa fecha.');
        $movidas = array_fill_keys($ids, true);

        $tarjetas = DB::table('servicio_delivery_tarjetas')->whereIn('orden_id', $pedidos->modelKeys())
            ->get()->keyBy('orden_id');
        $ubicacionesPropias = $this->ubicaciones->paraFecha($mesero->id, $datos['fecha'])->reject(fn ($item) => $item->archivada);
        $lista = collect($pedidos->modelKeys())->filter(function (int $id) use ($movidas, $ubicacion, $tarjetas, $ubicacionesPropias) {
            $actual = (int) $tarjetas->get($id)?->ubicacion_id;
            // Una ubicación de otro mesero (por reasignación) se presenta como «Sin ubicación».
            $actual = $ubicacionesPropias->has($actual) ? $actual : null;
            return !isset($movidas[$id]) && $actual === $ubicacion;
        })->sortBy(fn (int $id) => $tarjetas->get($id)?->posicion ?? PHP_INT_MAX)->values()->all();

        $indice = $datos['antes_de'] === null ? false : array_search((int) $datos['antes_de'], $lista, true);
        array_splice($lista, $indice === false ? count($lista) : $indice, 0, $ids);
        $this->guardarOrdenTarjetas($lista, $ids, $ubicacion, $tarjetas, true);
    }

    private function guardarOrdenTarjetas(array $lista, array $ids, ?int $ubicacion, Collection $tarjetas, bool $manual): void
    {
        $movidas = array_fill_keys($ids, true);
        $cambios = [];
        $recuerdos = [];
        $ahora = now();
        $traslados = array_map(fn (int $id) => [
            'orden_id' => $id, 'ubicacion_id' => $ubicacion, 'ubicacion_manual' => $manual,
            'created_at' => $ahora, 'updated_at' => $ahora,
        ], $ids);
        foreach (array_chunk($traslados, 200) as $lote) {
            DB::table('servicio_delivery_tarjetas')->upsert($lote, ['orden_id'], ['ubicacion_id', 'ubicacion_manual', 'updated_at']);
        }
        foreach ($lista as $posicion => $id) {
            $tarjeta = $tarjetas->get($id);
            if ($tarjeta?->posicion !== $posicion) {
                $cambios[] = ['orden_id' => $id, 'posicion' => $posicion, 'created_at' => $ahora, 'updated_at' => $ahora];
            }
            $movidaManualmente = $manual && isset($movidas[$id]);
            if ($ubicacion !== null && ($movidaManualmente || (int) $tarjeta?->ubicacion_recordada_id === $ubicacion)) {
                $recuerdos[] = [
                    'orden_id' => $id, 'ubicacion_recordada_id' => $ubicacion, 'posicion_recordada' => $posicion,
                    'ubicacion_recordada_en' => $movidaManualmente ? $ahora->format('Y-m-d H:i:s.u') : $tarjeta->ubicacion_recordada_en,
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ];
            }
        }
        foreach (array_chunk($cambios, 200) as $lote) {
            DB::table('servicio_delivery_tarjetas')->upsert($lote, ['orden_id'], ['posicion', 'updated_at']);
        }
        foreach (array_chunk($recuerdos, 200) as $lote) {
            DB::table('servicio_delivery_tarjetas')->upsert($lote, ['orden_id'],
                ['ubicacion_recordada_id', 'posicion_recordada', 'ubicacion_recordada_en']);
        }
    }

    private function verificarUbicacion(int $mesero, ?int $ubicacion, string $fecha): void
    {
        if ($ubicacion === null) return;
        $item = $this->ubicaciones->paraFecha($mesero, $fecha)->get($ubicacion);
        abort_unless($item && !$item->archivada, 422, 'Elige una de tus ubicaciones activas.');
    }

    private function guardarTarjeta(int $orden, int $mesero, array $datos): void
    {
        if (array_key_exists('ubicacion_id', $datos)) {
            $pedido = Orden::query()->findOrFail($orden);
            $fecha = substr((string) ($pedido->preorden_activada_en ?? $pedido->fecha_orden ?? $pedido->created_at), 0, 10);
            $this->verificarUbicacion($mesero, $datos['ubicacion_id'], $fecha);
            $datos['posicion'] = null;
            $datos['ubicacion_manual'] = true;
            if ($datos['ubicacion_id'] !== null) {
                $datos['ubicacion_recordada_id'] = $datos['ubicacion_id'];
                $datos['posicion_recordada'] = null;
                $datos['ubicacion_recordada_en'] = now()->format('Y-m-d H:i:s.u');
            }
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
