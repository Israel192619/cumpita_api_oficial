<?php

namespace App\Http\Controllers;

use App\Services\CosteoProductoService;
use App\Services\OrdenDestinoService;

use App\Events\OrdenCreadaEvent;
use App\Jobs\SendGrillOrderPush;
use App\Events\OrdenCocinaActualizadaEvent;
use App\Events\PreordenActualizadaEvent;
use App\Events\CajaActualizadaEvent;
use App\Events\StockActualizadoEvent;
use App\Events\ReservaStockActualizadaEvent;
use App\Events\ServicioFichaActualizadaEvent;
use App\Models\HistorialCambioOrden;
use App\Models\Orden;
use App\Models\OrdenDetalle;
use App\Models\OrdenDetalleOpcion;
use App\Models\PagoOrden;
use App\Models\Cliente;
use App\Models\ClienteProductoDescuento;
use App\Models\Caja;
use App\Models\Producto;
use App\Models\ProductoCombinacion;
use App\Models\ModificadorOpcion;
use App\Models\ReservaStock;
use App\Models\ReservaStockModificador;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;

class OrdenController extends Controller
{
    /**
     * Lista liviana para los contadores y modales del POS.
     * El detalle completo se consulta únicamente al abrir o editar una orden.
     */
    public function cambiarDestinoRapido(Request $request, Orden $orden)
    {
        $data = $request->validate(['tipo_orden' => 'required|in:dine-in,to-go,delivery', 'tipo_actual' => 'required|in:dine-in,to-go,delivery']);
        $orden = DB::transaction(function () use ($orden, $data) {
            $orden = Orden::lockForUpdate()->findOrFail($orden->id);
            abort_if(in_array($orden->estado, ['cancelado', 'entregado'], true) || $orden->estado_solicitud === 'rechazada', 422, 'Esta orden ya no admite cambios de destino.');
            abort_unless($orden->tipo_orden === $data['tipo_actual'], 409, 'El destino cambió. Actualiza la lista antes de continuar.');
            $actual = match ($orden->tipo_orden) { 'to-go' => 'llevar', 'delivery' => 'delivery', default => 'mesa' };
            $detalles = $orden->detalles()->lockForUpdate()->get();
            abort_if($detalles->map(fn ($d) => $d->destino_entrega ?: $actual)->unique()->count() > 1, 422, 'El pedido es mixto. Usa Editar para cambiar el destino de cada producto.');
            abort_if($detalles->isEmpty(), 422, 'El pedido no tiene productos.');
            if ($orden->tipo_orden === $data['tipo_orden']) return $orden->load('mesa');
            $colaboracion = app(\App\Services\ServicioColaboracionService::class);
            abort_if($detalles->contains(fn ($d) => !empty($colaboracion->estado($d)['llevando_por_id'])), 422, 'Hay productos en traslado. Finaliza o cancela el traslado antes de cambiar el destino.');
            $antes = $orden->only(['tipo_orden', 'mesa_id']);
            $destino = match ($data['tipo_orden']) { 'to-go' => 'llevar', 'delivery' => 'delivery', default => 'mesa' };
            $orden->detalles()->update(['destino_entrega' => $destino]);
            app(\App\Services\OrdenDestinoService::class)->sincronizar($orden);
            $orden->update(['version' => ($orden->version ?? 0) + 1]);
            HistorialCambioOrden::create(['orden_id' => $orden->id, 'user_id' => auth('api')->id(), 'tipo_cambio' => 'estado_cambiado', 'datos_anterior' => $antes, 'datos_nuevo' => ['origen' => 'pos_destino_rapido', 'tipo_orden' => $orden->tipo_orden, 'destino_entrega' => $destino]]);
            return $orden->load('mesa');
        });
        $this->emitirEventoSeguro(new OrdenCocinaActualizadaEvent($orden), 'destino', $orden->id);
        $this->emitirEventoSeguro(ServicioFichaActualizadaEvent::desdeOrden($orden, 'destino'), 'destino', $orden->id);
        if ($orden->tipo_flujo === 'preorden') $this->emitirEventoSeguro(new PreordenActualizadaEvent($orden), 'destino', $orden->id);
        return response()->json(['message' => 'Destino actualizado.', 'orden' => $orden->only(['id','tipo_orden','mesa_id','delivery_monto_esperado','delivery_cambio_preparado','delivery_cambio_preparado_por','delivery_cambio_preparado_en']), 'mesa' => $orden->mesa]);
    }

    public function asignarMesaRapida(Request $request, Orden $orden)
    {
        $data = $request->validate(['mesa_id' => 'required|integer|exists:mesas,id', 'mesa_actual_id' => 'present|nullable|integer']);
        $orden = DB::transaction(function () use ($orden, $data) {
            $orden = Orden::lockForUpdate()->findOrFail($orden->id);
            abort_if(in_array($orden->estado, ['cancelado', 'entregado'], true) || $orden->estado_solicitud === 'rechazada', 422, 'Esta orden ya no admite cambios de mesa.');
            abort_unless($orden->tipo_orden === 'dine-in', 422, 'Solo los pedidos para mesa admiten asignación de mesa.');
            abort_unless(($orden->mesa_id === null ? null : (int) $orden->mesa_id) === ($data['mesa_actual_id'] === null ? null : (int) $data['mesa_actual_id']), 409, 'La mesa cambió mientras editabas. Actualiza las órdenes y vuelve a intentar.');
            if ((int) $orden->mesa_id !== (int) $data['mesa_id']) {
                $antes = $orden->mesa_id;
                $orden->update(['mesa_id' => $data['mesa_id'], 'version' => ($orden->version ?? 0) + 1]);
                HistorialCambioOrden::create(['orden_id' => $orden->id, 'user_id' => auth('api')->id(), 'tipo_cambio' => 'estado_cambiado', 'datos_anterior' => ['mesa_id' => $antes], 'datos_nuevo' => ['origen' => 'pos_mesa_rapida', 'mesa_id' => $data['mesa_id']]]);
            }
            return $orden->load('mesa');
        });
        $this->emitirEventoSeguro(new OrdenCocinaActualizadaEvent($orden), 'mesa', $orden->id);
        $this->emitirEventoSeguro(ServicioFichaActualizadaEvent::desdeOrden($orden, 'mesa'), 'mesa', $orden->id);
        if ($orden->tipo_flujo === 'preorden') $this->emitirEventoSeguro(new PreordenActualizadaEvent($orden), 'mesa', $orden->id);
        return response()->json(['orden_id' => $orden->id, 'mesa_id' => $orden->mesa_id, 'mesa' => $orden->mesa, 'message' => 'Mesa actualizada.']);
    }

    public function resumenPos(?\App\Services\PreordenActivationService $activacionPreorden = null)
    {
        ($activacionPreorden ?? app(\App\Services\PreordenActivationService::class))->activarDeliveriesProximos();
        $fecha = now()->toDateString();

        $ordenes = Orden::query()
            ->select([
                'ordenes.id', 'ordenes.cliente_id', 'ordenes.mesa_id', 'ordenes.numero_orden',
                'ordenes.user_id',
                'ordenes.tipo_orden', 'ordenes.tipo_flujo', 'ordenes.estado_preorden',
                'ordenes.estado_solicitud', 'ordenes.fecha_orden', 'ordenes.fecha_programada',
                'ordenes.preorden_activada_en', 'ordenes.subtotal', 'ordenes.descuento',
                'ordenes.total', 'ordenes.estado', 'ordenes.estado_pago',
                'ordenes.delivery_monto_esperado', 'ordenes.delivery_cambio_preparado',
                'ordenes.delivery_cambio_preparado_por', 'ordenes.delivery_cambio_preparado_en',
                'ordenes.created_at', 'ordenes.entregada_en',
            ])
            ->leftJoin('users as creador_orden', 'creador_orden.id', '=', 'ordenes.user_id')
            ->leftJoin('clientes', 'clientes.id', '=', 'ordenes.cliente_id')
            ->leftJoin('mesas', 'mesas.id', '=', 'ordenes.mesa_id')
            ->leftJoin('users as delivery_preparado_por', 'delivery_preparado_por.id', '=', 'ordenes.delivery_cambio_preparado_por')
            ->addSelect([
                'clientes.nombre as cliente_nombre_resumen',
                'creador_orden.name as creador_nombre_resumen',
                'clientes.telefono as cliente_telefono_resumen',
                'mesas.numero as mesa_numero_resumen',
                'delivery_preparado_por.name as delivery_preparado_por_nombre_resumen',
            ])
            ->withSum('pagos as pagos_total', 'monto_pagado')
            ->withMax('cambiosMesero as ultimo_cambio_mesero_en', 'created_at')
            ->where(fn ($query) => $query->whereNull('ordenes.estado_solicitud')->orWhereIn('ordenes.estado_solicitud', ['aceptada', 'rechazada']))
            ->where(function ($query) use ($fecha) {
                $query->whereDate('ordenes.fecha_orden', $fecha)
                    ->orWhere(function ($query) use ($fecha) {
                        $query->whereNull('ordenes.fecha_orden')->whereDate('ordenes.created_at', $fecha);
                    })
                    ->orWhere(function ($query) use ($fecha) {
                        $query->where('ordenes.tipo_flujo', 'preorden')
                            ->where('ordenes.estado_preorden', 'programada')
                            ->where('ordenes.estado', '!=', 'cancelado')
                            ->whereDate('ordenes.fecha_programada', $fecha);
                    });
            })
            ->orderByDesc('ordenes.created_at')
            ->get()
            ->map(function (Orden $orden) {
                $pagado = (float) ($orden->pagos_total ?? 0);

                return [
                    'id' => $orden->id,
                    'numero_orden' => $orden->numero_orden,
                    'cliente_id' => $orden->cliente_id,
                    'cliente_nombre' => $orden->cliente_nombre_resumen,
                    'creado_por_id' => $orden->user_id !== null ? (int) $orden->user_id : null,
                    'creado_por_nombre' => $orden->creador_nombre_resumen,
                    'cliente_telefono' => $orden->cliente_telefono_resumen,
                    'mesa_id' => $orden->mesa_id,
                    'mesa' => $orden->mesa_id ? ['id' => $orden->mesa_id, 'numero' => $orden->mesa_numero_resumen] : null,
                    'tipo_orden' => $orden->tipo_orden,
                    'tipo_flujo' => $orden->tipo_flujo,
                    'estado_preorden' => $orden->estado_preorden,
                    'estado_solicitud' => $orden->estado_solicitud,
                    'fecha_orden' => $orden->fecha_orden?->toIso8601String(),
                    'fecha_programada' => $orden->fecha_programada?->toIso8601String(),
                    'preorden_activada_en' => $orden->preorden_activada_en?->toIso8601String(),
                    'subtotal' => (float) $orden->subtotal,
                    'descuento' => (float) $orden->descuento,
                    'total' => (float) $orden->total,
                    'estado' => $orden->estado,
                    'estado_pago' => $orden->estado_pago,
                    'saldo_pendiente' => $orden->estado === 'cancelado'
                        ? 0
                        : round(max(0, (float) $orden->total - $pagado), 2),
                    'ultimo_cambio_mesero_en' => $orden->ultimo_cambio_mesero_en,
                    'delivery_monto_esperado' => $orden->delivery_monto_esperado !== null ? (float) $orden->delivery_monto_esperado : null,
                    'delivery_cambio_preparado' => (bool) $orden->delivery_cambio_preparado,
                    'delivery_cambio_preparado_por' => $orden->delivery_cambio_preparado_por,
                    'delivery_cambio_preparado_por_nombre' => $orden->delivery_preparado_por_nombre_resumen,
                    'delivery_cambio_preparado_en' => $orden->delivery_cambio_preparado_en?->toIso8601String(),
                    'created_at' => $orden->created_at?->toIso8601String(),
                    'entregada_en' => $orden->entregada_en?->toIso8601String(),
                ];
            })
            ->values();

        return response()->json(['ordenes' => $ordenes]);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, ?\App\Services\PreordenActivationService $activacionPreorden = null)
    {
        ($activacionPreorden ?? app(\App\Services\PreordenActivationService::class))->activarDeliveriesProximos();
        $query = Orden::with('user', 'cliente', 'mesa', 'pagos', 'detalles.producto.combinaciones.opciones', 'detalles.estacion', 'detalles.opciones.modificadorOpcion', 'preordenActivadaPor')
            ->where(fn ($query) => $query->whereNull('estado_solicitud')->orWhereIn('estado_solicitud', ['aceptada', 'rechazada']))
            ->withMax('cambiosMesero as ultimo_cambio_mesero_en', 'created_at')
            ->when($request->filled('tipo_flujo'), fn ($query) => $query->where('tipo_flujo', $request->input('tipo_flujo')))
            ->when($request->filled('estado_preorden'), function ($query) use ($request) {
                $query->where('estado_preorden', $request->input('estado_preorden'));
                if ($request->input('estado_preorden') === 'programada') $query->where('estado', '!=', 'cancelado');
            });

        if ($request->boolean('paginated')) {
            $request->validate([
                'page' => 'nullable|integer|min:1',
                'per_page' => 'nullable|integer|min:5|max:100',
                'search' => 'nullable|string|max:120',
                'sort_direction' => 'nullable|in:asc,desc',
                'date_from' => 'nullable|date',
                'date_to' => 'nullable|date',
            ]);
            $query->when($request->filled('search'), function ($query) use ($request) {
                $search = trim($request->input('search'));
                $query->where(function ($query) use ($search) {
                    $query->where('id', $search)
                        ->orWhere('numero_orden', 'like', "%{$search}%")
                        ->orWhere('observaciones', 'like', "%{$search}%")
                        ->orWhereHas('cliente', fn ($clientQuery) => $clientQuery->where('nombre', 'like', "%{$search}%"));
                });
            });
            $query->when($request->filled('date_from'), fn ($query) => $query->whereRaw('COALESCE(fecha_programada, fecha_orden, created_at) >= ?', [$request->input('date_from')]))
                ->when($request->filled('date_to'), function ($query) use ($request) {
                    $to = $request->input('date_to');
                    if (!str_contains($to, 'T') && !str_contains($to, ' ')) $to .= ' 23:59:59';
                    $query->whereRaw('COALESCE(fecha_programada, fecha_orden, created_at) <= ?', [$to]);
                });
            $sortColumns = ['id', 'numero_orden', 'tipo_orden', 'tipo_flujo', 'fecha_programada', 'total', 'estado', 'created_at'];
            $sort = in_array($request->input('sort_key'), $sortColumns, true) ? $request->input('sort_key') : 'created_at';
            $direction = $request->input('sort_direction') === 'asc' ? 'asc' : 'desc';
            $query->orderBy($sort, $direction);
            if ($sort !== 'id') {
                $query->orderBy('id', $direction);
            }
            return response()->json(['ordenes' => $query->paginate((int) $request->input('per_page', 10))]);
        }

        $ordenes = $query->orderByDesc('created_at')->get();
        return response()->json([
            'ordenes' => $ordenes
        ], 200);
    }

