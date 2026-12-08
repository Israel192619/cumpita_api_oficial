<?php

namespace App\Http\Controllers;

use App\Events\OrdenCocinaActualizadaEvent;
use App\Models\EstacionTrabajo;
use App\Models\HistorialCambioOrden;
use App\Models\Orden;
use App\Models\OrdenDetalle;
use App\Models\OrdenDetalleEstacion;
use App\Models\Producto;
use App\Services\KdsEstacionService;
use App\Services\ConfiguracionService;
use App\Services\KdsAsignacionService;
use App\Services\PreordenActivationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CocinaController extends Controller
{
    private const ESTADOS_LISTOS = ['listo_para_recoger', 'recogido', 'servido'];

    
    public function pedidos(
        Request $request,
        KdsAsignacionService $asignaciones,
        KdsEstacionService $kds,
        PreordenActivationService $activacionPreorden,
    )
    {
        $activacionPreorden->activarDeliveriesProximos();
        $request->validate(['orden_ids' => ['sometimes', 'array', 'min:1', 'max:100'],
            'orden_ids.*' => ['integer', 'min:1', 'distinct']]);
        $ids = $request->has('orden_ids') ? array_map('intval', $request->input('orden_ids')) : null;
        $fecha = $request->input('fecha', now()->toDateString());
        $estacion = $this->resolverEstacion($request);
        // Los servidos siguen disponibles en una sección compacta del KDS:
        // sirven para revisión y para corregir un toque accidental.
        $activos = ['pendiente', 'en_preparacion', 'listo_para_recoger', 'servido'];

        // Parrilla necesita conocer los pescados con 30 minutos de anticipación
        // para iniciar la cocción. Cocina conserva una ventana corta de 5 minutos.
        // La preorden sigue programada hasta que corresponda activarla.
        $inicioVentana = now();
        $minutosVentana = $estacion->codigo === 'PARRILLA' ? 30 : 5;
        $finVentana = $inicioVentana->copy()->addMinutes($minutosVentana);
        $tiposPreordenVentana = $estacion->codigo === 'PARRILLA'
            ? ['dine-in', 'to-go', 'delivery']
            : ['dine-in', 'to-go'];
        $preordenesTempranas = collect();
        if ($fecha === $inicioVentana->toDateString()) {
            $preordenesTempranas = Orden::when($ids !== null, fn ($query) => $query->whereKey($ids))->with([
                'cliente', 'mesa:id,numero', 'mesero:id,name', 'asignacionesServicio.mesero:id,name', 'detalles.producto.categoria',
                'detalles.estacion', 'detalles.estadosEstacion.estacion:id,nombre,codigo',
                'detalles.combinacion.opciones.modificador:id,nombre,estacion_id,color_fondo',
                'detalles.opciones.modificadorOpcion.modificador:id,nombre,estacion_id,color_fondo',
                'historialCambios' => fn ($query) => $query->whereIn('tipo_cambio', ['detalle_agregado', 'detalle_eliminado', 'detalle_modificado']),
            ])->where('tipo_flujo', 'preorden')->where('estado_preorden', 'programada')->where('estado', '!=', 'cancelado')->whereIn('tipo_orden', $tiposPreordenVentana)->where(fn ($q) => $q->whereNull('estado_solicitud')->orWhere('estado_solicitud', 'aceptada'))
                ->whereDate('fecha_programada', $fecha)
                // Si Caja o Servicio aún no la activó y la hora ya pasó, ambas
                // estaciones deben seguir viéndola: no debe desaparecer.
                // volver a desaparecer del tablero.
                ->where('fecha_programada', '<=', $finVentana)
                ->orderBy('fecha_programada')->get();

        }

        $ordenes = Orden::when($ids !== null, fn ($query) => $query->whereKey($ids))->with([
            'cliente', 'mesa:id,numero', 'mesero:id,name', 'asignacionesServicio.mesero:id,name', 'detalles.producto.categoria',
            'detalles.estacion', 'detalles.estadosEstacion.estacion:id,nombre,codigo',
            'detalles.combinacion.opciones.modificador:id,nombre,estacion_id,color_fondo',
            'detalles.opciones.modificadorOpcion.modificador:id,nombre,estacion_id,color_fondo',
            'historialCambios' => fn ($query) => $query->whereIn('tipo_cambio', ['detalle_agregado', 'detalle_eliminado', 'detalle_modificado']),
        ])->operativas()->deFechaOperativa($fecha)
            ->whereIn('estado', ['pendiente', 'preparando', 'listo'])
            ->where(function ($query) use ($estacion, $activos) {
                $query->whereHas('detalles.estadosEstacion', fn ($query) => $query
                    ->where('estacion_id', $estacion->id)->whereIn('estado', $activos))
                    ->orWhereHas('detalles.opciones.modificadorOpcion.modificador', fn ($query) => $query
                        ->where('estacion_id', $estacion->id));
            })
            ->orderBy('created_at')->get();

        // Repara estados secundarios faltantes en órdenes creadas antes de
        // que se sincronizaran las opciones por estación. Sin esto, un pescado
        // con guarniciones de Cocina solo aparece después de que Parrilla lo
        // marca listo, aunque debería verse bloqueado desde la activación.
        $kds->sincronizar($ordenes->pluck('detalles')->flatten());
        // Recargar solo los estados sobre los detalles existentes. Recargar
        // detalles desde ordenes descarta producto, categoria y opciones.
        $detalles = new \Illuminate\Database\Eloquent\Collection($ordenes->pluck('detalles')->flatten()->all());
        $detalles->load('estadosEstacion.estacion:id,nombre,codigo');

        // Solo el último movimiento de entrega por destino puede marcar una ficha reabierta.
        $reabiertosPorOrden = HistorialCambioOrden::query()
            ->whereIn('orden_id', $ordenes->modelKeys())
            ->whereNull('orden_detalle_id')
            ->where('datos_nuevo->origen', 'servicio_ficha')
            ->whereIn('datos_nuevo->accion', ['entregar', 'deshacer_entrega'])
            ->orderByDesc('id')->get(['orden_id', 'datos_nuevo'])
            ->groupBy('orden_id')->map(fn ($movimientos) => array_fill_keys(
                $movimientos->unique('datos_nuevo.destino_entrega')
                    ->where('datos_nuevo.accion', 'deshacer_entrega')
                    ->pluck('datos_nuevo.detalle_ids_reabiertos')->filter()->flatten()->all(),
                true,
            ));

        $ordenes = $ordenes
            ->map(fn (Orden $orden) => $this->proyectarOrden($orden, $estacion->id, $activos, $reabiertosPorOrden->get($orden->id, [])))
            ->filter(fn (array $orden) => count($orden['detalles']) > 0)
            ->values();

        $preordenesTempranas = $preordenesTempranas
            ->map(function (Orden $orden) use ($estacion, $activos) {
                $data = $this->proyectarOrden($orden, $estacion->id, $activos);
                $data['preorden_temprana'] = true;
                $data['preorden_cliente_no_llego'] = $orden->fecha_programada?->isPast() ?? false;
                return $data;
            })
            ->filter(fn (array $orden) => count($orden['detalles']) > 0)
            ->values();
        $ordenes = $ordenes->concat($preordenesTempranas)->values();
        $ordenes = $this->separarFichasPorDestino($ordenes);

        // Recalcular también durante la consulta hace que los indicadores se
        // recuperen aunque se haya perdido un evento del canal en tiempo real.
        $asignaciones->sincronizarAsignaciones($estacion->id);
        $porOrden = $asignaciones->asignacionesParaEstacion($estacion->id);
        $ordenes = $ordenes->map(function (array $orden) use ($porOrden) {
            $orden['asignacion'] = $porOrden[$orden['id']] ?? null;
            return $orden;
        })->values();

        // Una preorden activada siempre encabeza el tablero: al ser excepcional,
        // debe atenderse antes que cualquier orden normal, incluso si esta última
        // ya había comenzado a prepararse.
        $ordenes = $this->priorizarPreordenesActivadas($ordenes);

        // La posición de una ficha no cambia cuando Parrilla libera uno de sus
        // productos. Solo cambia el estado del producto dentro de la misma
        // ficha, evitando que el operador pierda de vista el resto del pedido.

        $preordenes = Orden::when($ids !== null, fn ($query) => $query->whereKey($ids))->with([
            'cliente', 'mesa:id,numero', 'mesero:id,name', 'asignacionesServicio.mesero:id,name',
            'detalles.producto.categoria', 'detalles.estacion',
            'detalles.combinacion.opciones.modificador:id,nombre,estacion_id,color_fondo',
            'detalles.opciones.modificadorOpcion.modificador:id,nombre,estacion_id,color_fondo',
        ])->where('tipo_flujo', 'preorden')->where('estado_preorden', 'programada')->where('estado', '!=', 'cancelado')->where(fn ($q) => $q->whereNull('estado_solicitud')->orWhere('estado_solicitud', 'aceptada'))
            ->whereDate('fecha_programada', $fecha)
            ->whereNotIn('id', $preordenesTempranas->pluck('id'))
            ->orderBy('fecha_programada')->get()
            ->map(fn (Orden $orden) => $this->proyectarPreorden($orden, $estacion->id))
            ->filter(fn (array $orden) => count($orden['detalles']) > 0)->values();
        $preordenes = $this->separarFichasPorDestino($preordenes);

        return response()->json([
            'orden_ids' => $ids,
            'asignaciones' => (object) $porOrden,
            'ordenes' => $ordenes,
            'preordenes_programadas' => $preordenes,
            'estacion' => $estacion->only(['id', 'nombre', 'codigo']),
            'estaciones_disponibles' => $this->estacionesDisponibles(),
            'voz_parrilla_habilitada' => $estacion->codigo === 'PARRILLA' && app(ConfiguracionService::class)->vozParrillaHabilitada(),
            'stock_preparado' => $estacion->codigo === 'PARRILLA' ? $this->stockPreparadoParrilla($estacion->id) : [],
        ]);
    }

    public function registrarStockPreparado(Request $request, Producto $producto, \App\Services\StockPreparadoService $stockPreparado)
    {
        $data = $request->validate(['cantidad' => ['required', 'integer', 'min:1', 'max:500']]);
        $estacion = $this->resolverEstacion($request);
        abort_unless($estacion->codigo === 'PARRILLA', 403, 'Esta acción corresponde a Parrilla.');
        abort_unless((int) $producto->estacion_id === (int) $estacion->id, 422, 'El producto no pertenece a Parrilla.');

        $producto = DB::transaction(fn () => $stockPreparado->registrarPreparados($producto, (int) $data['cantidad']));
        return response()->json([
            'message' => 'Pescados cortados registrados.',
            'producto_id' => (int) $producto->id,
            'stock_preparado' => (int) ($producto->stock_preparado ?? 0),
            'faltan_preparar' => (int) ($producto->stock_pendiente_preparar ?? 0),
        ]);
    }

    public function actualizarDetalle(Request $request, OrdenDetalle $detalle, KdsEstacionService $kds, KdsAsignacionService $asignaciones)
    {
        $data = $request->validate([
            'estacion_id' => ['required', 'integer', 'exists:estaciones_trabajo,id'],
            'estado_cocina' => ['required', 'in:pendiente,en_preparacion,listo_para_recoger,recogido,servido'],
        ]);
        $estacion = $this->resolverEstacion($request, (int) $data['estacion_id']);

        $detalle->loadMissing('orden');
        if ($detalle->orden?->esPreordenProgramada()) {
            abort(422, 'La preorden aún no está activa. Debe activarla un mesero o cajero antes de cambiar su estado.');
        }

        $resultado = DB::transaction(function () use ($detalle, $data, $estacion, $kds) {
            $detalle = OrdenDetalle::lockForUpdate()->findOrFail($detalle->id);
            $kds->sincronizarDetalle($detalle);
            $estado = OrdenDetalleEstacion::where('orden_detalle_id', $detalle->id)
                ->where('estacion_id', $estacion->id)->lockForUpdate()->firstOrFail();

            if (
                $estacion->codigo === 'PARRILLA'
                && $estado->estado === 'servido'
                && $data['estado_cocina'] !== 'servido'
            ) {
                $cocinaYaTrabajo = OrdenDetalleEstacion::where('orden_detalle_id', $detalle->id)
                    ->where('estacion_id', '!=', $estacion->id)
                    ->whereNotIn('estado', ['pendiente'])
                    ->exists();

                abort_if($cocinaYaTrabajo, 422, 'No se puede revertir Parrilla porque Cocina ya trabajó este producto.');
            }

            $estado->update([
                'estado' => $data['estado_cocina'],
                'fecha_servido' => $data['estado_cocina'] === 'servido' ? now() : null,
            ]);

            $estados = $detalle->estadosEstacion()->pluck('estado');
            $completo = $estados->isNotEmpty() && $estados->every(fn ($valor) => in_array($valor, self::ESTADOS_LISTOS, true));
            $detalle->update([
                'estado_cocina' => $completo ? 'servido' : 'pendiente',
                'fecha_servido' => $completo ? now() : null,
            ]);

            $orden = Orden::lockForUpdate()->findOrFail($detalle->orden_id);
            $pendiente = OrdenDetalleEstacion::whereHas('detalle', fn ($query) => $query->where('orden_id', $orden->id))
                ->whereNotIn('estado', ['servido', 'recogido'])->exists();
            $orden->update(['estado' => $pendiente ? 'preparando' : 'listo']);

            return [
                'orden' => $orden->fresh(), 'detalle' => $detalle,
                'estado' => $estado->fresh('estacion:id,nombre,codigo'),
                'preparacion' => $kds->preparacionServicio($detalle->withoutRelations()->load('estadosEstacion.estacion:id,codigo')),
                'orden_estado' => $orden->estado, 'orden_id' => $orden->id,
            ];
        });

        $asignaciones->sincronizarAsignaciones($estacion->id);

        event(new OrdenCocinaActualizadaEvent($resultado['orden'], [], 'kds', [[
            'id' => (int) $resultado['detalle']->id,
            'listo' => $resultado['detalle']->estado_cocina === 'servido',
            'servido' => $resultado['detalle']->estado_cocina === 'servido',
            'preparacion' => $resultado['preparacion'],
        ]]));
        unset($resultado['orden'], $resultado['preparacion']);
        return response()->json($resultado);
    }

    public function actualizarDetalles(Request $request, KdsEstacionService $kds, KdsAsignacionService $asignaciones)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['required', 'integer', 'distinct', 'exists:orden_detalles,id'],
            'estacion_id' => ['required', 'integer', 'exists:estaciones_trabajo,id'],
            'estado_cocina' => ['required', 'in:pendiente,servido'],
            'confirmacion_voz' => ['sometimes', 'required', 'array:orden_id,version'],
            'confirmacion_voz.orden_id' => ['required_with:confirmacion_voz', 'integer', 'min:1'],
            'confirmacion_voz.version' => ['required_with:confirmacion_voz', 'integer', 'min:1'],
        ]);
        $estacion = $this->resolverEstacion($request, (int) $data['estacion_id']);
        $voz = $data['confirmacion_voz'] ?? null;
        if ($voz) {
            abort_unless($estacion->codigo === 'PARRILLA' && $data['estado_cocina'] === 'servido'
                && app(ConfiguracionService::class)->vozParrillaHabilitada(), 403, 'El asistente de voz de Parrilla está deshabilitado o la acción no está permitida.');
        }

        $resultado = DB::transaction(function () use ($data, $estacion, $kds, $voz) {
            $detalles = OrdenDetalle::with('orden')->whereIn('id', $data['ids'])
                ->orderBy('id')->lockForUpdate()->get();
            if ($voz) {
                abort_if($detalles->count() !== count($data['ids']) || $detalles->contains(
                    fn ($detalle) => (int) $detalle->orden_id !== (int) $voz['orden_id'] || (int) $detalle->estacion_id !== (int) $estacion->id
                ), 409, 'Los productos de esta ficha cambiaron. Consulta la ficha de nuevo.');
            }

            foreach ($detalles as $detalle) {
                if ($detalle->orden?->esPreordenProgramada()) {
                    abort(422, 'La preorden aún no está activa. Debe activarla un mesero o cajero antes de cambiar su estado.');
                }

                $kds->sincronizarDetalle($detalle);
                $estado = OrdenDetalleEstacion::where('orden_detalle_id', $detalle->id)
                    ->where('estacion_id', $estacion->id)->lockForUpdate()->firstOrFail();
                abort_if($voz && !in_array($estado->estado, ['pendiente', 'en_preparacion'], true), 409,
                    'El estado de esta ficha cambió. Consulta la ficha de nuevo.');

                if (
                    $estacion->codigo === 'PARRILLA'
                    && $estado->estado === 'servido'
                    && $data['estado_cocina'] !== 'servido'
                ) {
                    $cocinaYaTrabajo = OrdenDetalleEstacion::where('orden_detalle_id', $detalle->id)
                        ->where('estacion_id', '!=', $estacion->id)
                        ->whereNotIn('estado', ['pendiente'])->exists();
                    abort_if($cocinaYaTrabajo, 422, 'No se puede revertir Parrilla porque Cocina ya trabajó este producto.');
                }

                $estado->update([
                    'estado' => $data['estado_cocina'],
                    'fecha_servido' => $data['estado_cocina'] === 'servido' ? now() : null,
                ]);

                $estados = $detalle->estadosEstacion()->pluck('estado');
                $completo = $estados->isNotEmpty() && $estados->every(fn ($valor) => in_array($valor, self::ESTADOS_LISTOS, true));
                $detalle->update([
                    'estado_cocina' => $completo ? 'servido' : 'pendiente',
                    'fecha_servido' => $completo ? now() : null,
                ]);
            }

            $ordenes = Orden::whereIn('id', $detalles->pluck('orden_id')->unique())
                ->when($voz, fn ($query) => $query->operativas()->deFechaOperativa(now()->toDateString()))
                ->orderBy('id')->lockForUpdate()->get();
            abort_if($voz && $ordenes->isEmpty(), 409, 'La ficha ya no está activa para el día de hoy.');
            foreach ($ordenes as $orden) {
                abort_if($voz && ((int) $orden->version !== (int) $voz['version']
                    || !in_array($orden->estado, ['pendiente', 'preparando', 'listo'], true) || $orden->esPreordenProgramada()),
                    409, 'Esta ficha cambió o ya no está activa. Consulta la ficha de nuevo.');
                $pendiente = OrdenDetalleEstacion::whereHas('detalle', fn ($query) => $query->where('orden_id', $orden->id))
                    ->whereNotIn('estado', ['servido', 'recogido'])->exists();
                $orden->update(['estado' => $pendiente ? 'preparando' : 'listo']);
            }

            $detalles->load('estadosEstacion.estacion:id,codigo');
            return [
                'detalle_ids' => $detalles->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'estados_detalles' => $detalles->groupBy('orden_id')->map(fn ($items) => $items->map(fn ($detalle) => [
                    'id' => (int) $detalle->id,
                    'listo' => $detalle->estado_cocina === 'servido',
                    'servido' => $detalle->estado_cocina === 'servido',
                    'preparacion' => $kds->preparacionServicio($detalle),
                ])->values()->all()),
                'ordenes' => $ordenes->map(fn ($orden) => $orden->fresh())->values(),
            ];
        });

        $asignaciones->sincronizarAsignaciones($estacion->id);
        foreach ($resultado['ordenes'] as $orden) event(new OrdenCocinaActualizadaEvent($orden, [], 'kds', $resultado['estados_detalles']->get($orden->id, [])));

        return response()->json([
            'detalle_ids' => $resultado['detalle_ids'],
            'ordenes' => $resultado['ordenes']->map(fn ($orden) => [
                'orden_id' => (int) $orden->id,
                'orden_estado' => $orden->estado,
            ])->values(),
        ]);
    }

    public function registrarSesion(Request $request, KdsAsignacionService $asignaciones)
    {
        $data = $request->validate(['estacion_id' => ['required', 'integer', 'exists:estaciones_trabajo,id']]);
        $estacion = $this->resolverEstacion($request, (int) $data['estacion_id']);
        $usuario = auth('api')->user();
        abort_unless($usuario, 401);
        $resultado = $asignaciones->registrarSesion($usuario, $estacion->id);
        if ($resultado['cola_cambio']) event(new \App\Events\KdsColaActualizadaEvent());

        return response()->json(['sesion' => $resultado['sesion']->only(['id', 'color', 'ultima_actividad'])]);
    }

    public function preordenesProximas(Request $request, PreordenActivationService $activacionPreorden)
    {
        $activacionPreorden->activarDeliveriesProximos();
        $fecha = $request->input('fecha', now()->toDateString());
        $estacion = $this->resolverEstacion($request);
        if ($fecha !== now()->toDateString()) {
            return response()->json(['ids' => []]);
        }

        return response()->json([
            'ids' => Orden::where('tipo_flujo', 'preorden')->where('estado_preorden', 'programada')->where('estado', '!=', 'cancelado')
                ->whereIn('tipo_orden', $estacion->codigo === 'PARRILLA' ? ['dine-in', 'to-go', 'delivery'] : ['dine-in', 'to-go'])
                ->where(fn ($q) => $q->whereNull('estado_solicitud')->orWhere('estado_solicitud', 'aceptada'))
                ->whereDate('fecha_programada', $fecha)
                ->where('fecha_programada', '<=', now()->addMinutes($estacion->codigo === 'PARRILLA' ? 30 : 5))
                ->orderBy('fecha_programada')->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ]);
    }

    private function resolverEstacion(Request $request, ?int $forzada = null): EstacionTrabajo
    {
        $usuario = auth('api')->user();
        $rol = mb_strtolower($usuario?->role?->nombre ?? '');
        $privilegiado = in_array($rol, ['admin', 'administrador', 'gerente'], true);
        $solicitada = $forzada ?? ($request->filled('estacion_id') ? (int) $request->input('estacion_id') : null);
        if (!$solicitada && $request->filled('estacion')) {
            $solicitada = EstacionTrabajo::whereRaw('LOWER(codigo) = ?', [mb_strtolower($request->input('estacion'))])
                ->value('id');
        }

        if (!$privilegiado) {
            abort_unless($usuario?->estacion_id, 403, 'El usuario no tiene una estación de trabajo asignada.');
            abort_if($solicitada && $solicitada !== (int) $usuario->estacion_id, 403, 'No tienes acceso a esa estación.');
            $solicitada = (int) $usuario->estacion_id;
        }

        $query = EstacionTrabajo::where('activa', true)->whereIn('codigo', ['COCINA', 'PARRILLA']);
        if ($solicitada) return $query->findOrFail($solicitada);
        return $query->orderByRaw("CASE WHEN codigo = 'COCINA' THEN 0 ELSE 1 END")->firstOrFail();
    }

    private function estacionesDisponibles()
    {
        $usuario = auth('api')->user();
        $rol = mb_strtolower($usuario?->role?->nombre ?? '');
        $privilegiado = in_array($rol, ['admin', 'administrador', 'gerente'], true);
        return EstacionTrabajo::where('activa', true)->whereIn('codigo', ['COCINA', 'PARRILLA'])
            ->when(!$privilegiado, fn ($query) => $query->whereKey($usuario?->estacion_id))
            ->orderBy('orden')->get(['id', 'nombre', 'codigo']);
    }

    private function proyectarOrden(Orden $orden, int $estacionId, array $activos, array $reabiertos = []): array
    {
        $data = $orden->toArray();
        unset($data['historial_cambios']);
        $data['observaciones'] = $orden->comentarioGeneral();
        $data['es_mixta'] = $this->esMixta($orden);
        $data['detalles'] = $orden->detalles->map(function (OrdenDetalle $detalle) use ($estacionId, $activos, $reabiertos) {
            $estado = $detalle->estadosEstacion->firstWhere('estacion_id', $estacionId);
            if (!$estado || !in_array($estado->estado, $activos, true)) return null;
            $bloqueado = false;
            if ((int) $detalle->estacion_id !== $estacionId) {
                $estadoPrincipal = $detalle->estadosEstacion->firstWhere('estacion_id', (int) $detalle->estacion_id);
                $bloqueado = $estadoPrincipal && !in_array($estadoPrincipal->estado, self::ESTADOS_LISTOS, true);
            }
            $detalleData = $detalle->toArray();
            $detalleData['combinacion_nombre'] = $detalle->combinacion?->nombre ?? $detalle->combinacion_nombre;
            $detalleData['estado_cocina'] = $estado->estado;
            if (isset($reabiertos[$detalle->id])) {
                $detalleData['entrega_deshecha'] = true;
            }
            $detalleData['estado_estacion_id'] = $estado->id;
            $detalleData['incluye_producto'] = (int) $detalle->estacion_id === $estacionId;
            $detalleData['bloqueado'] = $bloqueado;
            $detalleData['listo_para_atender'] = !$bloqueado && (int) $detalle->estacion_id !== $estacionId;
            $detalleData['combinacion_ajustes'] = $this->ajustesCombinacion($detalle, $estacionId);
            $detalleData['combinacion_resumen'] = $this->resumenCombinacion($detalle, $estacionId);
            $detalleData['opciones'] = $detalle->opciones
                ->filter(fn ($opcion) => (int) ($opcion->modificadorOpcion?->modificador?->estacion_id ?? 0) === $estacionId)
                ->values()->toArray();
            return $detalleData;
        })->filter()->values()->all();
        $avisos = app(\App\Services\ServicioCambiosFichaService::class);
        $defecto = $data['es_mixta'] ? null : $this->destinoKds(null, $orden->tipo_orden);
        $data['cambios_por_destino'] = collect($data['detalles'])
            ->map(fn ($detalle) => $this->destinoKds($detalle['destino_entrega'] ?? null, $orden->tipo_orden))
            ->unique()->mapWithKeys(fn ($destino) => [$destino => $avisos->paraDestino($orden, $destino, $defecto, $estacionId)]);
        return $data;
    }

    private function proyectarPreorden(Orden $orden, int $estacionId): array
    {
        return [
            'id' => $orden->id,
            'numero_orden' => $orden->numero_orden,
            'fecha_programada' => $orden->fecha_programada,
            'tipo_orden' => $orden->tipo_orden,
            'tipo_flujo' => $orden->tipo_flujo,
            'estado_preorden' => $orden->estado_preorden,
            'es_mixta' => $this->esMixta($orden),
            'cliente' => $orden->cliente,
            'mesa' => $orden->mesa,
            'mesero' => $orden->mesero,
            'asignaciones_servicio' => $orden->asignacionesServicio->toArray(),
            'observaciones' => $orden->comentarioGeneral(),
            'bloqueada' => true,
            'detalles' => $orden->detalles->map(function (OrdenDetalle $detalle) use ($estacionId) {
                $opciones = $detalle->opciones->filter(
                    fn ($opcion) => (int) ($opcion->modificadorOpcion?->modificador?->estacion_id ?? 0) === $estacionId
                )->values();
                if ((int) $detalle->estacion_id !== $estacionId && $opciones->isEmpty()) return null;
                $data = $detalle->toArray();
                $data['combinacion_nombre'] = $detalle->combinacion?->nombre ?? $detalle->combinacion_nombre;
                $data['incluye_producto'] = (int) $detalle->estacion_id === $estacionId;
                $data['bloqueado'] = true;
                $data['combinacion_ajustes'] = $this->ajustesCombinacion($detalle, $estacionId);
                $data['combinacion_resumen'] = $this->resumenCombinacion($detalle, $estacionId);
                $data['opciones'] = $opciones->toArray();
                return $data;
            })->filter()->values()->all(),
        ];
    }

    /** Una sola orden de cobro puede producir fichas operativas independientes por destino. */
    private function separarFichasPorDestino($ordenes)
    {
        return $ordenes->flatMap(function (array $orden) {
            $grupos = collect($orden['detalles'] ?? [])->groupBy(
                fn (array $detalle) => $this->destinoKds($detalle['destino_entrega'] ?? null, $orden['tipo_orden'])
            );
            $asignaciones = collect($orden['asignaciones_servicio'])->keyBy('destino_entrega');
            $cambios = $orden['cambios_por_destino'] ?? [];
            unset($orden['asignaciones_servicio'], $orden['cambios_por_destino']);

            return $grupos->map(function ($detalles, string $destino) use ($orden, $asignaciones, $cambios) {
                $ficha = $orden;
                $ficha['cambios'] = $cambios[$destino] ?? [];
                $ficha['detalles'] = $detalles->values()->all();
                $ficha['destino_entrega'] = $destino;
                $ficha['sufijo_ficha'] = $orden['es_mixta'] ? match ($destino) {
                    'mesa' => 'A',
                    'llevar' => 'B',
                    'delivery' => 'C',
                } : null;
                if ($orden['es_mixta']) {
                    $responsableProgramado = ($orden['estado_preorden'] ?? null) === 'programada'
                        ? ($orden['mesero'] ?? null) : null;
                    $ficha['mesero'] = $asignaciones->get($destino)['mesero'] ?? $responsableProgramado;
                    $ficha['mesero_id'] = data_get($ficha['mesero'], 'id');
                }
                $ficha['ficha_clave'] = $orden['id'].'-'.$destino;
                $ficha['tipo_orden_original'] = $orden['tipo_orden'];
                $ficha['tipo_orden'] = match ($destino) {
                    'mesa' => 'dine-in',
                    'llevar' => 'to-go',
                    'delivery' => 'delivery',
                };
                return $ficha;
            })->values();
        })->values();
    }

    private function esMixta(Orden $orden): bool
    {
        // La letra identifica el destino en todo el pedido, incluso si esta estación solo prepara uno.
        return $orden->detalles
            ->map(fn (OrdenDetalle $detalle) => $this->destinoKds($detalle->destino_entrega, $orden->tipo_orden))
            ->unique()->count() > 1;
    }

    private function destinoKds(?string $destino, ?string $tipoOrden): string
    {
        if (in_array($destino, ['mesa', 'llevar', 'delivery'], true)) return $destino;

        return match ($tipoOrden) {
            'delivery' => 'delivery',
            'to-go' => 'llevar',
            default => 'mesa',
        };
    }

    private function stockPreparadoParrilla(int $estacionId): array
    {
        return Producto::where('activo', true)
            ->where('estacion_id', $estacionId)
            ->where('maneja_stock_preparado', true)
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'stock', 'stock_preparado', 'stock_pendiente_preparar'])
            ->map(function (Producto $producto) {
                return [
                    'producto_id' => (int) $producto->id,
                    'producto' => $producto->nombre,
                    'stock_total' => (int) ($producto->stock ?? 0),
                    'stock_preparado' => (int) ($producto->stock_preparado ?? 0),
                    'faltan_preparar' => (int) ($producto->stock_pendiente_preparar ?? 0),
                ];
            })->values()->all();
    }

    private function ajustesCombinacion(OrdenDetalle $detalle, int $estacionId): array
    {
        if (!$detalle->combinacion) return [];
        $base = $detalle->combinacion->opciones;
        $idsBase = $base->pluck('id')->map(fn ($id) => (int) $id);
        $actuales = $detalle->opciones->map(fn ($opcion) => $opcion->modificadorOpcion)->filter();
        $idsActuales = $actuales->pluck('id')->map(fn ($id) => (int) $id);
        $agregadas = $actuales
            ->filter(fn ($opcion) => (int) ($opcion->modificador?->estacion_id ?? 0) === $estacionId)
            ->reject(fn ($opcion) => $idsBase->contains((int) $opcion->id))->map(fn ($opcion) => [
            'nombre' => mb_strtolower(trim($opcion->modificador?->nombre ?? '')) === 'guarniciones'
                ? 'Con ' . $opcion->nombre
                : $opcion->nombre,
            'color_fondo' => $opcion->modificador?->color_fondo,
        ]);
        $quitadas = $base
            ->filter(fn ($opcion) => (int) ($opcion->modificador?->estacion_id ?? 0) === $estacionId)
            ->reject(fn ($opcion) => $idsActuales->contains((int) $opcion->id))->map(fn ($opcion) => [
            'nombre' => 'Sin ' . $opcion->nombre,
            'color_fondo' => $opcion->modificador?->color_fondo,
        ]);
        return $agregadas->concat($quitadas)->values()->all();
    }

    private function resumenCombinacion(OrdenDetalle $detalle, int $estacionId): ?string
    {
        if (!$detalle->combinacion) return null;

        $esGuarnicion = fn ($opcion) => (int) ($opcion->modificador?->estacion_id ?? 0) === $estacionId
            && in_array(mb_strtolower(trim($opcion->modificador?->nombre ?? '')), ['guarnicion', 'guarniciones'], true);
        $base = $detalle->combinacion->opciones->filter($esGuarnicion);
        $actuales = $detalle->opciones
            ->map(fn ($opcion) => $opcion->modificadorOpcion)
            ->filter()
            ->filter($esGuarnicion);
        $idsBase = $base->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
        $idsActuales = $actuales->pluck('id')->map(fn ($id) => (int) $id);

        // La combinación conserva su nombre (NORMAL/ALTERNATIVO) únicamente
        // cuando sus guarniciones no cambiaron. Ante cualquier ajuste se
        // muestra la composición final para que Cocina no tenga que calcularla.
        if ($idsBase->all() === $idsActuales->sort()->values()->all()) return null;

        $nombres = $actuales->pluck('nombre')->filter()->unique()->values();
        if ($nombres->isEmpty()) return 'Sin guarniciones';
        if ($nombres->count() === 1) return (string) $nombres->first();

        $ultima = $nombres->pop();
        return $nombres->implode(', ') . ' y ' . $ultima;
    }

    /** @param \Illuminate\Support\Collection<int, array> $ordenes */
    private function priorizarPreordenesActivadas(\Illuminate\Support\Collection $ordenes): \Illuminate\Support\Collection
    {
        $preordenes = $ordenes->filter(fn (array $orden) => ($orden['tipo_flujo'] ?? null) === 'preorden'
            && ($orden['estado_preorden'] ?? null) === 'activada')->values();
        if ($preordenes->isEmpty()) return $ordenes;

        $normales = $ordenes->reject(fn (array $orden) => ($orden['tipo_flujo'] ?? null) === 'preorden'
            && ($orden['estado_preorden'] ?? null) === 'activada')->values();
        return $preordenes->concat($normales)->values();
    }

    /** @param \Illuminate\Support\Collection<int, array> $ordenes */
    private function intercalarPasesListos(\Illuminate\Support\Collection $ordenes): \Illuminate\Support\Collection
    {
        // Un pase solo tiene prioridad mientras todavía requiere una acción de
        // Cocina. Un producto ya servido no debe seguir moviendo toda su ficha.
        $esPasePendiente = fn (array $detalle) => ($detalle['listo_para_atender'] ?? false) === true
            && ($detalle['estado_cocina'] ?? null) !== 'servido';

        $pases = $ordenes->filter(fn (array $orden) => collect($orden['detalles'])
            ->contains($esPasePendiente))
            ->values();
        $normales = $ordenes->reject(fn (array $orden) => collect($orden['detalles'])
            ->contains($esPasePendiente))
            ->values();

        if ($pases->isEmpty() || $normales->isEmpty()) return $ordenes;

        $resultado = collect();
        $indicePase = 0;
        foreach ($normales as $indice => $orden) {
            $resultado->push($orden);
            if ($indice >= 1 && $indicePase < $pases->count()) {
                $resultado->push($pases[$indicePase++]);
            }
        }

        while ($indicePase < $pases->count()) {
            $resultado->push($pases[$indicePase++]);
        }

        return $resultado->values();
    }

}