    public function prepararCambioDelivery(Request $request, Orden $orden)
    {
        $data = $request->validate([
            'preparado' => ['required', 'boolean'],
            'monto_esperado' => ['nullable', 'numeric', 'min:0'],
        ]);

        $orden = DB::transaction(function () use ($orden, $data) {
            $orden = Orden::with('pagos')->lockForUpdate()->findOrFail($orden->id);
            abort_unless($orden->tipo_orden === 'delivery', 422, 'Esta acción solo está disponible para pedidos delivery.');
            abort_if($orden->estado === 'cancelado', 422, 'No se puede preparar cambio para una orden cancelada.');

            $saldo = round((float) $orden->saldo_pendiente, 2);
            $preparado = (bool) $data['preparado'];
            $montoEsperado = $preparado ? round((float) ($data['monto_esperado'] ?? 0), 2) : null;

            if ($preparado) {
                abort_if($saldo <= 0, 422, 'La orden ya está pagada y no necesita cambio.');
                abort_if($montoEsperado < $saldo, 422, 'El monto que entregará el cliente no puede ser menor al saldo por cobrar.');
            }

            $orden->update([
                'delivery_monto_esperado' => $montoEsperado,
                'delivery_cambio_preparado' => $preparado,
                'delivery_cambio_preparado_por' => $preparado ? auth('api')->id() : null,
                'delivery_cambio_preparado_en' => $preparado ? now() : null,
            ]);

            return $orden->fresh(['pagos', 'deliveryCambioPreparadoPor:id,name']);
        });

        event(ServicioFichaActualizadaEvent::desdeOrden($orden, 'cambio_delivery'));
        $saldo = round((float) $orden->saldo_pendiente, 2);
        $monto = $orden->delivery_monto_esperado !== null ? round((float) $orden->delivery_monto_esperado, 2) : null;

        return response()->json([
            'message' => $orden->delivery_cambio_preparado ? 'Cambio preparado.' : 'Preparación de cambio anulada.',
            'orden_id' => $orden->id,
            'saldo_pendiente' => $saldo,
            'delivery_monto_esperado' => $monto,
            'delivery_cambio_preparado' => (bool) $orden->delivery_cambio_preparado,
            'delivery_cambio' => $monto !== null ? round(max(0, $monto - $saldo), 2) : null,
            'delivery_cambio_preparado_por_nombre' => $orden->deliveryCambioPreparadoPor?->name,
            'delivery_cambio_preparado_en' => $orden->delivery_cambio_preparado_en?->toIso8601String(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     * Soporta creación desde POS con cliente_nombre y cliente_telefono
     */
    public function store(Request $request)
    {
        app(\App\Services\ConfiguracionService::class)->aplicarFechaTrabajo($request, true);
        $validator = Validator::make($request->all(), [
            'cliente_id' => 'nullable|exists:clientes,id',
            'cliente_nombre' => 'nullable|string|max:255',
            'cliente_telefono' => 'nullable|string|max:50',
            'mesa_id' => 'nullable|exists:mesas,id',
            'tipo_orden' => 'nullable|in:dine-in,to-go,delivery',
            'fecha_orden' => 'nullable|date_format:Y-m-d\TH:i:s',
            'tipo_flujo' => 'nullable|in:normal,preorden',
            'fecha_programada' => 'nullable|required_if:tipo_flujo,preorden|date_format:Y-m-d\TH:i:s|after:now',
            'subtotal' => 'required|numeric|min:0',
            'descuento' => 'nullable|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'observaciones' => 'nullable|string|max:500',
            'reserva_sesion_id' => 'nullable|uuid',
            'operacion_cliente_id' => 'nullable|uuid',
            'usuario_origen_id' => 'nullable|integer|exists:users,id',
            'caja_id' => 'nullable|integer|exists:cajas,id',
            'venta_sin_conexion' => 'nullable|boolean',
            'pedido_llamada_inmediato' => 'nullable|boolean',
            'pagos' => 'nullable|array|max:10',
            'pagos.*.metodo_pago' => 'required_with:pagos|in:efectivo,qr',
            'pagos.*.monto_aplicado' => 'required_with:pagos|numeric|min:0.01',
            'pagos.*.monto_recibido' => 'nullable|numeric|min:0.01',
            'items' => 'required|array|min:1',
            'items.*.producto_id' => 'required|exists:productos,id',
            'items.*.cantidad' => 'required|integer|min:1',
            'items.*.precio_unitario' => 'required|numeric|min:0',
            'items.*.descuento_tipo' => 'nullable|in:porcentaje,monto',
            'items.*.descuento_valor' => 'nullable|numeric|min:0',
            'items.*.nota' => 'nullable|string|max:255',
            'items.*.destino_entrega' => 'nullable|in:mesa,llevar,delivery',
            'items.*.combinacion_id' => 'nullable|integer|exists:producto_combinaciones,id',
            'items.*.modificadores' => 'nullable|array',
            'items.*.modificadores.*.modificador_opcion_id' => 'required_with:items.*.modificadores|exists:modificador_opciones,id',
            'items.*.modificadores.*.precio_extra' => 'required_with:items.*.modificadores|numeric|min:0',
        ], [
            'fecha_programada.required_if' => 'Selecciona la fecha y hora de la preorden.',
            'fecha_programada.date_format' => 'La fecha y hora de la preorden no tiene un formato válido.',
            'fecha_programada.after' => 'La fecha y hora de la preorden ya pasó. Elige una hora futura.',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        if ($request->filled('usuario_origen_id') && (int) $request->usuario_origen_id !== (int) auth('api')->id()) {
            return response()->json(['message' => 'Esta venta pendiente pertenece a otro cajero.'], 403);
        }
        if ($request->filled('operacion_cliente_id')) {
            $existente = Orden::where('operacion_cliente_id', $request->operacion_cliente_id)->first();
            if ($existente) return $this->respuestaVentaCreada($existente, true);
        }
        if ($this->esMesero()) {
            $esPreorden = $request->input('tipo_flujo') === 'preorden';
            $esPedidoLlamadaInmediato = $request->boolean('pedido_llamada_inmediato')
                && $request->input('tipo_flujo') === 'normal'
                && !$request->filled('fecha_programada')
                && empty($request->input('pagos', []));
            abort_unless($esPreorden || $esPedidoLlamadaInmediato, 403,
                'El mesero solamente puede registrar preórdenes o pedidos inmediatos tomados por llamada.');
        }
        if (!$request->cliente_id && !$request->cliente_nombre) {
            return response()->json(['message' => 'El cliente es obligatorio para crear una orden.'], 422);
        }
        $productos = Producto::with(['estacion', 'opciones.modificador', 'configuracionesModificador', 'combinaciones.opciones'])
            ->whereIn('id', collect($request->items)->pluck('producto_id')->unique())
            ->get()
            ->keyBy('id');
        foreach ($request->items as $item) {
            $producto = $productos->get($item['producto_id']);
            if (!$producto || !$producto->estacion_id || !$producto->estacion?->activa) {
                return response()->json([
                    'message' => 'El producto seleccionado no tiene una estación de trabajo activa: ' . ($producto?->nombre ?? $item['producto_id']) . '.',
                ], 422);
            }

            try {
                $this->validarModificadoresProducto($producto, $item['modificadores'] ?? []);
                $this->resolverCombinacion($producto, $item['modificadores'] ?? [], $item['combinacion_id'] ?? null);
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }
        DB::beginTransaction();
        try {
            // Bloqueamos el stock en un orden estable: reserva y venta no pueden
            // confirmar las últimas unidades al mismo tiempo.
            $productos = Producto::with(['estacion', 'opciones', 'combinaciones.opciones'])->whereIn('id', collect($request->items)->pluck('producto_id')->unique())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($request->items as $item) $this->validarPrecioDisponible($productos->get($item['producto_id']), $item);
            $usoOpciones = collect($request->items)->flatMap(function (array $item) {
                return collect($item['modificadores'] ?? [])->map(fn (array $opcion) => [
                    'id' => (int) $opcion['modificador_opcion_id'],
                    'cantidad' => (int) $item['cantidad'],
                ]);
            })->groupBy('id')->map(fn ($opciones) => $opciones->sum('cantidad'));
            $opcionesConStock = ModificadorOpcion::whereIn('id', $usoOpciones->keys())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($usoOpciones as $opcionId => $cantidad) {
                $opcion = $opcionesConStock->get($opcionId);
                if ($opcion?->maneja_stock && $opcion->stock !== null && (int) $opcion->stock < $cantidad) {
                    throw new \RuntimeException('No hay suficientes unidades de ' . $opcion->nombre . '.');
                }
            }
            $userActual = auth('api')->user();
            $clienteId = null;
            if ($request->cliente_id) {
                $clienteId = $request->cliente_id;
            }
            elseif ($request->cliente_nombre) {
                $clienteId = $this->resolverClientePorNombre($request->cliente_nombre, $request->cliente_telefono);
            }

            $tipoFlujo = $request->input('tipo_flujo', $request->filled('fecha_programada') ? 'preorden' : 'normal');
            $fechaOrden = $request->filled('fecha_orden')
                ? Carbon::createFromFormat('Y-m-d\TH:i:s', $request->fecha_orden)
                : now();

            $numeroOrden = Orden::siguienteNumeroParaFecha($fechaOrden->toDateString());

            // Crear la orden
            $orden = Orden::create([
                'operacion_cliente_id' => $request->input('operacion_cliente_id'),
                'user_id' => $userActual->id,
                'cliente_id' => $clienteId,
                'mesa_id' => ($request->tipo_orden ?? 'dine-in') === 'dine-in' ? $request->mesa_id : null,
                'numero_orden' => $numeroOrden,
                'fecha_orden' => $request->filled('fecha_orden') ? $request->fecha_orden : null,
                'fecha_programada' => $tipoFlujo === 'preorden' ? $request->fecha_programada : null,
                'tipo_flujo' => $tipoFlujo,
                'estado_preorden' => $tipoFlujo === 'preorden' ? 'programada' : null,
                'subtotal' => 0,
                'descuento' => 0,
                'total' => 0,
                'estado' => 'pendiente',
                'observaciones' => $request->observaciones,
                'tipo_orden' => $request->tipo_orden ?? 'dine-in',
            ]);

            // Crear detalles de la orden (items del carrito)
            foreach ($request->items as $item) {
                $producto = $productos->get($item['producto_id']);
                $combinacion = $this->resolverCombinacion($producto, $item['modificadores'] ?? [], $item['combinacion_id'] ?? null);

                if ($producto->maneja_stock && $producto->stock !== null) {
                    $cantidadSolicitada = (int) $item['cantidad'];
                    if ((int) $producto->stock < $cantidadSolicitada) {
                        DB::rollBack();
                        return response()->json([
                            'message' => 'No hay suficiente stock para el producto ' . $producto->nombre . '.'
                        ], 422);
                    }

                    $producto->stock = max(0, (int) $producto->stock - $cantidadSolicitada);
                    $producto->save();
                    app(\App\Services\StockPreparadoService::class)->ajustarPorVenta($producto, $cantidadSolicitada);
                }

                foreach ($item['modificadores'] ?? [] as $modificador) {
                    $opcion = $opcionesConStock->get((int) $modificador['modificador_opcion_id']);
                    if ($opcion?->maneja_stock && $opcion->stock !== null) {
                        $opcion->decrement('stock', (int) $item['cantidad']);
                    }
                }

                $costo = CosteoProductoService::captura($producto, array_column($item['modificadores'] ?? [], 'modificador_opcion_id'), $opcionesConStock);
                // Cada unidad es un detalle independiente para que Cocina, Parrilla y Servicio
                // puedan finalizarla sin afectar a las demás unidades del mismo producto.
                for ($unidad = 0; $unidad < (int) $item['cantidad']; $unidad++) {
                    $descuento = $this->resolverDescuentoProducto($clienteId, $producto, $item);
                    $ordenDetalle = OrdenDetalle::create([
                        ...$costo,
                        'orden_id' => $orden->id,
                        'producto_id' => $item['producto_id'],
                        'producto_combinacion_id' => $combinacion?->id,
                        'combinacion_nombre' => $combinacion?->nombre,
                        'estacion_id' => $producto->estacion_id,
                        'cantidad' => 1,
                        'precio_unitario' => $item['precio_unitario'],
                        'descuento_tipo' => $descuento['tipo'],
                        'descuento_valor' => $descuento['valor'],
                        'descuento_unitario' => $descuento['monto'],
                        'nota' => $item['nota'] ?? null,
                        'destino_entrega' => $item['destino_entrega']
                            ?? match ($request->tipo_orden ?? 'dine-in') {
                                'delivery' => 'delivery',
                                'to-go' => 'llevar',
                                default => 'mesa',
                            },
                        'estado_cocina' => 'pendiente',
                    ]);

                    if (isset($item['modificadores']) && is_array($item['modificadores'])) {
                        foreach ($item['modificadores'] as $modificador) {
                            OrdenDetalleOpcion::create([
                                'orden_detalle_id' => $ordenDetalle->id,
                                'modificador_opcion_id' => $modificador['modificador_opcion_id'],
                                'precio_extra' => $modificador['precio_extra'] ?? 0,
                            ]);
                        }
                    }

                    // Las estaciones secundarias dependen de las opciones elegidas.
                    // Sincronizar al final evita calcularlas con la relación de opciones
                    // todavía vacía o parcialmente cargada.
                    app(\App\Services\KdsEstacionService::class)->sincronizarDetalle($ordenDetalle->fresh());
                }
            }

            $this->recalcularTotales($orden);
            app(\App\Services\OrdenDestinoService::class)->sincronizar($orden);

            $reservasLiberadas = 0;
            if ($request->filled('reserva_sesion_id')) {
                $reservasLiberadas = ReservaStock::where('sesion_id', $request->reserva_sesion_id)->delete();
                $reservasLiberadas += ReservaStockModificador::where('sesion_id', $request->reserva_sesion_id)->delete();
            }

            $cajaPagoId = $this->registrarPagosIniciales(
                $orden,
                $request->input('pagos', []),
                $request->integer('caja_id') ?: null,
                $request->boolean('venta_sin_conexion')
            );

            DB::commit();

            $stockGestionado = static fn ($item) => $item->maneja_stock && $item->stock !== null;
            $productosAfectados = $productos->filter($stockGestionado)->keys()->all();
            $opcionesAfectadas = $opcionesConStock->filter($stockGestionado)->keys()->all();
            if ($productosAfectados || $opcionesAfectadas || $reservasLiberadas > 0) {
                // Cada caja debe consultar su disponibilidad, que depende de las reservas de las demás.
                $this->emitirEventoSeguro(
                    new ReservaStockActualizadaEvent($productosAfectados, $opcionesAfectadas),
                    'stock_venta',
                    $orden->id
                );
            }

            if ($cajaPagoId !== null) {
                $this->emitirEventoSeguro(new CajaActualizadaEvent($cajaPagoId, 'venta_registrada'), 'venta_registrada', $orden->id);
            }

            if ($orden->esPreordenProgramada()) {
                app(\App\Services\PreordenAsignacionService::class)->asegurarAsignacion($orden->id);
                $orden->refresh();
                $this->emitirEventoSeguro(new PreordenActualizadaEvent($orden, 'preorden_creada'), 'preorden_creada', $orden->id);
            } else {
                $this->emitirEventoSeguro(new OrdenCreadaEvent($orden), 'orden_creada', $orden->id);
            }

            return $this->respuestaVentaCreada($orden, false);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (QueryException $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($request->filled('operacion_cliente_id') && (string) $e->getCode() === '23000') {
                $existente = Orden::where('operacion_cliente_id', $request->operacion_cliente_id)->first();
                if ($existente) return $this->respuestaVentaCreada($existente, true);
            }
            return response()->json(['message' => 'Error al crear la orden', 'error' => $e->getMessage()], 500);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            return response()->json([
                'message' => 'Error al crear la orden',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    private function registrarPagosIniciales(Orden $orden, array $pagos, ?int $cajaSolicitadaId, bool $ventaSinConexion): ?int
    {
        if ($pagos === []) return null;

        $partes = collect($pagos)->map(function (array $pago) {
            $aplicado = round((float) $pago['monto_aplicado'], 2);
            $recibido = $pago['metodo_pago'] === 'qr'
                ? $aplicado
                : round((float) ($pago['monto_recibido'] ?? $aplicado), 2);
            if ($recibido < $aplicado) throw new \RuntimeException('En efectivo, el monto recibido no puede ser menor al monto aplicado.');
            return ['metodo_pago' => $pago['metodo_pago'], 'monto_aplicado' => $aplicado, 'monto_recibido' => $recibido];
        });

        $totalAplicado = round((float) $partes->sum('monto_aplicado'), 2);
        if ($totalAplicado > round((float) $orden->total, 2)) {
            throw new \RuntimeException('Los pagos superan el total de la orden.');
        }

        $cajaId = null;
        if ($partes->contains(fn (array $pago) => $pago['metodo_pago'] === 'efectivo')) {
            $usuarioId = (int) auth('api')->id();
            $caja = Caja::query()
                ->when($cajaSolicitadaId, fn ($query) => $query->whereKey($cajaSolicitadaId))
                ->where(function ($query) use ($usuarioId) {
                    $query->where('user_id', $usuarioId)
                        ->orWhereHas('usuarios', fn ($usuarios) => $usuarios->where('users.id', $usuarioId));
                })
                ->when(!$ventaSinConexion, fn ($query) => $query->where('estado', 'abierta'))
                ->lockForUpdate()
                ->first();
            if (!$caja) throw new \RuntimeException('No tienes acceso a la caja usada para registrar el pago en efectivo.');
            $cajaId = $caja->id;
        }

        foreach ($partes as $parte) {
            PagoOrden::create([
                'id_orden' => $orden->id,
                'caja_id' => $parte['metodo_pago'] === 'efectivo' ? $cajaId : null,
                'user_id' => auth('api')->id(),
                'monto_recibido' => $parte['monto_recibido'],
                'monto_pagado' => $parte['monto_aplicado'],
                'cambio_devuelto' => round($parte['monto_recibido'] - $parte['monto_aplicado'], 2),
                'metodo_pago' => $parte['metodo_pago'],
                'tipo_pago' => 'pago',
                'fecha_pago' => now(),
            ]);
        }

        $orden->estado_pago = $totalAplicado <= 0
            ? 'pendiente'
            : ($totalAplicado < (float) $orden->total ? 'parcial' : 'completado');
        $orden->save();
        return $cajaId;
    }

    private function respuestaVentaCreada(Orden $orden, bool $duplicada)
    {
        return response()->json([
            'message' => $duplicada ? 'La venta ya había sido registrada.' : 'Orden creada exitosamente',
            'duplicada' => $duplicada,
            'orden' => $orden->load('user', 'cliente', 'mesa', 'pagos', 'detalles.producto.combinaciones.opciones', 'detalles.estacion', 'detalles.opciones.modificadorOpcion'),
        ], $duplicada ? 200 : 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $orden = Orden::with('user', 'cliente', 'mesa', 'pagos.correcciones.usuario:id,name,username', 'detalles.producto.combinaciones.opciones', 'detalles.estacion', 'detalles.opciones.modificadorOpcion')->findOrFail($id);
        $this->autorizarMeseroSobrePreorden($orden);
        
        if (!$orden) {
            return response()->json(['message' => 'Orden no encontrada'], 404);
        }

        return response()->json([
            'orden' => $orden
        ], 200);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        app(\App\Services\ConfiguracionService::class)->aplicarFechaTrabajo($request, false);
        $validator = Validator::make($request->all(), [
            'cliente_id' => 'nullable|exists:clientes,id',
            'cliente_nombre' => 'nullable|string|max:255',
            'cliente_telefono' => 'nullable|string|max:50',
            'mesa_id' => 'nullable|exists:mesas,id',
            'tipo_orden' => 'nullable|in:dine-in,to-go,delivery',
            // 'fecha_orden' => 'nullable|date_format:Y-m-d\TH:i:s',
            'fecha_orden' => 'nullable|date_format:Y-m-d\TH:i:s',
            'tipo_flujo' => 'nullable|in:normal,preorden',
            'fecha_programada' => 'nullable|date_format:Y-m-d\TH:i:s',
            'subtotal' => 'nullable|numeric|min:0',
            'descuento' => 'nullable|numeric|min:0',
            'total' => 'nullable|numeric|min:0',
            'estado' => 'nullable|in:pendiente,preparando,listo,entregado,cancelado',
            'observaciones' => 'nullable|string|max:500',
            'expected_version' => 'required|integer|min:1',
            'items' => 'nullable|array|min:1',
            'items.*.producto_id' => 'required_with:items|exists:productos,id',
            'items.*.orden_detalle_id' => 'nullable|integer',
            'items.*.cantidad' => 'required_with:items|integer|min:1',
            'items.*.precio_unitario' => 'required_with:items|numeric|min:0',
            'items.*.descuento_tipo' => 'nullable|in:porcentaje,monto',
            'items.*.descuento_valor' => 'nullable|numeric|min:0',
            'items.*.nota' => 'nullable|string|max:255',
            'items.*.destino_entrega' => 'nullable|in:mesa,llevar,delivery',
            'items.*.combinacion_id' => 'nullable|integer|exists:producto_combinaciones,id',
            'items.*.modificadores' => 'nullable|array',
            'items.*.modificadores.*.modificador_opcion_id' => 'required_with:items.*.modificadores|exists:modificador_opciones,id',
            'items.*.modificadores.*.precio_extra' => 'required_with:items.*.modificadores|numeric|min:0',
            'devolucion' => 'sometimes|required|array',
            'devolucion.metodo_pago' => 'required_with:devolucion|in:efectivo,qr',
            'devolucion.monto_recibido' => 'required_with:devolucion|numeric|min:0.01',
            'devolucion.monto_pagado' => 'required_with:devolucion|numeric|min:0.01',
            'devolucion.cambio_devuelto' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        try {
            $historialIds = [];
            $cajaIdDevolucion = null;
            $devolucionRegistrada = false;
            $ordenActualizada = DB::transaction(function () use ($request, $id, &$historialIds, &$cajaIdDevolucion, &$devolucionRegistrada) {
                $orden = Orden::lockForUpdate()->findOrFail($id);
                $esSolicitudCliente = $orden->origen_registro === 'cliente' && in_array($orden->estado_solicitud, ['pendiente', 'vencida'], true);
                abort_if((int) $orden->version !== (int) $request->expected_version, 409,
                    'Esta orden fue modificada por otro cajero. Actualízala antes de guardar para no perder cambios.');
                abort_if($orden->estado === 'cancelado' && !$esSolicitudCliente, 422,
                    'Una orden cancelada no puede editarse. Crea una nueva orden si el cliente vuelve a pedir.');
                $this->autorizarMeseroSobrePreorden($orden);
                $usuarioId = auth('api')->id();
                $estadoAnterior = $orden->estado;
                $destinos = app(OrdenDestinoService::class);
                $destinosAnteriores = $request->has('items') ? $destinos->destinosActuales($orden) : null;

                $clienteId = $orden->cliente_id;
                if ($request->filled('cliente_id')) {
                    $clienteId = $request->cliente_id;
                } elseif ($request->filled('cliente_nombre')) {
                    $clienteId = $this->resolverClientePorNombre($request->cliente_nombre, $request->cliente_telefono);
                }
                $mismoCliente = (int) $clienteId === (int) $orden->cliente_id;

                if (!$clienteId && !$this->esEdicionActivaDesdeServicio($orden)) {
                    throw new \InvalidArgumentException('El cliente es obligatorio para actualizar una orden.');
                }

                $updateData = [];
                foreach (['mesa_id', 'tipo_orden', 'observaciones'] as $campo) {
                    if ($request->has($campo)) {
                        $updateData[$campo] = $request->input($campo);
                    }
                }
                $tipoOrdenActualizado = $updateData['tipo_orden'] ?? $orden->tipo_orden;
                if ($tipoOrdenActualizado !== 'dine-in') {
                    $updateData['mesa_id'] = null;
                }
                if ($request->has('cliente_id') || $request->filled('cliente_nombre')) {
                    $updateData['cliente_id'] = $clienteId;
                }
                if ($request->has('fecha_orden')) {
                    $updateData['fecha_orden'] = $request->filled('fecha_orden') ? $request->fecha_orden : null;
                }
                if ($request->has('tipo_flujo') || $request->has('fecha_programada')) {
                    abort_if($orden->estado_preorden === 'cancelada' && !$esSolicitudCliente, 422, 'Una preorden cancelada no puede modificarse.');
                    $tipoFlujo = $request->input('tipo_flujo', $request->filled('fecha_programada') ? 'preorden' : 'normal');
                    if ($orden->estado_preorden === 'activada' && $tipoFlujo !== 'preorden') {
                        abort(422, 'Una preorden activada no puede convertirse en pedido normal.');
                    }
                    if ($tipoFlujo === 'preorden' && $orden->estado_preorden !== 'activada') {
                        abort_unless($request->filled('fecha_programada'), 422, 'La fecha programada es obligatoria para una preorden.');
                        // Una preorden existente puede necesitar correcciones después
                        // de su hora programada. La restricción de hora futura sólo se
                        // aplica al convertir una orden normal en una nueva preorden.
                        if ($orden->tipo_flujo !== 'preorden') {
                            abort_unless(Carbon::createFromFormat('Y-m-d\TH:i:s', $request->fecha_programada)->isFuture(), 422, 'La fecha programada debe ser futura.');
                        }
                    }
                    $updateData['tipo_flujo'] = $tipoFlujo;
                    $updateData['fecha_programada'] = $tipoFlujo === 'preorden' ? $request->input('fecha_programada', $orden->fecha_programada) : null;
                    $updateData['estado_preorden'] = $tipoFlujo === 'preorden'
                        ? ($orden->estado_preorden ?: 'programada')
                        : null;
                }
                if (($request->has('total') && (float) $request->total !== (float) $orden->total)
                    || ($request->has('tipo_orden') && $request->tipo_orden !== $orden->tipo_orden)) {
                    $updateData['delivery_monto_esperado'] = null;
                    $updateData['delivery_cambio_preparado'] = false;
                    $updateData['delivery_cambio_preparado_por'] = null;
                    $updateData['delivery_cambio_preparado_en'] = null;
                }
                if ($request->has('estado')) {
                    $updateData['estado'] = $request->estado;
                }

                if (!empty($updateData)) {
                    $orden->update($updateData);
                }

                if ($estadoAnterior !== $orden->estado) {
                    $this->registrarCambio(
                        $orden,
                        null,
                        null,
                        $orden->estado === 'cancelado' ? 'orden_cancelada' : 'estado_cambiado',
                        null,
                        null,
                        ['estado' => $estadoAnterior],
                        ['estado' => $orden->estado],
                        $usuarioId,
                        $historialIds,
                    );
                }

                if ($request->has('items')) {
                    if ($esSolicitudCliente) {
                        ReservaStock::where('sesion_id', $orden->codigo_publico)->delete();
                        ReservaStockModificador::where('sesion_id', $orden->codigo_publico)->delete();
                    }
                    $huboUnidadesNuevas = $this->sincronizarDetallesOrden($orden, $request->items, $usuarioId, $historialIds, !$esSolicitudCliente, $mismoCliente);
                    $this->recalcularTotales($orden);
                    if ($huboUnidadesNuevas && in_array($orden->estado, ['listo', 'entregado'], true)) {
                        // Una unidad adicional vuelve a abrir trabajo sin tocar los estados
                        // de las unidades que Cocina/Parrilla ya finalizaron.
                        $orden->update([
                            'estado' => 'preparando',
                            'entregada_en' => null,
                        ]);
                    }
                }
                if ($request->has('items')) {
                    $destinos->sincronizar($orden, $destinosAnteriores);
                }
                if ($esSolicitudCliente) $this->reservarSolicitudClienteEditada($orden);

                $pagosTotales = PagoOrden::where('id_orden', $orden->id)->sum('monto_pagado');

                if ($request->has('devolucion')) {
                    $devolucion = $request->input('devolucion');
                    $montoDevolucion = round((float) $devolucion['monto_pagado'], 2);
                    $montoEntregado = round((float) $devolucion['monto_recibido'], 2);
                    $montoDisponible = round((float) $pagosTotales - (float) $orden->total, 2);

                    abort_if($montoDisponible <= 0, 422,
                        'La orden actualizada no tiene un saldo disponible para devolver.');
                    abort_if(abs($montoDevolucion - $montoDisponible) > 0.001, 422,
                        'La devolución debe ser exactamente de '.$this->montoLegible($montoDisponible).'.');
                    abort_if($montoEntregado + 0.001 < $montoDevolucion, 422,
                        'El monto entregado no puede ser menor que la devolución.');
                    abort_if($devolucion['metodo_pago'] === 'qr' && abs($montoEntregado - $montoDevolucion) > 0.001, 422,
                        'Una devolución por QR debe realizarse por el monto exacto.');

                    $cambioDevuelto = $devolucion['metodo_pago'] === 'efectivo'
                        ? round(max(0, $montoEntregado - $montoDevolucion), 2)
                        : 0;

                    if ($devolucion['metodo_pago'] === 'efectivo') {
                        $usuarioId = (int) auth('api')->id();
                        $caja = $this->cajaAbiertaDelUsuario($usuarioId, true);
                        abort_unless($caja, 422,
                            'No tienes acceso a una caja abierta para devolver efectivo.');
                        abort_if($this->efectivoDisponible($caja) < $montoDevolucion, 422,
                            'La caja actual no dispone de efectivo suficiente para realizar la devolución de '.$this->montoLegible($montoDevolucion).'.');
                        $cajaIdDevolucion = $caja->id;
                    }

                    $pagoOrigen = $this->pagoOrigenDeOrden($orden->id);
                    PagoOrden::create([
                        'id_orden' => $orden->id,
                        'caja_id' => $cajaIdDevolucion,
                        'user_id' => auth('api')->id(),
                        'monto_recibido' => -$montoEntregado,
                        'monto_pagado' => -$montoDevolucion,
                        'cambio_devuelto' => -$cambioDevuelto,
                        'metodo_pago' => $devolucion['metodo_pago'],
                        'tipo_pago' => 'devolucion',
                        'fecha_pago' => now(),
                        'pago_origen_id' => $pagoOrigen?->id,
                        'caja_origen_id' => $pagoOrigen?->caja_id,
                    ]);
                    $devolucionRegistrada = true;
                    $pagosTotales = PagoOrden::where('id_orden', $orden->id)->sum('monto_pagado');
                }

                abort_if($pagosTotales > (float) $orden->total + 0.001, 422,
                    'El nuevo total no puede quedar por debajo del monto ya pagado.');
                $orden->estado_pago = $pagosTotales <= 0
                    ? 'pendiente'
                    : ($pagosTotales < (float) $orden->total ? 'parcial' : 'completado');
                $orden->version = (int) $orden->version + 1;
                $orden->save();

                return $orden->fresh([
                    'user', 'cliente', 'mesa', 'pagos', 'detalles.producto.categoria', 'detalles.producto.combinaciones.opciones', 'detalles.estacion',
                    'detalles.opciones.modificadorOpcion',
                ]);
            });

            if ($ordenActualizada->esPreordenProgramada()) {
                app(\App\Services\PreordenAsignacionService::class)->asegurarAsignacion($ordenActualizada->id);
                $ordenActualizada->refresh();
                $this->emitirEventoSeguro(new PreordenActualizadaEvent($ordenActualizada), 'preorden_actualizada', $ordenActualizada->id);
                $this->emitirEventoSeguro(
                    ServicioFichaActualizadaEvent::desdeOrden($ordenActualizada, 'preorden_programada'),
                    'servicio_preorden_programada',
                    $ordenActualizada->id
                );
            } else {
                $this->emitirEventoSeguro(
                    new OrdenCocinaActualizadaEvent($ordenActualizada, $historialIds),
                    'orden_actualizada',
                    $ordenActualizada->id
                );
            }
            if ($devolucionRegistrada) {
                $this->emitirEventoSeguro(
                    new CajaActualizadaEvent((int) ($cajaIdDevolucion ?? 0), 'devolucion_registrada'),
                    'devolucion_registrada',
                    $ordenActualizada->id
                );
            }

            return response()->json([
                'message' => $devolucionRegistrada
                    ? 'Orden actualizada y devolución registrada exitosamente'
                    : 'Orden actualizada exitosamente',
                'orden' => $ordenActualizada,
            ], 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Exception $e) {
            if ($e instanceof \RuntimeException || $e instanceof \InvalidArgumentException) {
                return response()->json([
                    'message' => $e->getMessage()
                ], 422);
            }

            return response()->json([
                'message' => 'Error al actualizar la orden',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Cancela una venta sin borrar su evidencia: mantiene productos y pagos originales,
     * repone stock y registra una devolución que deja el saldo financiero en cero.
     */
    public function informacionCancelacion(string $id)
    {
        $orden = Orden::findOrFail($id);
        $pagado = round((float) PagoOrden::where('id_orden', $orden->id)->sum('monto_pagado'), 2);
        $pagoOrigen = $this->pagoOrigenDeOrden($orden->id);
        $cajaActual = $this->cajaAbiertaDelUsuario((int) auth('api')->id());
        $disponible = $cajaActual ? $this->efectivoDisponible($cajaActual) : 0;

        return response()->json([
            'monto_devolucion' => $pagado,
            'pago_origen_id' => $pagoOrigen?->id,
            'caja_origen_id' => $pagoOrigen?->caja_id,
            'caja_origen_estado' => $pagoOrigen?->caja?->estado,
            'caja_actual_id' => $cajaActual?->id,
            'efectivo_disponible' => $disponible,
            'faltante_efectivo' => max(0, round($pagado - $disponible, 2)),
        ]);
    }

    public function cancelarVenta(Request $request, string $id)
    {
        $request->validate([
            'expected_version' => 'required|integer|min:1',
            'metodo_pago' => 'nullable|in:efectivo,qr',
        ]);

        try {
            [$ordenCancelada, $cajaId, $historialIds, $stocksRepuestos] = DB::transaction(function () use ($request, $id) {
                $orden = Orden::lockForUpdate()->findOrFail($id);

                abort_if((int) $orden->version !== (int) $request->expected_version, 409,
                    'Esta orden fue modificada por otro cajero. Actualízala antes de cancelarla.');
                abort_if($orden->estado === 'cancelado', 422, 'La orden ya fue cancelada.');

                $pagado = round((float) PagoOrden::where('id_orden', $orden->id)->sum('monto_pagado'), 2);
                $pagoOrigen = $this->pagoOrigenDeOrden($orden->id);
                $cajaId = null;

                if ($pagado > 0) {
                    abort_unless($request->filled('metodo_pago'), 422,
                        'Selecciona el método con el que se realizará la devolución.');

                    if ($request->metodo_pago === 'efectivo') {
                        $usuarioId = auth('api')->id();
                        $caja = $this->cajaAbiertaDelUsuario((int) $usuarioId, true);

                        abort_unless($caja, 422, 'No tienes acceso a una caja abierta para devolver efectivo.');
                        $disponible = $this->efectivoDisponible($caja);
                        if ($disponible < $pagado) {
                            $faltante = round($pagado - $disponible, 2);
                            $origen = $pagoOrigen?->caja_id ? " El cobro original corresponde a la caja #{$pagoOrigen->caja_id}." : '';
                            abort(422, 'La caja actual #'.$caja->id.' solo dispone de '.$this->montoLegible($disponible)
                                .' y la devolución requiere '.$this->montoLegible($pagado).'.'.$origen
                                .' Registra un ingreso o traslado autorizado de '.$this->montoLegible($faltante).' antes de cancelar.');
                        }
                        $cajaId = $caja->id;
                    }
                }

                $stocksRepuestos = [];
                foreach (OrdenDetalle::with(['producto', 'opciones.modificadorOpcion'])->where('orden_id', $orden->id)->get() as $detalle) {
                    $producto = Producto::lockForUpdate()->find($detalle->producto_id);
                    if ($producto && $producto->maneja_stock && $producto->stock !== null) {
                        CosteoProductoService::reponer($producto, (int) $detalle->cantidad, CosteoProductoService::costoInventario($detalle->costo_partes));
                        app(\App\Services\StockPreparadoService::class)->ajustarPorVenta($producto, -(int) $detalle->cantidad);
                        $stocksRepuestos[$producto->id] = (int) $producto->fresh()->stock;
                    }
                    $opcionesDevueltas = [];
                    foreach ($detalle->opciones as $opcionDetalle) {
                        $opcion = ModificadorOpcion::lockForUpdate()->find($opcionDetalle->modificador_opcion_id);
                        if ($opcion?->maneja_stock && $opcion->stock !== null) {
                            $indice = $opcionesDevueltas[$opcion->id] ?? 0;
                            CosteoProductoService::reponer($opcion, (int) $detalle->cantidad, CosteoProductoService::costoOpcion($detalle->costo_partes, $opcion->id, $indice));
                            $opcionesDevueltas[$opcion->id] = $indice + 1;
                        }
                    }
                }

                if ($pagado > 0) {
                    PagoOrden::create([
                        'id_orden' => $orden->id,
                        'caja_id' => $cajaId,
                        'user_id' => auth('api')->id(),
                        'monto_recibido' => -$pagado,
                        'monto_pagado' => -$pagado,
                        'cambio_devuelto' => 0,
                        'metodo_pago' => $request->metodo_pago,
                        'tipo_pago' => 'devolucion',
                        'fecha_pago' => now(),
                        'pago_origen_id' => $pagoOrigen?->id,
                        'caja_origen_id' => $pagoOrigen?->caja_id,
                    ]);
                }

                $historialIds = [];
                $estadoAnterior = $orden->estado;
                $cancelacion = [
                    'estado' => 'cancelado',
                    // Una orden cancelada no debe reaparecer como deuda pendiente.
                    'estado_pago' => 'completado',
                    'version' => (int) $orden->version + 1,
                ];
                if ($orden->tipo_flujo === 'preorden') {
                    $cancelacion += [
                        'estado_preorden' => 'cancelada',
                        'preorden_cancelada_en' => now(),
                        'preorden_cancelada_por' => auth('api')->id(),
                    ];
                }
                $orden->update($cancelacion);
                $this->registrarCambio(
                    $orden, null, null, 'orden_cancelada', null, null,
                    ['estado' => $estadoAnterior, 'monto_pagado' => $pagado],
                    ['estado' => 'cancelado', 'monto_devuelto' => $pagado],
                    auth('api')->id(), $historialIds,
                );

                return [$orden->fresh(['pagos', 'detalles.producto']), $cajaId, $historialIds, $stocksRepuestos];
            });

            $this->emitirEventoSeguro(new OrdenCocinaActualizadaEvent($ordenCancelada, $historialIds), 'orden_cancelada', $ordenCancelada->id);
            if ($ordenCancelada->tipo_flujo === 'preorden') {
                $this->emitirEventoSeguro(new PreordenActualizadaEvent($ordenCancelada, 'preorden_cancelada'), 'preorden_cancelada', $ordenCancelada->id);
            }
            if ($cajaId) {
                event(new CajaActualizadaEvent($cajaId, 'devolucion_orden'));
            }
            foreach ($stocksRepuestos as $productoId => $stockFinal) {
                event(new StockActualizadoEvent((int) $productoId, (int) $stockFinal));
            }

            return response()->json([
                'message' => 'Orden cancelada y devolución registrada correctamente.',
                'orden' => $ordenCancelada,
            ]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return response()->json(['message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            return response()->json(['message' => 'No se pudo cancelar la orden.', 'error' => $e->getMessage()], 500);
        }
    }

    private function pagoOrigenDeOrden(int $ordenId): ?PagoOrden
    {
        return PagoOrden::with('caja')
            ->where('id_orden', $ordenId)
            ->where('monto_pagado', '>', 0)
            ->orderByDesc('id')
            ->first();
    }

    private function cajaAbiertaDelUsuario(int $usuarioId, bool $bloquear = false): ?Caja
    {
        $query = Caja::where(function ($query) use ($usuarioId) {
                $query->where('user_id', $usuarioId)
                    ->orWhereHas('usuarios', fn ($usuarios) => $usuarios->where('users.id', $usuarioId));
            })
            ->where('estado', 'abierta');

        if ($bloquear) $query->lockForUpdate();

        return $query->first();
    }

    private function efectivoDisponible(Caja $caja): float
    {
        $pagos = round((float) $caja->pagos()->where('metodo_pago', 'efectivo')->sum('monto_pagado'), 2);
        $ingresos = round((float) $caja->movimientos()->where('estado', 'ACTIVO')->where('tipo', 'INGRESO')->sum('monto'), 2);
        $retiros = round((float) $caja->movimientos()->where('estado', 'ACTIVO')->where('tipo', 'RETIRO')->sum('monto'), 2);
        $gastos = round((float) $caja->gastos()->where('estado', 'ACTIVO')->sum('monto'), 2);

        return round((float) $caja->monto_apertura + $pagos + $ingresos - $retiros - $gastos, 2);
    }

    private function montoLegible(float $monto): string
    {
        return 'Bs '.number_format($monto, 2, ',', '.');
    }

    public function corregirLlegadaPreorden(string $id, \App\Services\PreordenActivationService $activacion)
    {
        $orden = $activacion->corregirLlegada((int) $id, (int) auth('api')->id());
        return response()->json(['message'=>'La preorden vuelve a esperar al cliente. Preparación y pagos conservados.','orden'=>$orden]);
    }

    public function activarPreorden(string $id, \App\Services\PreordenActivationService $activacion)
    {
        try {
            $preorden = Orden::findOrFail($id);
            abort_if($preorden->tipo_orden === 'delivery', 422, 'El delivery se habilita automáticamente 3 minutos antes de la hora programada.');
            $orden = $activacion->activar((int) $id, auth('api')->id());

            return response()->json(['message' => 'Llegada confirmada. La preorden ya está activa.', 'orden' => $orden]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json(['message' => 'No se pudo activar la preorden.', 'error' => $e->getMessage()], 500);
        }
    }

    /** El broadcasting es complementario: nunca invalida una escritura ya confirmada. */
    private function emitirEventoSeguro(object $evento, string $tipo, int $ordenId): void
    {
        try {
            event($evento);
            if ($tipo === 'orden_creada') SendGrillOrderPush::dispatch($ordenId)->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('No se pudo publicar la notificación en tiempo real de la orden.', [
                'tipo' => $tipo,
                'orden_id' => $ordenId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Compara los detalles persistidos con el payload del POS sin recrearlos. */
    private function validarPrecioDisponible(?Producto $producto, array $item): void
    {
        if (!$producto || !$producto->activo) throw new \RuntimeException(($producto?->nombre ?? 'El producto').' está desactivado. Retíralo del carrito.');
        if (round((float) $producto->precio, 2) !== round((float) $item['precio_unitario'], 2)) {
            throw new \RuntimeException('El precio de '.$producto->nombre.' cambió a '.$producto->precio.'. Actualiza el carrito antes de continuar.');
        }
    }

    private function sincronizarDetallesOrden(Orden $orden, array $items, ?int $usuarioId, array &$historialIds, bool $ajustarInventario = true, bool $mismoCliente = true): bool
    {
        $detallesExistentes = $orden->detalles()
            ->with(['producto', 'estacion', 'opciones.modificadorOpcion'])
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        // El POS puede enviar una línea con cantidad mayor a uno. Internamente cada unidad
        // debe conservar su propio detalle para que su producción y entrega sean independientes.
        $items = collect($items)->flatMap(function (array $item) use ($detallesExistentes) {
            $cantidad = max(1, (int) $item['cantidad']);
            $original = $detallesExistentes->get($item['orden_detalle_id'] ?? null);
            // Algunas órdenes anteriores guardaban varias unidades en el mismo detalle.
            if ($original && (int) $original->cantidad === $cantidad && (int) $original->producto_id === (int) $item['producto_id']) {
                return [$item];
            }

            return collect(range(0, $cantidad - 1))->map(function (int $unidad) use ($item) {
                $unidadItem = $item;
                $unidadItem['cantidad'] = 1;
                if ($unidad > 0) {
                    unset($unidadItem['orden_detalle_id']);
                }

                return $unidadItem;
            });
        })->values()->all();

        $idsSolicitados = collect($items)
            ->pluck('orden_detalle_id')
            ->filter(fn ($id) => $id !== null)
            ->map(fn ($id) => (int) $id);
        if ($idsSolicitados->duplicates()->isNotEmpty()
            || $idsSolicitados->contains(fn ($id) => !$detallesExistentes->has($id))) {
            throw new \RuntimeException('Uno de los detalles enviados no pertenece a esta orden.');
        }

        // Una línea agrupada del POS conserva un ID y expande el resto como unidades nuevas.
        // Primero devolvemos al inventario las unidades antiguas que serán reemplazadas para
        // que el stock disponible no se valide dos veces durante una edición.
        $detallesExistentes
            ->filter(fn (OrdenDetalle $detalle) => !$idsSolicitados->contains((int) $detalle->id))
            ->each(function (OrdenDetalle $detalle) use ($orden, $usuarioId, &$historialIds, $ajustarInventario) {
                if ($ajustarInventario) {
                    $this->ajustarStock($detalle->producto, -(int) $detalle->cantidad, CosteoProductoService::costoInventario($detalle->costo_partes));
                    $this->ajustarStockOpcionesPorIds($detalle->opciones->pluck('modificador_opcion_id')->all(), -(int) $detalle->cantidad, $detalle->costo_partes);
                }
                $this->registrarCambio(
                    $orden, $detalle, $detalle->producto, 'detalle_eliminado', (int) $detalle->cantidad,
                    null, $this->datosDetalle($detalle), null, $usuarioId, $historialIds,
                );
                $detalle->opciones()->delete();
                $detalle->delete();
            });

        $idsRecibidos = [];
        $huboUnidadesNuevas = false;

        foreach ($items as $item) {
            $detalleId = $item['orden_detalle_id'] ?? null;
            $productoNuevo = Producto::with(['estacion', 'opciones.modificador', 'configuracionesModificador', 'combinaciones.opciones'])->lockForUpdate()->findOrFail($item['producto_id']);
            $combinacion = $this->resolverCombinacion($productoNuevo, $item['modificadores'] ?? [], $item['combinacion_id'] ?? null);
            $existente = $detalleId ? $detallesExistentes->get($detalleId) : null;
            $detalleParaDescuento = $ajustarInventario && $mismoCliente && $existente?->producto_id === $productoNuevo->id
                ? $existente : null;
            $descuento = $this->resolverDescuentoProducto($orden->cliente_id, $productoNuevo, $item, $detalleParaDescuento);
            if (!$existente || $existente->producto_id !== $productoNuevo->id) {
                $this->validarPrecioDisponible($productoNuevo, $item);
                $this->asegurarEstacionActiva($productoNuevo);
                $this->validarModificadoresProducto($productoNuevo, $item['modificadores'] ?? []);
            } elseif (round((float) $existente->precio_unitario, 2) !== round((float) $item['precio_unitario'], 2)) {
                throw new \RuntimeException('El precio de un producto ya vendido debe conservarse.');
            } elseif ($this->opcionesCambian($existente, $item['modificadores'] ?? [])) {
                $this->validarModificadoresProducto($productoNuevo, $item['modificadores'] ?? []);
            }
            $cantidadNueva = (int) $item['cantidad'];

            if ($detalleId) {
                if (isset($idsRecibidos[$detalleId]) || !$detallesExistentes->has($detalleId)) {
                    throw new \RuntimeException('El detalle enviado no pertenece a esta orden.');
                }
                $idsRecibidos[$detalleId] = true;
                /** @var OrdenDetalle $detalle */
                $detalle = $detallesExistentes->get($detalleId);
                $productoAnterior = $detalle->producto;
                $datosAnterior = $this->datosDetalle($detalle);

                if (!$ajustarInventario) {
                    // Las solicitudes todavía no descontaron existencias; se reservan al terminar la edición.
                } elseif ($detalle->producto_id !== $productoNuevo->id) {
                    $this->ajustarStock($productoAnterior, -(int) $detalle->cantidad, CosteoProductoService::costoInventario($detalle->costo_partes));
                    $this->ajustarStock($productoNuevo, $cantidadNueva);
                } else {
                    $this->ajustarStock($productoNuevo, $cantidadNueva - (int) $detalle->cantidad, CosteoProductoService::costoInventario($detalle->costo_partes));
                }

                $cambioCantidad = (int) $detalle->cantidad !== $cantidadNueva;
                $cambioBase = $cambioCantidad
                    || $detalle->producto_id !== $productoNuevo->id
                    || $detalle->producto_combinacion_id !== $combinacion?->id
                    || ($detalle->combinacion_nombre ?? null) !== ($combinacion?->nombre ?? null)
                    || (float) $detalle->precio_unitario !== (float) $item['precio_unitario']
                    || ($detalle->descuento_tipo ?? null) !== $descuento['tipo']
                    || (float) ($detalle->descuento_valor ?? 0) !== (float) ($descuento['valor'] ?? 0)
                    || (float) ($detalle->descuento_unitario ?? 0) !== (float) $descuento['monto']
                    || ($detalle->nota ?? null) !== ($item['nota'] ?? null)
                    || ($detalle->destino_entrega ?? 'mesa') !== ($item['destino_entrega'] ?? match ($orden->tipo_orden) {
                        'delivery' => 'delivery',
                        'to-go' => 'llevar',
                        default => 'mesa',
                    });

                $opcionesCambiaron = $this->opcionesCambian($detalle, $item['modificadores'] ?? []);
                $idsOpciones = array_column($item['modificadores'] ?? [], 'modificador_opcion_id');
                $partesAnteriores = $detalle->costo_partes;
                $costo = [];
                if ($ajustarInventario && $detalle->producto_id !== $productoNuevo->id) {
                    $costo = CosteoProductoService::captura($productoNuevo, $idsOpciones) ?: ['costo_unitario' => null, 'costo_partes' => null];
                } elseif ($ajustarInventario && $opcionesCambiaron && ($detalle->costo_partes['metodo'] ?? null) === 'opciones') {
                    $costo = CosteoProductoService::captura($productoNuevo, $idsOpciones, original: $detalle->costo_partes);
                }
                $detalle->fill([
                    ...$costo,
                    'producto_id' => $productoNuevo->id,
                    'producto_combinacion_id' => $combinacion?->id,
                    'combinacion_nombre' => $combinacion?->nombre,
                    // Si se sustituye el producto, nace un nuevo snapshot de estación.
                    // En cambios de cantidad/precio se mantiene intacto el snapshot original.
                    'estacion_id' => $detalle->producto_id !== $productoNuevo->id
                        ? $productoNuevo->estacion_id
                        : $detalle->estacion_id,
                    'cantidad' => $cantidadNueva,
                    'precio_unitario' => $item['precio_unitario'],
                    'descuento_tipo' => $descuento['tipo'],
                    'descuento_valor' => $descuento['valor'],
                    'descuento_unitario' => $descuento['monto'],
                    'nota' => $item['nota'] ?? null,
                    'destino_entrega' => $item['destino_entrega'] ?? match ($orden->tipo_orden) {
                        'delivery' => 'delivery',
                        'to-go' => 'llevar',
                        default => 'mesa',
                    },
                ]);
                if ($cantidadNueva > (int) $datosAnterior['cantidad'] || $detalle->producto_id !== $datosAnterior['producto_id']) {
                    $detalle->estado_cocina = 'pendiente';
                    $detalle->fecha_servido = null;
                }
                $detalle->save();

                $usaCosteoPorOpciones = ($partesAnteriores['metodo'] ?? null) === 'opciones';
                if ($ajustarInventario && $usaCosteoPorOpciones && ($opcionesCambiaron || $cambioCantidad)) {
                    $this->ajustarOpcionesCosteadas($detalle, $idsOpciones, (int) $datosAnterior['cantidad'], $partesAnteriores);
                }
                if ($opcionesCambiaron) {
                    if ($ajustarInventario && !$usaCosteoPorOpciones) {
                        $this->ajustarStockOpcionesPorIds($detalle->opciones->pluck('modificador_opcion_id')->all(), -1);
                        $this->ajustarStockOpcionesPorIds($idsOpciones, 1);
                    }
                    $detalle->opciones()->delete();
                    $this->crearOpcionesDetalle($detalle, $item['modificadores'] ?? []);
                }

                if ($cambioBase || $opcionesCambiaron) {
                    $this->registrarCambio(
                        $orden,
                        $detalle,
                        $productoNuevo,
                        'detalle_modificado',
                        (int) $datosAnterior['cantidad'],
                        $cantidadNueva,
                        $datosAnterior,
                        $this->datosDetalle($detalle->load(['producto', 'estacion', 'opciones.modificadorOpcion.modificador'])),
                        $usuarioId,
                        $historialIds,
                    );
                }
                continue;
            }

            if ($ajustarInventario) {
                $this->ajustarStock($productoNuevo, $cantidadNueva);
                $this->ajustarStockOpcionesPorIds(collect($item['modificadores'] ?? [])->pluck('modificador_opcion_id')->all(), 1);
            }
            $detalle = OrdenDetalle::create([
                ...($ajustarInventario ? CosteoProductoService::captura($productoNuevo, array_column($item['modificadores'] ?? [], 'modificador_opcion_id')) : []),
                'orden_id' => $orden->id,
                'producto_id' => $productoNuevo->id,
                'producto_combinacion_id' => $combinacion?->id,
                'combinacion_nombre' => $combinacion?->nombre,
                'estacion_id' => $productoNuevo->estacion_id,
                'cantidad' => $cantidadNueva,
                'precio_unitario' => $item['precio_unitario'],
                'descuento_tipo' => $descuento['tipo'],
                'descuento_valor' => $descuento['valor'],
                'descuento_unitario' => $descuento['monto'],
                'nota' => $item['nota'] ?? null,
                'destino_entrega' => $item['destino_entrega'] ?? match ($orden->tipo_orden) {
                    'delivery' => 'delivery',
                    'to-go' => 'llevar',
                    default => 'mesa',
                },
            ]);
            $this->crearOpcionesDetalle($detalle, $item['modificadores'] ?? []);
            // OrdenDetalle sincroniza su estación principal al guardarse. Esta segunda
            // sincronización ocurre con todas las opciones ya persistidas y garantiza
            // las dependencias de modificadores para la nueva unidad.
            app(\App\Services\KdsEstacionService::class)->sincronizarDetalle($detalle->fresh());
            $huboUnidadesNuevas = true;
            $this->registrarCambio(
                $orden,
                $detalle,
                $productoNuevo,
                'detalle_agregado',
                null,
                $cantidadNueva,
                null,
                $this->datosDetalle($detalle),
                $usuarioId,
                $historialIds,
            );
        }

        return $huboUnidadesNuevas;
    }

    private function resolverDescuentoProducto(?int $clienteId, Producto $producto, array $item, ?OrdenDetalle $detalle = null): array
    {
        if ($detalle) {
            $tipo = $detalle->descuento_tipo;
            $valor = $detalle->descuento_valor !== null ? (float) $detalle->descuento_valor : null;
            $tipoEnviado = array_key_exists('descuento_tipo', $item) ? $item['descuento_tipo'] : $tipo;
            $valorEnviado = array_key_exists('descuento_valor', $item) ? $item['descuento_valor'] : $valor;
            if ($tipoEnviado === $tipo && ($valorEnviado === null ? null : (float) $valorEnviado) === $valor) {
                return ['tipo' => $tipo, 'valor' => $valor, 'monto' => (float) $detalle->descuento_unitario];
            }
        }

        $configuracion = $clienteId
            ? ClienteProductoDescuento::where('cliente_id', $clienteId)
                ->where('producto_id', $producto->id)->where('activo', true)->first()
            : null;

        $solicitaEdicion = array_key_exists('descuento_tipo', $item) || array_key_exists('descuento_valor', $item);
        if (!$configuracion) {
            if ($solicitaEdicion && ($item['descuento_tipo'] ?? null) !== null) {
                throw new \RuntimeException('Este cliente no tiene descuento habilitado para '.$producto->nombre.'.');
            }
            return ['tipo' => null, 'valor' => null, 'monto' => 0.0];
        }

        $tipo = $item['descuento_tipo'] ?? $configuracion->tipo;
        $valor = round((float) ($item['descuento_valor'] ?? $configuracion->valor), 2);
        if ($tipo === 'porcentaje' && $valor > 100) {
            throw new \RuntimeException('El descuento de '.$producto->nombre.' no puede superar el 100%.');
        }

        // En una orden existente se conserva el precio al que se vendió el producto.
        // El descuento debe calcularse sobre ese precio, no sobre el precio actual del catálogo.
        $precio = round((float) ($item['precio_unitario'] ?? $producto->precio), 2);
        if ($tipo === 'monto' && $valor > $precio) {
            throw new \RuntimeException('El descuento de '.$producto->nombre.' no puede superar su precio de venta.');
        }
        $monto = $tipo === 'porcentaje' ? round($precio * $valor / 100, 2) : $valor;
        return ['tipo' => $tipo, 'valor' => $valor, 'monto' => round($monto, 2)];
    }

    private function recalcularTotales(Orden $orden): void
    {
        $detalles = $orden->detalles()->with('opciones')->get();
        $subtotal = $detalles->sum(fn (OrdenDetalle $detalle) =>
            ((float) $detalle->precio_unitario + (float) $detalle->opciones->sum('precio_extra')) * (int) $detalle->cantidad
        );
        $descuento = $detalles->sum(fn (OrdenDetalle $detalle) =>
            (float) ($detalle->descuento_unitario ?? 0) * (int) $detalle->cantidad
        );
        $orden->update([
            'subtotal' => round($subtotal, 2),
            'descuento' => round($descuento, 2),
            'total' => max(0, round($subtotal - $descuento, 2)),
        ]);
    }

    private function ajustarStock(?Producto $producto, int $diferenciaCantidad, ?array $costoDevuelto = null): void
    {
        if (!$producto || !$producto->maneja_stock || $producto->stock === null || $diferenciaCantidad === 0) {
            return;
        }

        $producto = Producto::lockForUpdate()->findOrFail($producto->id);
        if ($diferenciaCantidad > 0 && (int) $producto->stock < $diferenciaCantidad) {
            throw new \RuntimeException('No hay suficiente stock para el producto ' . $producto->nombre . '.');
        }

        if ($diferenciaCantidad < 0) {
            CosteoProductoService::reponer($producto, -$diferenciaCantidad, $costoDevuelto);
        } else {
            $producto->stock -= $diferenciaCantidad;
            $producto->save();
        }
        app(\App\Services\StockPreparadoService::class)->ajustarPorVenta($producto, $diferenciaCantidad);
    }

    private function asegurarEstacionActiva(Producto $producto): void
    {
        if (!$producto->estacion_id || !$producto->estacion?->activa) {
            throw new \RuntimeException('El producto ' . $producto->nombre . ' no tiene una estación de trabajo activa.');
        }
    }

    /** Valida pertenencia y la cantidad seleccionada en cada grupo. */
    private function validarModificadoresProducto(Producto $producto, array $modificadores): void
    {
        $elegidas = collect($modificadores)->pluck('modificador_opcion_id')->map(fn ($id) => (int) $id);
        $gruposActivos = $producto->opciones
            ->filter(fn ($opcion) => $opcion->modificador?->activo)
            ->groupBy('modificador_id');
        $opcionesActivas = $gruposActivos->flatten()->filter(fn ($opcion) => $opcion->activo);
        $permitidas = $opcionesActivas->pluck('id');
        if ($elegidas->diff($permitidas)->isNotEmpty()) {
            throw new \RuntimeException('Una opción elegida no pertenece al producto ' . $producto->nombre . '.');
        }
        $gruposActivos
            ->each(function ($opciones) use ($elegidas, $producto) {
                $modificador = $opciones->first()->modificador;
                $idsActivos = $opciones->filter(fn ($opcion) => $opcion->activo)->pluck('id');
                $cantidad = $elegidas->filter(fn ($id) => $idsActivos->contains($id))->count();
                $cantidadRequerida = $producto->configuracionesModificador->firstWhere('modificador_id', $modificador->id)?->cantidad_requerida;
                $cantidadEsMaxima = $modificador->usaLimiteMaximo();
                if ($cantidadRequerida !== null && $cantidadEsMaxima && $cantidad > (int) $cantidadRequerida) {
                    throw new \RuntimeException('Puedes elegir hasta ' . $cantidadRequerida . ' en “' . $modificador->nombre . '” para ' . $producto->nombre . '.');
                }
                if ($cantidadRequerida !== null && !$cantidadEsMaxima && $cantidad !== (int) $cantidadRequerida) {
                    throw new \RuntimeException('Debes elegir exactamente ' . $cantidadRequerida . ' en “' . $modificador->nombre . '” para ' . $producto->nombre . '.');
                }
                if ($cantidadRequerida === null && $modificador->requerido && $cantidad === 0) {
                    throw new \RuntimeException('Debes elegir una opción en “' . $modificador->nombre . '” para ' . $producto->nombre . '.');
                }
                if ($cantidadRequerida === null && $modificador->tipo === 'unico' && $cantidad > 1) {
                    throw new \RuntimeException('Solo puedes elegir una opción en “' . $modificador->nombre . '” para ' . $producto->nombre . '.');
                }
            });
    }

    /** $diferencia positiva descuenta; negativa devuelve al inventario compartido. */
    private function ajustarStockOpcionesPorIds(array $opcionIds, int $diferencia, ?array $partes = null): void
    {
        if ($diferencia === 0 || empty($opcionIds)) return;
        foreach (collect($opcionIds)->countBy() as $opcionId => $cantidad) {
            $opcion = ModificadorOpcion::lockForUpdate()->findOrFail($opcionId);
            if ($opcion->maneja_stock && $opcion->stock !== null) {
                if ($diferencia > 0 && $opcion->stock < $cantidad * $diferencia) {
                    throw new \RuntimeException('No hay suficientes unidades de ' . $opcion->nombre . '.');
                }
                if ($diferencia < 0 && ($partes['metodo'] ?? null) === 'opciones') {
                    for ($i = 0; $i < $cantidad; $i++) {
                        CosteoProductoService::reponer($opcion, -$diferencia, CosteoProductoService::costoOpcion($partes, (int) $opcionId, $i));
                    }
                } else {
                    $opcion->stock -= $cantidad * $diferencia;
                    $opcion->save();
                }
            }
        }
    }

    private function ajustarOpcionesCosteadas(OrdenDetalle $detalle, array $nuevas, int $cantidadAnterior, array $partes): void
    {
        $anteriores = $detalle->opciones->pluck('modificador_opcion_id')->countBy();
        $siguientes = collect($nuevas)->countBy();
        $ids = $anteriores->keys()->merge($siguientes->keys())->unique()->sort();
        foreach ($ids as $id) {
            $antes = $anteriores->get($id, 0);
            $despues = $siguientes->get($id, 0);
            $diferencia = $despues * $detalle->cantidad - $antes * $cantidadAnterior;
            if ($diferencia === 0) continue;
            if ($diferencia > 0) {
                $this->ajustarStockOpcionesPorIds([$id], $diferencia);
                continue;
            }
            $opcion = ModificadorOpcion::lockForUpdate()->findOrFail($id);
            if (!$opcion->maneja_stock || $opcion->stock === null) continue;
            $pendientes = -$diferencia;
            for ($i = $antes - 1; $i >= 0 && $pendientes > 0; $i--) {
                $cantidad = min($cantidadAnterior, $pendientes);
                CosteoProductoService::reponer($opcion, $cantidad, CosteoProductoService::costoOpcion($partes, (int) $id, $i));
                $pendientes -= $cantidad;
            }
        }
    }

    private function crearOpcionesDetalle(OrdenDetalle $detalle, array $modificadores): void
    {
        foreach ($modificadores as $modificador) {
            OrdenDetalleOpcion::create([
                'orden_detalle_id' => $detalle->id,
                'modificador_opcion_id' => $modificador['modificador_opcion_id'],
                'precio_extra' => $modificador['precio_extra'] ?? 0,
            ]);
        }
    }

    private function opcionesCambian(OrdenDetalle $detalle, array $modificadores): bool
    {
        $actuales = $detalle->opciones
            ->map(fn ($opcion) => [(int) $opcion->modificador_opcion_id, (float) $opcion->precio_extra])
            ->sort()
            ->values()
            ->all();
        $nuevas = collect($modificadores)
            ->map(fn ($opcion) => [(int) $opcion['modificador_opcion_id'], (float) ($opcion['precio_extra'] ?? 0)])
            ->sort()
            ->values()
            ->all();

        return $actuales !== $nuevas;
    }

    private function resolverCombinacion(Producto $producto, array $modificadores, ?int $combinacionId = null): ?ProductoCombinacion
    {
        $producto->loadMissing(['opciones', 'combinaciones.opciones']);
        $seleccionadas = collect($modificadores)
            ->pluck('modificador_opcion_id')
            ->map(fn ($id) => (int) $id)
            ->values();

        if ($combinacionId !== null) {
            $solicitada = $producto->combinaciones->firstWhere('id', (int) $combinacionId);
            if (!$solicitada || !$solicitada->activo) {
                throw new \RuntimeException('La combinación seleccionada ya no está disponible para ' . $producto->nombre . '.');
            }
            return $solicitada;
        }

        return $producto->combinaciones->first(function (ProductoCombinacion $combinacion) use ($seleccionadas, $producto) {
            if (!$combinacion->activo) return false;
            $idsEsperados = $combinacion->opciones->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
            $grupos = $combinacion->opciones->pluck('modificador_id')->map(fn ($id) => (int) $id)->unique();
            $idsDelGrupo = $producto->opciones->whereIn('modificador_id', $grupos)->pluck('id')->map(fn ($id) => (int) $id);
            $idsActuales = $seleccionadas->filter(fn ($id) => $idsDelGrupo->contains($id))->sort()->values();
            return $idsEsperados->all() === $idsActuales->all();
        });
    }

    private function datosDetalle(OrdenDetalle $detalle): array
    {
        $detalle->loadMissing(['producto', 'estacion', 'opciones.modificadorOpcion.modificador']);

        return [
            'detalle_id' => $detalle->id,
            'producto_id' => $detalle->producto_id,
            'producto_nombre' => $detalle->producto?->nombre,
            'combinacion_id' => $detalle->producto_combinacion_id,
            'combinacion_nombre' => $detalle->combinacion_nombre,
            'estacion_id' => $detalle->estacion_id,
            'estaciones_ids' => app(\App\Services\KdsEstacionService::class)->idsEstacionesDetalle($detalle)->all(),
            'estacion_nombre' => $detalle->estacion?->nombre,
            'cantidad' => (int) $detalle->cantidad,
            'precio_unitario' => (float) $detalle->precio_unitario,
            'nota' => $detalle->nota,
            'destino_entrega' => $detalle->destino_entrega,
            'modificadores' => $detalle->opciones
                ->map(fn ($opcion) => $opcion->modificadorOpcion?->nombre)
                ->filter()
                ->values()
                ->all(),
        ];
    }

    private function registrarCambio(
        Orden $orden,
        ?OrdenDetalle $detalle,
        ?Producto $producto,
        string $tipo,
        ?int $cantidadAnterior,
        ?int $cantidadNueva,
        ?array $datosAnterior,
        ?array $datosNuevo,
        ?int $usuarioId,
        array &$historialIds,
    ): void {
        $historial = HistorialCambioOrden::create([
            'orden_id' => $orden->id,
            'orden_detalle_id' => $detalle?->id,
            'user_id' => $usuarioId,
            'producto_id' => $producto?->id,
            'tipo_cambio' => $tipo,
            'cantidad_anterior' => $cantidadAnterior,
            'cantidad_nueva' => $cantidadNueva,
            'datos_anterior' => $datosAnterior,
            'datos_nuevo' => $datosNuevo,
        ]);
        $historialIds[] = $historial->id;
    }

    private function esMesero(): bool
    {
        return mb_strtolower(auth('api')->user()?->role?->nombre ?? '') === 'mesero';
    }

    private function resolverClientePorNombre(string $nombre, ?string $telefono = null): int
    {
        $nombre = trim($nombre);
        $cliente = Cliente::whereRaw('LOWER(TRIM(nombre)) = ?', [mb_strtolower($nombre)])->first();
        if (!$cliente) {
            $cliente = Cliente::create(['nombre' => $nombre, 'telefono' => $telefono]);
        } elseif (!$cliente->telefono && $telefono) {
            $cliente->update(['telefono' => $telefono]);
        }
        return (int) $cliente->id;
    }

    private function reservarSolicitudClienteEditada(Orden $orden): void
    {
        $orden->load(['detalles.producto', 'detalles.opciones.modificadorOpcion']);
        abort_if(!$orden->fecha_programada || $orden->fecha_programada->lt(now()->addMinutes(20)), 422,
            'La hora solicitada debe quedar al menos 20 minutos después de la hora actual.');
        $expira = now()->addMinutes(20);
        foreach ($orden->detalles->groupBy('producto_id') as $productoId => $detalles) {
            $producto = Producto::lockForUpdate()->findOrFail($productoId); $cantidad = (int) $detalles->sum('cantidad');
            if ($producto->maneja_stock && $producto->stock !== null) {
                $reservado = (int) ReservaStock::activas()->where('producto_id', $productoId)->sum('cantidad');
                $disponible = max(0, (int) $producto->stock - $reservado);
                abort_if($cantidad > $disponible, 422, "Stock insuficiente de {$producto->nombre}: hay {$disponible} y la solicitud necesita {$cantidad}.");
                ReservaStock::create(['producto_id' => $productoId, 'usuario_id' => null, 'sesion_id' => $orden->codigo_publico, 'cantidad' => $cantidad, 'expira_en' => $expira]);
            }
        }
        $usos = [];
        foreach ($orden->detalles as $detalle) foreach ($detalle->opciones as $opcion) {
            $id = (int) $opcion->modificador_opcion_id;
            $usos[$id] = ($usos[$id] ?? 0) + (int) $detalle->cantidad;
        }
        foreach ($usos as $opcionId => $cantidad) {
            $opcion = ModificadorOpcion::lockForUpdate()->findOrFail($opcionId);
            if ($opcion->maneja_stock && $opcion->stock !== null) {
                $reservado = (int) ReservaStockModificador::activas()->where('modificador_opcion_id', $opcionId)->sum('cantidad');
                $disponible = max(0, (int) $opcion->stock - $reservado);
                abort_if($cantidad > $disponible, 422, "Stock insuficiente de {$opcion->nombre}: hay {$disponible} y la solicitud necesita {$cantidad}.");
                ReservaStockModificador::create(['modificador_opcion_id' => $opcionId, 'usuario_id' => null, 'sesion_id' => $orden->codigo_publico, 'cantidad' => $cantidad, 'expira_en' => $expira]);
            }
        }
        $orden->update(['user_id' => auth('api')->id(), 'estado_solicitud' => 'pendiente', 'estado_preorden' => 'programada', 'estado' => 'pendiente', 'solicitud_expira_en' => $expira]);
    }

    private function autorizarMeseroSobrePreorden(Orden $orden): void
    {
        if (!$this->esMesero()) return;
        if ($this->esEdicionActivaDesdeServicio($orden)) return;
        // El modal de Servicio reúne las preórdenes programadas de todo el equipo.
        if (request()->hasHeader('X-Service-Request')
            && $orden->tipo_flujo === 'preorden'
            && $orden->estado_preorden === 'programada'
            && !in_array($orden->estado, ['cancelado', 'entregado'], true)) return;
        if ($orden->origen_registro === 'cliente' && in_array($orden->estado_solicitud, ['pendiente', 'vencida'], true)) return;
        abort_unless(
            $orden->tipo_flujo === 'preorden'
            && $orden->estado_preorden === 'programada'
            && (int) $orden->user_id === (int) auth('api')->id(),
            403,
            'Solo puedes consultar o editar tus preórdenes programadas.'
        );
    }

    private function esEdicionActivaDesdeServicio(Orden $orden): bool
    {
        if (!request()->hasHeader('X-Service-Request') || !$this->esMesero()) return false;
        if ($orden->estado === 'cancelado' || $orden->estado === 'entregado' || $orden->esPreordenProgramada()) return false;

        $usuarioId = (int) auth('api')->id();
        return (int) $orden->user_id === $usuarioId
            || (int) $orden->mesero_id === $usuarioId
            || $orden->asignacionesServicio()->where('mesero_id', $usuarioId)->exists();
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        DB::beginTransaction();

        try {
            $orden = Orden::findOrFail($id);

            if (!$orden) {
                return response()->json(['message' => 'Orden no encontrada'], 404);
            }

            foreach ($orden->detalles as $detalle) {
                $producto = Producto::lockForUpdate()->find($detalle->producto_id);
                if ($producto && $producto->maneja_stock && $producto->stock !== null) {
                    CosteoProductoService::reponer($producto, (int) $detalle->cantidad, CosteoProductoService::costoInventario($detalle->costo_partes));
                    app(\App\Services\StockPreparadoService::class)->ajustarPorVenta($producto, -(int) $detalle->cantidad);
                }
            }

            $orden->delete();
            DB::commit();

            return response()->json([
                'message' => 'Orden eliminada exitosamente.'
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al eliminar la orden',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
