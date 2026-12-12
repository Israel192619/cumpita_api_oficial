<?php

namespace App\Http\Controllers;

use App\Events\OrdenCocinaActualizadaEvent;
use App\Events\AtencionCocinaSolicitadaEvent;
use App\Events\ServicioSesionActualizadaEvent;
use App\Events\ServicioFichaActualizadaEvent;
use App\Models\HistorialCambioOrden;
use App\Models\Cliente;
use App\Models\Orden;
use App\Models\OrdenDetalle;
use App\Models\OrdenDetalleEstacion;
use App\Models\OrdenServicioAsignacion;
use App\Services\KdsEstacionService;
use App\Services\OrdenDestinoService;
use App\Services\ServicioAsignacionAutomaticaService;
use App\Services\ServicioColaboracionService;
use App\Services\ServicioTrabajoWebPushService;
use App\Services\PreordenActivationService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

class ServicioController extends Controller
{
    private const ESTADOS_LISTOS = ['listo_para_recoger', 'recogido', 'servido'];
    private const MAX_FICHAS_POR_MESERO = 2;

    public function index(Request $request, KdsEstacionService $kds, ?PreordenActivationService $activacionPreorden = null)
    {
        ($activacionPreorden ?? app(PreordenActivationService::class))->activarDeliveriesProximos();
        $fecha = $request->validate([
            'fecha' => ['nullable', 'date_format:Y-m-d'],
        ])['fecha'] ?? now()->toDateString();
        $usuario = $this->usuarioConAcceso();
        $esMesero = $this->esMesero($usuario);
        $modoLogros = app(\App\Services\ConfiguracionService::class)->modoLogrosHabilitado();
        if ($this->esSesionServicio()) {
            $this->asegurarMesero($usuario);
        }
        $estadoDisponibilidad = ['disponible' => true, 'ocupado_hasta' => null];
        if ($esMesero) {
            $asignacionAutomatica = app(ServicioAsignacionAutomaticaService::class);
            $this->notificarAsignaciones(
                $asignacionAutomatica->registrarYAsignar($usuario, $this->sessionIdActual($usuario))
            );
            $estadoDisponibilidad = $asignacionAutomatica->estadoDisponibilidad($usuario->id);
        }
        app(\App\Services\PreordenAsignacionService::class)->asegurarAsignacion();
        $base = Orden::with([
            'mesa:id,numero', 'cliente', 'detalles.producto:id,nombre,categoria_id,imagen', 'detalles.producto.categoria:id,nombre,parent_id', 'detalles.producto.categoria.parent:id,nombre',
            'detalles.opciones.modificadorOpcion:id,nombre,modificador_id', 'detalles.opciones.modificadorOpcion.modificador:id,nombre,color_fondo,estacion_id', 'detalles.combinacion.opciones.modificador', 'detalles.estadosEstacion', 'detalles.historialCambios.user:id,name',
            'historialCambios',
            'mesero:id,name', 'asignacionesServicio.mesero:id,name',
            'pagos:id,id_orden,monto_pagado', 'deliveryCambioPreparadoPor:id,name',
        ])->operativas()->deFechaOperativa($fecha)
            ->whereNotIn('estado', ['entregado', 'cancelado'])
            ->orderByRaw("CASE WHEN tipo_flujo = 'preorden' AND estado_preorden = 'activada' THEN 0 ELSE 1 END")
            ->orderBy('created_at');

        $ordenes = (clone $base)->get();
        $kds->sincronizar($ordenes->pluck('detalles')->flatten());
        $ordenes->load('detalles.combinacion.opciones.modificador', 'detalles.estadosEstacion.estacion:id,codigo');

        $entregadas = Orden::with([
                'mesa:id,numero', 'cliente', 'detalles.producto:id,nombre,categoria_id,imagen', 'detalles.producto.categoria:id,nombre,parent_id', 'detalles.producto.categoria.parent:id,nombre',
                'detalles.opciones.modificadorOpcion:id,nombre,modificador_id', 'detalles.opciones.modificadorOpcion.modificador:id,nombre,color_fondo,estacion_id', 'detalles.combinacion.opciones.modificador', 'detalles.estadosEstacion.estacion:id,codigo', 'detalles.historialCambios.user:id,name',
                'historialCambios',
                'mesero:id,name', 'asignacionesServicio.mesero:id,name',
                'pagos:id,id_orden,monto_pagado', 'deliveryCambioPreparadoPor:id,name',
            ])->operativas()->deFechaOperativa($fecha)
                ->where('estado', 'entregado')
                ->latest('entregada_en')->get();

        $consultaPreordenes = Orden::with([
            'mesero:id,name',
            'mesa:id,numero', 'cliente', 'detalles.producto:id,nombre,categoria_id,imagen', 'detalles.producto.categoria:id,nombre,parent_id', 'detalles.producto.categoria.parent:id,nombre',
            'detalles.opciones.modificadorOpcion:id,nombre,modificador_id', 'detalles.opciones.modificadorOpcion.modificador:id,nombre,color_fondo,estacion_id',
        ])->where('tipo_flujo', 'preorden')->where('estado_preorden', 'programada')->where('estado', '!=', 'cancelado')
            ->where(fn ($query) => $query->whereNull('estado_solicitud')->orWhere('estado_solicitud', 'aceptada'))
            ;
        $preordenes = (clone $consultaPreordenes)->whereDate('fecha_programada', now()->toDateString())->orderBy('fecha_programada')->get();
        $misPreordenes = $esMesero ? (clone $consultaPreordenes)->where('mesero_id', $usuario->id)->whereDate('fecha_programada', now()->toDateString())->orderBy('fecha_programada')->get() : collect();

        foreach ($ordenes->concat($entregadas) as $orden) {
            app(\App\Services\ServicioAyudasService::class)->recuperarAnteriores($orden);
        }

        $fichasOrdenesActivas = $ordenes->flatMap(fn ($orden) => $this->fichasDeOrden($orden));
        $fichasActivas = $fichasOrdenesActivas->where('estado', '!=', 'entregado')->values();
        $fichasEntregadas = $entregadas->flatMap(fn ($orden) => $this->fichasDeOrden($orden))
            ->concat($fichasOrdenesActivas->where('estado', 'entregado'))->values();

        return response()->json([
            'cola_estaciones' => app(\App\Services\ServicioColaEstacionesService::class)->construir($ordenes, $fichasActivas),
            'tablero_delivery_habilitado' => $esMesero && (bool) $usuario->asignacion_delivery_automatica,
            'disponibles' => $fichasActivas->whereNull('mesero_id')->values(),
            'mis_fichas' => $esMesero
                ? $fichasActivas->where('mesero_id', $usuario->id)->values()
                : [],
            'todas_fichas' => $fichasActivas->concat($fichasEntregadas)->values(),
            'mis_entregadas' => $fichasEntregadas->filter(function ($ficha) use ($usuario) {
                if ($ficha['cierre_entrega_id'] && in_array((int) $usuario->id,
                    [(int) $ficha['cerrada_por_id'], (int) $ficha['mesero_id']], true)) return true;
                $entregadores = collect($ficha['entregado_por_ids'] ?? []);
                return $entregadores->isNotEmpty()
                    ? $entregadores->contains($usuario->id)
                    : (int) ($ficha['mesero_id'] ?? 0) === (int) $usuario->id;
            })->values(),
            'preordenes_programadas' => $preordenes->map(fn ($orden) => $this->fichaPreorden($orden))->values(),
            'mis_preordenes_programadas' => $misPreordenes->map(fn ($orden) => $this->fichaPreorden($orden))->values(),
            'disponibilidad' => $estadoDisponibilidad,
            'ayudas_pendientes' => $esMesero ? app(\App\Services\ServicioAyudasService::class)->notificaciones($usuario->id) : [],
            'modo_logros_habilitado' => $modoLogros,
            'logros' => $esMesero && $modoLogros ? app(\App\Services\ServicioLogrosService::class)->resumen($usuario->id, $fecha) : null,
        ]);
    }

    public function tomar(Orden $orden, ?Request $request = null)
    {
        $mesero = $this->meseroServicio();
        $destinoSolicitado = $request?->validate([
            'destino_entrega' => ['nullable', 'in:mesa,llevar,delivery'],
        ])['destino_entrega'] ?? null;
        [$orden, $recomendacion, $destino] = DB::transaction(function () use ($orden, $mesero, $destinoSolicitado) {
            // Bloquear al usuario primero serializa dos tomas simultáneas de fichas distintas.
            DB::table('users')->where('id', $mesero->id)->lockForUpdate()->first();
            $orden = Orden::with(['detalles', 'asignacionesServicio'])->lockForUpdate()->findOrFail($orden->id);
            $this->asegurarOrdenOperativa($orden);
            abort_if(in_array($orden->estado, ['entregado', 'cancelado'], true), 422, 'La ficha ya no está disponible.');
            $destinosOrden = app(OrdenDestinoService::class);
            $destinos = $destinosOrden->normalizarDestinos($orden, $orden->detalles->pluck('destino_entrega'));
            $esMixta = $destinos->count() > 1;
            if (($esMixta && $orden->mesero_id) || (!$esMixta && $orden->asignacionesServicio->isNotEmpty())) {
                $destinosOrden->conservarAsignaciones($orden, $destinos);
            }
            $destino = $this->destinoFichaParaTomar($orden, $destinoSolicitado);
            if ($esMixta) {
                $asignacion = OrdenServicioAsignacion::where('orden_id', $orden->id)
                    ->where('destino_entrega', $destino)->lockForUpdate()->first();
                abort_if($asignacion && $asignacion->mesero_id !== $mesero->id, 409, 'Otro mesero ya tomó esta ficha.');
                if ($asignacion?->mesero_id === $mesero->id) return [$orden, null, $destino];

                $detallesGrupo = $orden->detalles->where('destino_entrega', $destino);
                abort_if($detallesGrupo->isEmpty(), 422, 'Esta parte del pedido ya no tiene productos.');
                $detalleEnCamino = OrdenDetalle::with('historialCambios.user')
                    ->whereIn('id', $detallesGrupo->pluck('id'))->get()
                    ->first(fn ($detalle) => app(ServicioColaboracionService::class)->estado($detalle)['es_apoyo']);
                if ($detalleEnCamino) {
                    $estadoApoyo = app(ServicioColaboracionService::class)->estado($detalleEnCamino);
                    abort(409, ($estadoApoyo['llevando_por'] ?? 'Otro mesero').' ya está llevando esta ficha como apoyo.');
                }
                OrdenServicioAsignacion::create([
                    'orden_id' => $orden->id,
                    'destino_entrega' => $destino,
                    'mesero_id' => $mesero->id,
                    'tomada_en' => now(),
                ]);
                $activas = OrdenServicioAsignacion::where('mesero_id', $mesero->id)->count();
                $recomendacion = $activas > self::MAX_FICHAS_POR_MESERO
                    ? 'Recomendación: atiende solo 2 fichas a la vez para trabajar con mayor rapidez.'
                    : null;
                return [$orden, $recomendacion, $destino];
            }
            abort_if($orden->mesero_id && $orden->mesero_id !== $mesero->id, 409, 'Otro mesero ya tomó esta ficha.');
            if ($orden->mesero_id === $mesero->id) return [$orden, null, $destino];
            $detalleEnCamino = OrdenDetalle::with('historialCambios.user')->where('orden_id', $orden->id)->get()
                ->first(fn ($detalle) => app(ServicioColaboracionService::class)->estado($detalle)['es_apoyo']);
            if ($detalleEnCamino) {
                $estadoApoyo = app(ServicioColaboracionService::class)->estado($detalleEnCamino);
                abort(409, ($estadoApoyo['llevando_por'] ?? 'Otro mesero').' ya está llevando esta ficha como apoyo.');
            }

            $activas = Orden::operativas()->where('mesero_id', $mesero->id)
                ->whereNotIn('estado', ['entregado', 'cancelado'])
                ->lockForUpdate()->get(['id'])->count();
            $orden->update(['mesero_id' => $mesero->id, 'tomada_en' => now()]);
            $recomendacion = $activas >= self::MAX_FICHAS_POR_MESERO
                ? 'Recomendación: atiende solo 2 fichas a la vez para trabajar con mayor rapidez.'
                : null;
            return [$orden, $recomendacion, $destino];
        });
        $this->notificar($orden, 'tomada', null, null, $destino);
        return response()->json(['message' => 'Ficha tomada.', 'orden_id' => $orden->id, 'recomendacion' => $recomendacion]);
    }

    public function solicitarAtencionCocina(Request $request, Orden $orden)
    {
        $mesero = $this->meseroServicio();
        $destino = $request->validate([
            'destino_entrega' => ['required', 'in:mesa,llevar,delivery'],
        ])['destino_entrega'];
        $this->asegurarOrdenOperativa($orden);
        abort_if(in_array($orden->estado, ['entregado', 'cancelado'], true), 422, 'La ficha ya está cerrada.');
        abort_unless($orden->detalles()->where('destino_entrega', $destino)->exists(), 422, 'Esta parte del pedido ya no tiene productos.');

        $clave = "servicio:toque-cocina:{$mesero->id}:{$orden->id}:{$destino}";
        abort_unless(Cache::add($clave, true, now()->addSeconds(5)), 429, 'Espera unos segundos antes de volver a dar el toque.');

        event(new AtencionCocinaSolicitadaEvent(
            (int) $orden->id,
            $destino,
            (int) $mesero->id,
            (string) $mesero->name,
        ));

        return response()->json(['message' => 'Toque enviado a Cocina y Parrilla.']);
    }

    public function apoyar(Request $request, Orden $orden, KdsEstacionService $kds)
    {
        $mesero = $this->meseroServicio();
        $datos = $request->validate([
            'accion' => ['required', 'in:llevar,cancelar,entregar'],
            'destino_entrega' => ['nullable', 'in:mesa,llevar,delivery'],
        ]);
        $accion = $datos['accion'];
        $destino = $datos['destino_entrega'] ?? $this->destinoPredeterminado($orden);
        $orden = DB::transaction(function () use ($orden, $mesero, $accion, $kds, $destino) {
            $orden = Orden::lockForUpdate()->findOrFail($orden->id);
            $this->asegurarOrdenOperativa($orden);
            abort_if(in_array($orden->estado, ['entregado', 'cancelado'], true), 422, 'La ficha ya está cerrada.');
            $orden->loadMissing(['detalles', 'asignacionesServicio']);
            $responsableId = $this->responsableFichaId($orden, $destino);
            abort_if($accion === 'llevar' && $responsableId, 409, 'La ficha ya tiene un mesero responsable.');

            $cargar = fn () => OrdenDetalle::with(['estadosEstacion', 'historialCambios.user'])
                ->where('orden_id', $orden->id)
                ->where('destino_entrega', $destino)
                ->orderBy('id')->lockForUpdate()->get();
            $detalles = $cargar();
            abort_if($detalles->isEmpty(), 422, 'La ficha no tiene productos para entregar.');
            $kds->sincronizar($detalles);
            $detalles = $cargar();
            $colaboracion = app(ServicioColaboracionService::class);
            $pendientes = $detalles->filter(fn ($detalle) => !$colaboracion->estado($detalle)['entregado_por_id']);
            abort_if($pendientes->isEmpty(), 409, 'Esta ficha ya fue entregada.');

            if ($accion === 'llevar') {
                foreach ($pendientes as $detalle) {
                    $estado = $colaboracion->estado($detalle);
                    abort_if($estado['llevando_por_id'] && $estado['llevando_por_id'] !== $mesero->id, 409, ($estado['llevando_por'] ?? 'Otro mesero').' ya está llevando esta ficha.');
                    $listo = $detalle->estadosEstacion->isNotEmpty()
                        && $detalle->estadosEstacion->every(fn ($item) => in_array($item->estado, self::ESTADOS_LISTOS, true));
                    abort_unless($listo, 422, 'El pedido todavía no está completamente listo.');
                }
                foreach ($pendientes as $detalle) {
                    if (!$colaboracion->estado($detalle)['llevando_por_id']) {
                        $colaboracion->registrar($detalle, $mesero->id, 'llevar_apoyo');
                    }
                }
            } elseif ($accion === 'cancelar') {
                $propios = $pendientes->filter(fn ($detalle) => $colaboracion->estado($detalle)['llevando_por_id'] === $mesero->id);
                abort_if($propios->isEmpty(), 409, 'Esta ficha ya no está reservada por ti.');
                foreach ($propios as $detalle) $colaboracion->registrar($detalle, $mesero->id, 'cancelar');
            } else {
                foreach ($pendientes as $detalle) {
                    abort_unless($colaboracion->estado($detalle)['llevando_por_id'] === $mesero->id, 409, 'Otro mesero tomó esta ficha o la reserva venció.');
                }
                foreach ($pendientes as $detalle) {
                    $estadoAnterior = $this->estadoAnteriorEntrega($detalle);
                    $detalle->estadosEstacion()->update(['estado' => 'servido', 'fecha_servido' => now()]);
                    $detalle->update(['estado_cocina' => 'servido', 'fecha_servido' => now()]);
                    $colaboracion->registrar($detalle, $mesero->id, 'entregar', $estadoAnterior);
                }
                $this->registrarEntregaFicha($orden, $mesero->id, $destino, $detalles->pluck('id'), $pendientes->pluck('id')->all());
                $todosEntregados = $this->todasLasFichasEntregadas($orden);
                $orden->update([
                    'estado' => $todosEntregados ? 'entregado' : $orden->estado,
                    'entregada_en' => $todosEntregados ? now() : null,
                    'cubiertos_entregados' => $destino === 'mesa' ? true : $orden->cubiertos_entregados,
                ]);
            }
            return $orden;
        });

        $this->notificarTrasRespuesta($orden, $accion === 'entregar' ? 'entregada' : 'apoyo', $destino);
        return response()->json([
            'message' => $accion === 'llevar' ? 'Ficha reservada para apoyo.' : ($accion === 'cancelar' ? 'Apoyo liberado.' : 'Pedido entregado.'),
            'orden_id' => $orden->id,
            'destino_entrega' => $destino,
            'accion' => $accion,
        ]);
    }

    public function confirmarDetalle(OrdenDetalle $detalle, KdsEstacionService $kds, ?Request $request = null)
    {
        $mesero = $this->meseroServicio();
        $comoAyuda = ($request ?? request())->boolean('como_ayuda');
        $orden = DB::transaction(function () use ($detalle, $mesero, $kds, $comoAyuda) {
            $ordenBloqueada = Orden::lockForUpdate()->findOrFail($detalle->orden_id);
            $detalle = OrdenDetalle::with('orden')->lockForUpdate()->findOrFail($detalle->id);
            $this->asegurarOrdenOperativa($detalle->orden);
            $colaboracion = app(ServicioColaboracionService::class);
            $estado = $colaboracion->estado($detalle);
            if ($estado['entregado_por_id'] && $detalle->historialCambios->sortByDesc('id')->first(fn ($cambio) =>
                ($cambio->datos_nuevo['origen'] ?? null) === 'colaboracion_servicio'
            )?->user_id === $mesero->id) return $detalle->orden;
            abort_if($estado['entregado_por_id'], 409, 'Este producto ya fue entregado.');
            abort_if($estado['llevando_por_id'] && $estado['llevando_por_id'] !== $mesero->id, 409, 'Otro mesero está llevando este producto.');
            abort_if(in_array($ordenBloqueada->estado, ['entregado', 'cancelado'], true), 422, 'La ficha ya está cerrada.');
            if ($comoAyuda) {
                $ordenBloqueada->loadMissing(['detalles', 'asignacionesServicio']);
                $destino = $detalle->destino_entrega ?? $this->destinoPredeterminado($ordenBloqueada);
                $responsable = $this->responsableFichaId($ordenBloqueada, $destino);
                abort_unless($responsable && $responsable !== (int) $mesero->id, 409, 'La asignación de esta ficha cambió. Actualiza Ayudar.');
            }
            $kds->sincronizarDetalle($detalle);
            // Confirmar una entrega física desde Ayudar sincroniza estaciones igual que Mis fichas.
            $estadoAnterior = $this->estadoAnteriorEntrega($detalle);
            $detalle->estadosEstacion()->update(['estado' => 'servido', 'fecha_servido' => now()]);
            $detalle->update(['estado_cocina' => 'servido', 'fecha_servido' => now()]);
            $colaboracion->registrar($detalle, $mesero->id, 'entregar', $estadoAnterior);
            return $detalle->orden;
        });
        $this->notificarTrasRespuesta($orden, 'colaboracion');
        return response()->json(['message' => 'Producto confirmado.', 'detalle_id' => $detalle->id]);
    }

    public function entregarCategoria(Request $request, Orden $orden, KdsEstacionService $kds)
    {
        $mesero = $this->meseroServicio();
        $data = $request->validate([
            'destino_entrega' => ['required', 'in:mesa,llevar,delivery'],
            'categoria_id' => ['required', 'integer', 'min:1'],
            'version' => ['required', 'integer', 'min:0'],
            'detalle_ids' => ['required', 'array', 'min:2'],
            'detalle_ids.*' => ['required', 'integer', 'distinct', 'min:1'],
        ]);

        $cambios = DB::transaction(function () use ($orden, $data, $mesero, $kds) {
            $actual = Orden::lockForUpdate()->findOrFail($orden->id);
            $this->asegurarOrdenOperativa($actual);
            abort_if(in_array($actual->estado, ['entregado', 'cancelado'], true), 409, 'La ficha ya está cerrada.');
            $destino = $data['destino_entrega'];
            abort_unless($this->responsableFichaId($actual, $destino) === (int) $mesero->id, 403, 'Esta ficha no está asignada a tu sesión.');
            abort_unless((int) $actual->version === (int) $data['version'], 409, 'La ficha cambió. Revisa los productos e inténtalo de nuevo.');

            $defecto = $this->destinoPredeterminado($actual);
            $colaboracion = app(ServicioColaboracionService::class);
            $detalles = $actual->detalles()->whereHas('producto', fn ($producto) => $producto->where('categoria_id', $data['categoria_id']))
                ->where(fn ($query) => $query->where('destino_entrega', $destino)
                    ->when($destino === $defecto, fn ($query) => $query->orWhereNull('destino_entrega')))
                ->with(['estadosEstacion', 'historialCambios.user'])->orderBy('id')->lockForUpdate()->get();
            $estados = $detalles->mapWithKeys(fn ($detalle) => [$detalle->id => $colaboracion->estado($detalle)]);
            $pendientes = $detalles->reject(fn ($detalle) => $estados[$detalle->id]['servido'])->values();
            $ids = collect($data['detalle_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all();
            abort_unless($pendientes->modelKeys() === $ids, 409, 'Los productos de esta categoría cambiaron. Revisa la ficha.');

            foreach ($pendientes as $detalle) {
                $llevando = $estados[$detalle->id]['llevando_por_id'];
                abort_if($llevando && (int) $llevando !== (int) $mesero->id, 409, 'Otro mesero está llevando un producto de esta categoría.');
            }

            $kds->sincronizar($pendientes);
            $pendientes->load('estadosEstacion');
            $anteriores = $pendientes->mapWithKeys(fn ($detalle) => [
                $detalle->id => $this->estadoAnteriorEntrega($detalle, $detalle->estadosEstacion),
            ]);

            $servido = ['estado_cocina' => 'servido', 'fecha_servido' => now()];
            OrdenDetalle::whereIn('id', $ids)->update($servido);
            OrdenDetalleEstacion::whereIn('orden_detalle_id', $ids)->update(['estado' => 'servido', 'fecha_servido' => $servido['fecha_servido']]);
            foreach ($pendientes as $detalle) {
                $colaboracion->registrar($detalle, (int) $mesero->id, 'entregar', $anteriores[$detalle->id]);
            }

            return array_map(fn ($id) => ['id' => $id, 'listo' => true, 'servido' => true], $ids);
        });

        try {
            event(new OrdenCocinaActualizadaEvent($orden, [], 'servicio_categoria', $cambios));
        } catch (\Throwable $e) {
            Log::warning('No se pudo notificar la entrega por categoría.', ['orden_id' => $orden->id, 'error' => $e->getMessage()]);
        }

        return response()->json(['detalle_ids' => array_column($cambios, 'id')]);
    }

    public function desconfirmarDetalle(OrdenDetalle $detalle, KdsEstacionService $kds)
    {
        $mesero = $this->meseroServicio();
        [$orden, $listo, $preparacion] = DB::transaction(function () use ($detalle, $mesero, $kds) {
            $orden = Orden::lockForUpdate()->findOrFail($detalle->orden_id);
            $this->asegurarOrdenOperativa($orden);
            abort_if(in_array($orden->estado, ['entregado', 'cancelado'], true), 422, 'La ficha ya está cerrada.');
            $detalle = OrdenDetalle::with(['historialCambios.user', 'estadosEstacion'])->lockForUpdate()->findOrFail($detalle->id);
            $colaboracion = app(ServicioColaboracionService::class);
            abort_unless($colaboracion->estado($detalle)['entregado_por_id'], 409, 'Este producto ya está pendiente.');

            $this->restaurarDetalleEntregado($detalle, $mesero->id, $kds);
            $detalle->load('estadosEstacion.estacion:id,codigo');
            $listo = $detalle->estadosEstacion->isNotEmpty()
                && $detalle->estadosEstacion->every(fn ($estado) => in_array($estado->estado, self::ESTADOS_LISTOS, true));
            if ($orden->estado === 'listo' && !$listo) {
                $orden->update(['estado' => 'preparando']);
            }
            return [$orden, $listo, $kds->preparacionServicio($detalle)];
        });

        $this->notificarTrasRespuesta($orden, 'colaboracion');
        return response()->json([
            'message' => 'Producto devuelto a su estado anterior.',
            'detalle_id' => $detalle->id,
            'listo' => $listo,
            'servido' => false,
            'preparacion' => $preparacion,
        ]);
    }

    public function resolverAyuda(Request $request, Orden $orden)
    {
        $mesero = $this->meseroServicio();
        $data = $request->validate([
            'destino_entrega' => ['required', 'in:mesa,llevar,delivery'],
            'ayudante_id' => ['required', 'integer', 'min:1'],
            'confirmada' => ['required', 'boolean'],
        ]);
        $data['confirmada'] = $request->boolean('confirmada');
        DB::transaction(function () use ($orden, $mesero, $data) {
            $orden = Orden::lockForUpdate()->findOrFail($orden->id);
            abort_if((int) $data['ayudante_id'] === (int) $mesero->id, 422, 'No puedes revisar una ayuda propia.');
            $ayuda = HistorialCambioOrden::where('orden_id', $orden->id)
                ->where('user_id', $data['ayudante_id'])
                ->where('datos_nuevo->origen', 'servicio_ayuda_automatica')
                ->where('datos_nuevo->destino_entrega', $data['destino_entrega'])->first();
            $resuelta = HistorialCambioOrden::where('orden_id', $orden->id)
                ->where('datos_nuevo->origen', 'servicio_ayuda')
                ->where('datos_nuevo->destino_entrega', $data['destino_entrega'])
                ->where('datos_nuevo->ayudante_id', (int) $data['ayudante_id'])->first();
            $responsableId = $ayuda?->datos_nuevo['responsable_id'] ?? $resuelta?->user_id;
            abort_unless((int) $responsableId === (int) $mesero->id, 403, 'Solo el responsable de esta ayuda puede revisarla.');
            if ($resuelta) {
                abort_unless(($resuelta->datos_nuevo['accion'] === 'confirmar') === $data['confirmada'], 409, 'Esta ayuda ya fue revisada. Actualiza las notificaciones.');
                return;
            }
            abort_unless($ayuda && app(\App\Services\ServicioAyudasService::class)->creditos()->where('h.id', $ayuda->id)->exists(), 422, 'Esta ayuda ya no está pendiente de revisión.');
            HistorialCambioOrden::create([
                'orden_id' => $orden->id, 'user_id' => $mesero->id, 'tipo_cambio' => 'estado_cambiado',
                'datos_nuevo' => [
                    'origen' => 'servicio_ayuda', 'accion' => $data['confirmada'] ? 'confirmar' : 'rechazar',
                    'destino_entrega' => $data['destino_entrega'], 'ayudante_id' => (int) $data['ayudante_id'],
                ],
            ]);
            $fecha = $ayuda->created_at->toDateString();
            DB::afterCommit(fn () => app(\App\Services\ServicioLogrosService::class)->invalidar((int) $data['ayudante_id'], $fecha));
        });
        $this->notificar($orden, 'colaboracion');
        return response()->json(['message' => $data['confirmada'] ? 'Notificación revisada.' : 'Ayuda rechazada. Se retiraron 0,5 puntos.']);
    }

    public function colaborar(Request $request, OrdenDetalle $detalle, KdsEstacionService $kds)
    {
        $mesero = $this->meseroServicio();
        $accion = $request->validate(['accion' => ['required', 'in:llevar,cancelar,entregar']])['accion'];
        $orden = DB::transaction(function () use ($detalle, $mesero, $accion, $kds) {
            // El mismo bloqueo de ficha serializa colaboraciones, adicionales y cierre.
            $orden = Orden::lockForUpdate()->findOrFail($detalle->orden_id);
            $this->asegurarOrdenOperativa($orden);
            abort_if(in_array($orden->estado, ['entregado', 'cancelado'], true), 422, 'La ficha ya está cerrada.');
            $detalle = OrdenDetalle::with(['producto.categoria.parent', 'historialCambios.user'])
                ->lockForUpdate()->findOrFail($detalle->id);
            $colaboracion = app(ServicioColaboracionService::class);
            $estado = $colaboracion->estado($detalle);
            $transportista = $estado['llevando_por_id'];
            abort_if($estado['entregado_por_id'], 409, 'Este producto ya fue entregado.');
            if ($accion === 'llevar') {
                abort_if($transportista !== null, 409, 'Este producto ya está en camino con otro mesero.');
                $kds->sincronizarDetalle($detalle);
                $estados = $detalle->estadosEstacion()->get();
                $listo = $estados->isNotEmpty()
                    && $estados->every(fn ($item) => in_array($item->estado, self::ESTADOS_LISTOS, true));
                abort_unless($listo || $this->esSalidaInmediata($detalle, $orden), 422, 'El producto todavía no está listo para llevar.');
            } else {
                abort_unless($transportista !== null, 409, 'Primero indica que llevarás el producto.');
                if ($transportista !== $mesero->id) {
                    abort_unless($accion === 'cancelar', 403, 'Solo quien lleva el producto puede confirmar su entrega.');
                    $orden->loadMissing(['detalles', 'asignacionesServicio']);
                    $destino = $detalle->destino_entrega ?? $this->destinoPredeterminado($orden);
                    abort_unless($this->responsableFichaId($orden, $destino) === (int) $mesero->id, 403,
                        'Solo quien lleva el producto o el mesero responsable de esta ficha puede cancelar el traslado.');
                }
            }
            if ($accion === 'entregar') {
                $estadoAnterior = $this->estadoAnteriorEntrega($detalle);
                $detalle->estadosEstacion()->update(['estado' => 'servido', 'fecha_servido' => now()]);
                $detalle->update(['estado_cocina' => 'servido', 'fecha_servido' => now()]);
            }
            $colaboracion->registrar($detalle, $mesero->id, $accion, $estadoAnterior ?? null);
            return $orden;
        });
        $this->notificar($orden, 'colaboracion');
        return response()->json(['message' => 'Colaboración registrada.', 'orden_id' => $orden->id]);
    }

    private function esSalidaInmediata(OrdenDetalle $detalle, Orden $orden): bool
    {
        if ($orden->tipo_orden !== 'dine-in') return false;
        $producto = $detalle->producto;
        $texto = collect([
            $producto?->categoria?->parent?->nombre,
            $producto?->categoria?->nombre,
            $producto?->nombre,
        ])->filter()->implode(' ');
        $normalizado = mb_strtolower(Str::ascii($texto));

        return preg_match('/\b(agua|aguas|bebida|bebidas|cerveza|cervezas|coctel|cocteles|gaseosa|gaseosas|jugo|jugos|refresco|refrescos|sopa|sopas|vino|vinos)\b/u', $normalizado) === 1;
    }

    public function liberar(Orden $orden, ?Request $request = null)
    {
        $mesero = $this->meseroServicio();
        $destinoSolicitado = $request?->validate([
            'destino_entrega' => ['nullable', 'in:mesa,llevar,delivery'],
        ])['destino_entrega'] ?? null;
        [$orden, $destino] = DB::transaction(function () use ($orden, $mesero, $destinoSolicitado) {
            $orden = Orden::with(['detalles.historialCambios.user', 'asignacionesServicio'])->lockForUpdate()->findOrFail($orden->id);
            $this->asegurarOrdenOperativa($orden);
            abort_if(in_array($orden->estado, ['entregado', 'cancelado'], true), 422, 'La ficha ya no puede liberarse.');
            $destino = $this->destinoFichaParaLiberar($orden, $destinoSolicitado, (int) $mesero->id);
            if ($this->esPedidoMixto($orden)) {
                $asignacion = OrdenServicioAsignacion::where('orden_id', $orden->id)
                    ->where('destino_entrega', $destino)->lockForUpdate()->first();
                abort_unless($asignacion?->mesero_id === $mesero->id, 403, 'Esta ficha no está asignada al usuario.');
                $asignacion->delete();
                return [$orden, $destino];
            }
            abort_unless($orden->mesero_id === $mesero->id, 403, 'Esta ficha no está asignada al usuario.');
            $this->registrarLiberacion($orden, $mesero->id, 'liberacion_manual');
            $orden->update(['mesero_id' => null, 'tomada_en' => null]);
            return [$orden, $destino];
        });
        $asignacion = app(ServicioAsignacionAutomaticaService::class);
        $asignacion->pausarMesero($mesero->id);
        $this->notificar($orden, 'liberada', null, null, $destino);
        app()->terminating(fn () => app(ServicioTrabajoWebPushService::class)->syncForUser((int) $mesero->id));
        $this->notificarAsignaciones($asignacion->reasignarDisponibles());
        return response()->json(['message' => 'Ficha liberada.', 'orden_id' => $orden->id]);
    }

    public function actividad()
    {
        $mesero = $this->meseroServicio();
        $asignadas = app(ServicioAsignacionAutomaticaService::class)
            ->registrarYAsignar($mesero, $this->sessionIdActual($mesero));
        app(\App\Services\PreordenAsignacionService::class)->asegurarAsignacion();
        $this->notificarAsignaciones($asignadas);

        return response()->json([
            'active' => true,
            'asignadas' => $asignadas->pluck('id')->values(),
            ...app(ServicioAsignacionAutomaticaService::class)->estadoDisponibilidad($mesero->id),
        ]);
    }

    public function actualizarDisponibilidad(Request $request)
    {
        $mesero = $this->meseroServicio();
        $disponible = $request->validate([
            'disponible' => ['required', 'boolean'],
        ])['disponible'];
        $resultado = app(ServicioAsignacionAutomaticaService::class)->establecerDisponibilidad(
            $mesero,
            $this->sessionIdActual($mesero),
            (bool) $disponible,
        );
        $this->notificarAsignaciones($resultado['asignadas']);

        return response()->json([
            'disponible' => $resultado['disponible'],
            'ocupado_hasta' => $resultado['ocupado_hasta'],
            'asignadas' => $resultado['asignadas']->pluck('id')->values(),
        ]);
    }

    public function cerrarSesion(Request $request)
    {
        $mesero = $this->meseroServicio();
        $payload = JWTAuth::getPayload();
        $ordenes = Orden::where(fn ($q) => $q->where(fn ($operativas) => $operativas->operativas())
            ->orWhere(fn ($pre) => $pre->where('tipo_flujo', 'preorden')->where('estado_preorden', 'programada')->whereDate('fecha_programada', '>=', now()->toDateString())))
            ->where('mesero_id', $mesero->id)
            ->whereNotIn('estado', ['entregado', 'cancelado'])->get();
        $asignacionesMixtas = OrdenServicioAsignacion::where('mesero_id', $mesero->id)
            ->whereHas('orden', fn ($query) => $query->operativas()->whereNotIn('estado', ['entregado', 'cancelado']))
            ->get();
        $cantidadFichas = $ordenes->count() + $asignacionesMixtas->count();

        if ($cantidadFichas > 0 && !$request->boolean('liberar_fichas')) {
            return response()->json([
                'message' => 'Debes confirmar la liberación de tus fichas antes de cerrar la sesión.',
                'requiere_confirmacion' => true,
                'fichas_asignadas' => $cantidadFichas,
            ], 409);
        }

        // Evita recibir otra asignación entre la liberación y el cierre de presencia.
        app(ServicioAsignacionAutomaticaService::class)->pausarMesero($mesero->id);
        if ($cantidadFichas > 0) {
            $ordenes = DB::transaction(function () use ($mesero) {
                $bloqueadas = Orden::where(fn ($q) => $q->where(fn ($operativas) => $operativas->operativas())
                    ->orWhere(fn ($pre) => $pre->where('tipo_flujo', 'preorden')->where('estado_preorden', 'programada')->whereDate('fecha_programada', '>=', now()->toDateString())))
                    ->where('mesero_id', $mesero->id)
                    ->whereNotIn('estado', ['entregado', 'cancelado'])->lockForUpdate()->get();
                foreach ($bloqueadas as $orden) {
                    $this->registrarLiberacion($orden, $mesero->id, 'cierre_sesion');
                    $orden->update(['mesero_id' => null, 'tomada_en' => null]);
                }
                $asignaciones = OrdenServicioAsignacion::where('mesero_id', $mesero->id)
                    ->whereHas('orden', fn ($query) => $query->operativas()->whereNotIn('estado', ['entregado', 'cancelado']))
                    ->lockForUpdate()->get();
                $ordenesMixtas = Orden::whereIn('id', $asignaciones->pluck('orden_id'))->get();
                OrdenServicioAsignacion::whereIn('id', $asignaciones->pluck('id'))->delete();
                return $bloqueadas->concat($ordenesMixtas)->unique('id')->values();
            });
        }

        $sessionId = (string) ($payload->get('session_id') ?: 'principal-'.$mesero->id);
        $asignacion = app(ServicioAsignacionAutomaticaService::class);
        $asignacion->desactivarSesion($sessionId);
        // Una sesión creada por PIN tiene su propio JWT y debe invalidarse.
        // El JWT principal del celular identifica al usuario en todo el sistema:
        // cerrar Servicio no debe cerrar esa autenticación general.
        if ($this->esSesionServicio()) {
            JWTAuth::invalidate(JWTAuth::getToken());
        }
        try {
            event(new ServicioSesionActualizadaEvent('sesion_cerrada', $mesero->id, $sessionId));
        } catch (\Throwable $e) {
            Log::warning('No se pudo notificar el cierre de Servicio.', ['user_id' => $mesero->id, 'error' => $e->getMessage()]);
        }
        foreach ($ordenes as $orden) {
            $this->notificar($orden, 'liberada');
            if ($orden->tipo_flujo === 'preorden' && $orden->estado_preorden === 'programada') {
                try { event(new \App\Events\PreordenActualizadaEvent($orden, 'preorden_liberada')); }
                catch (\Throwable $e) { Log::warning('Preorden liberada sin aviso.', ['orden_id' => $orden->id]); }
            }
        }
        app(\App\Services\PreordenAsignacionService::class)->asegurarAsignacion();
        app()->terminating(fn () => app(ServicioTrabajoWebPushService::class)->syncForUser((int) $mesero->id));
        $this->notificarAsignaciones($asignacion->reasignarDisponibles());

        return response()->json(['message' => 'Sesión cerrada y fichas liberadas.']);
    }

    public function entregar(Orden $orden, Request $request)
    {
        $destino = $request->validate(['destino_entrega' => ['nullable', 'in:mesa,llevar,delivery']])['destino_entrega'] ?? null;
        return $this->completarEntrega($orden, false, $destino);
    }

    public function entregarCompleta(Orden $orden, Request $request)
    {
        $destino = $request->validate(['destino_entrega' => ['nullable', 'in:mesa,llevar,delivery']])['destino_entrega'] ?? null;
        return $this->completarEntrega($orden, true, $destino);
    }

    public function deshacerEntrega(Orden $orden, Request $request, KdsEstacionService $kds)
    {
        $mesero = $this->meseroServicio();
        $datos = $request->validate([
            'destino_entrega' => ['required', 'in:mesa,llevar,delivery'],
            'cierre_entrega_id' => ['required', 'integer', 'min:1'],
        ]);
        $destino = $datos['destino_entrega'];
        $orden = DB::transaction(function () use ($orden, $mesero, $datos, $destino, $kds) {
            $orden = Orden::with(['historialCambios', 'asignacionesServicio'])->lockForUpdate()->findOrFail($orden->id);
            $this->asegurarOrdenOperativa($orden);
            abort_if($orden->estado === 'cancelado', 422, 'La ficha está cancelada.');
            $orden->setRelation('detalles', $orden->detalles()->with('historialCambios')->orderBy('id')->lockForUpdate()->get());
            $detalles = $orden->detalles->filter(fn ($detalle) => ($detalle->destino_entrega
                ?? $this->destinoPredeterminado($orden)) === $destino);
            $cierre = $this->cierreVigente($orden, $destino, $detalles->pluck('id'));
            abort_unless($detalles->isNotEmpty() && $cierre && $cierre->id === (int) $datos['cierre_entrega_id'],
                409, 'La entrega cambió. Actualiza Servicio antes de volver a intentar.');
            abort_unless((int) $cierre->user_id === (int) $mesero->id
                || $this->responsableFichaId($orden, $destino) === (int) $mesero->id,
                403, 'Solo el mesero responsable o quien cerró la ficha puede deshacer la entrega.');

            $colaboracion = app(ServicioColaboracionService::class);
            abort_unless($detalles->every(fn ($detalle) => $colaboracion->estado($detalle)['entregado_por_id']),
                409, 'La ficha ya tiene productos pendientes. Actualiza Servicio.');
            $idsMarcados = $cierre->datos_nuevo['detalle_ids_confirmados'] ?? $detalles->pluck('id')->all();
            $reabiertos = $detalles->whereIn('id', $idsMarcados);
            foreach ($reabiertos as $detalle) {
                $this->restaurarDetalleEntregado($detalle, $mesero->id, $kds);
            }

            HistorialCambioOrden::create([
                'orden_id' => $orden->id,
                'user_id' => $mesero->id,
                'tipo_cambio' => 'estado_cambiado',
                'datos_nuevo' => [
                    'origen' => 'servicio_ficha',
                    'accion' => 'deshacer_entrega',
                    'destino_entrega' => $destino,
                    'cierre_entrega_id' => $cierre->id,
                    'detalle_ids_reabiertos' => $reabiertos->pluck('id')->all(),
                ],
            ]);
            $orden->detalles->load('estadosEstacion');
            $todosListos = $orden->detalles->every(fn ($detalle) => $detalle->estadosEstacion->isEmpty()
                ? in_array($detalle->estado_cocina, self::ESTADOS_LISTOS, true)
                : $detalle->estadosEstacion->every(fn ($estado) => in_array($estado->estado, self::ESTADOS_LISTOS, true)));
            $orden->update([
                'estado' => $todosListos ? 'listo' : 'preparando',
                'entregada_en' => null,
                'cubiertos_entregados' => $destino === 'mesa'
                    ? ($cierre->datos_anterior['cubiertos_entregados'] ?? $orden->cubiertos_entregados)
                    : $orden->cubiertos_entregados,
            ]);
            DB::afterCommit(fn () => app(\App\Services\ServicioLogrosService::class)
                ->invalidar((int) $cierre->user_id, $cierre->created_at->toDateString()));
            return $orden;
        }, 3);

        $this->notificarTrasRespuesta($orden, 'entrega_deshecha', $destino);
        return response()->json(['message' => 'La ficha volvió a Servicio.', 'orden_id' => $orden->id]);
    }

    private function completarEntrega(Orden $orden, bool $incluirCubiertos, ?string $destino)
    {
        $mesero = $this->meseroServicio();
        $destinoExplicito = $destino !== null;
        $destino ??= $this->destinoPredeterminado($orden);
        $orden = DB::transaction(function () use ($orden, $mesero, $incluirCubiertos, $destino, $destinoExplicito) {
            $orden = Orden::with(['detalles.combinacion.opciones.modificador', 'detalles.estadosEstacion', 'asignacionesServicio'])->lockForUpdate()->findOrFail($orden->id);
            $this->asegurarOrdenOperativa($orden);
            abort_if(!$destinoExplicito && $this->esPedidoMixto($orden), 422, 'Actualiza Servicio y selecciona la parte del pedido que deseas entregar.');
            abort_unless($this->responsableFichaId($orden, $destino) === $mesero->id, 403, 'Esta ficha no está asignada al usuario.');
            if ($orden->estado === 'entregado') return $orden;
            abort_if(in_array($orden->estado, ['entregado', 'cancelado'], true), 422, 'La ficha ya está cerrada.');
            $detallesGrupo = $orden->detalles->filter(fn ($detalle) => ($detalle->destino_entrega
                ?? $this->destinoPredeterminado($orden)) === $destino);
            abort_if($detallesGrupo->isEmpty(), 422, 'Esta parte del pedido ya no tiene productos.');
            abort_if($detallesGrupo->contains(fn ($detalle) => app(ServicioColaboracionService::class)->estado($detalle)['llevando_por_id'] !== null), 409, 'Hay productos en camino. Confirma su entrega antes de cerrar la ficha.');
            abort_unless($destino !== 'mesa' || $incluirCubiertos || $orden->cubiertos_entregados, 422, 'Marca los cubiertos como entregados antes de cerrar la ficha.');
            if ($incluirCubiertos) {
                // Este atajo es una confirmación operativa del mesero: si Cocina o
                // Parrilla no alcanzaron a marcar, conserva sus estados anteriores
                // en el historial y los completa junto con la entrega.
                foreach ($detallesGrupo as $detalle) {
                    app(KdsEstacionService::class)->sincronizarDetalle($detalle);
                }
                $orden->load('detalles.combinacion.opciones.modificador', 'detalles.estadosEstacion');
                $detallesGrupo = $orden->detalles->filter(fn ($detalle) => ($detalle->destino_entrega
                    ?? $this->destinoPredeterminado($orden)) === $destino);
            } else {
                $todosListos = $detallesGrupo->isNotEmpty() && $detallesGrupo->every(fn ($detalle) =>
                    $detalle->estadosEstacion->isNotEmpty()
                    && $detalle->estadosEstacion->every(fn ($estado) => in_array($estado->estado, self::ESTADOS_LISTOS, true))
                );
                abort_unless($todosListos, 422, 'Todos los productos deben estar listos antes de entregar.');
            }
            $idsMarcados = [];
            foreach ($detallesGrupo as $detalle) {
                $estadoServicio = app(ServicioColaboracionService::class)->estado($detalle);
                if (!$estadoServicio['entregado_por_id']) {
                    $idsMarcados[] = $detalle->id;
                    $estadoAnterior = $this->estadoAnteriorEntrega($detalle);
                    $detalle->estadosEstacion()->update(['estado' => 'servido', 'fecha_servido' => now()]);
                    $detalle->update(['estado_cocina' => 'servido', 'fecha_servido' => now()]);
                    app(ServicioColaboracionService::class)->registrar($detalle, $mesero->id, 'entregar', $estadoAnterior);
                }
            }
            // Los checks de producto registran quién lo llevó, pero no cierran la
            // ficha. Este registro separado prueba que se pulsó Entregar.
            $this->registrarEntregaFicha($orden, $mesero->id, $destino, $detallesGrupo->pluck('id'), $idsMarcados);
            $todoElPedidoEntregado = $this->todasLasFichasEntregadas($orden);
            $orden->update([
                'estado' => $todoElPedidoEntregado ? 'entregado' : $orden->estado,
                'entregada_en' => $todoElPedidoEntregado ? now() : null,
                'cubiertos_entregados' => $destino === 'mesa' && $incluirCubiertos ? true : $orden->cubiertos_entregados,
            ]);
            return $orden;
        });
        $this->notificarAsignaciones(
            app(ServicioAsignacionAutomaticaService::class)
                ->registrarYAsignar($mesero, $this->sessionIdActual($mesero))
        );
        // La entrega ya quedó confirmada: responder antes de contactar Reverb.
        app()->terminating(fn () => $this->notificar($orden, 'entregada', null, null, $destino));
        return response()->json([
            'message' => $incluirCubiertos ? 'Productos, cubiertos y pedido entregados.' : 'Pedido entregado.',
            'orden_id' => $orden->id,
            'destino_entrega' => $destino,
            'cubiertos_entregados' => (bool) $orden->cubiertos_entregados,
        ]);
    }

    public function actualizarDestino(Request $request, Orden $orden)
    {
        $user = $this->meseroServicio();
        $data = $request->validate(['destino' => 'required|in:mesa,llevar,delivery', 'destino_actual' => 'required|in:mesa,llevar,delivery']);
        $orden = DB::transaction(function () use ($orden, $user, $data) {
            $orden = Orden::lockForUpdate()->findOrFail($orden->id);
            $this->asegurarOrdenOperativa($orden);
            abort_if(in_array($orden->estado, ['cancelado', 'entregado'], true), 422, 'La ficha ya no admite cambios de destino.');
            abort_unless((int) $orden->mesero_id === (int) $user->id, 403, 'Solo el mesero responsable puede cambiar el destino.');
            $detalles = $orden->detalles()->lockForUpdate()->get();
            $orden->setRelation('detalles', $detalles);
            abort_if($detalles->isEmpty(), 422, 'El pedido no tiene productos.');
            abort_if($this->esPedidoMixto($orden), 422, 'El pedido es mixto. Cambia sus destinos desde Editar pedido.');
            $actual = $detalles->first()->destino_entrega ?: $this->destinoPredeterminado($orden);
            abort_unless($actual === $data['destino_actual'], 409, 'El destino cambió. Actualiza la ficha antes de continuar.');
            if ($actual === $data['destino']) return $orden;
            $colaboracion = app(ServicioColaboracionService::class);
            abort_if($detalles->contains(fn ($d) => !empty($colaboracion->estado($d)['llevando_por_id'])), 422, 'Hay productos en traslado. Finaliza o cancela su traslado antes de cambiar el destino.');
            $antes = $orden->only(['tipo_orden', 'mesa_id']);
            // Actualizar únicamente el destino evita reejecutar la preparación o descontar stock.
            $orden->detalles()->update(['destino_entrega' => $data['destino']]);
            app(\App\Services\OrdenDestinoService::class)->sincronizar($orden);
            $orden->update(['version' => ($orden->version ?? 0) + 1]);
            HistorialCambioOrden::create(['orden_id' => $orden->id, 'user_id' => $user->id, 'tipo_cambio' => 'estado_cambiado',
                'datos_anterior' => [...$antes, 'destino_entrega' => $actual],
                'datos_nuevo' => ['origen' => 'servicio_destino', 'accion' => 'cambiar_destino', 'destino_entrega' => $data['destino'], 'tipo_orden' => $orden->tipo_orden],
            ]);
            return $orden;
        });
        $this->notificarTrasRespuesta($orden, 'destino');
        return response()->json(['message' => 'Destino actualizado.', 'orden_id' => $orden->id, 'tipo_orden' => $orden->tipo_orden]);
    }

    public function actualizarMesa(Request $request, Orden $orden)
    {
        $this->meseroServicio();
        $data = $request->validate(['mesa_id' => ['required', 'integer', 'exists:mesas,id']]);
        $orden = DB::transaction(function () use ($orden, $data) {
            $orden = Orden::lockForUpdate()->findOrFail($orden->id);
            abort_if(in_array($orden->estado, ['entregado', 'cancelado'], true), 422, 'La ficha ya no admite cambios de mesa.');
            abort_unless($orden->tipo_orden === 'dine-in', 422, 'Solo las fichas para comer en el restaurante tienen mesa.');
            $orden->update(['mesa_id' => $data['mesa_id'], 'version' => ($orden->version ?? 0) + 1]);
            return $orden->load('mesa');
        });
        $this->notificarTrasRespuesta($orden, 'mesa');
        return response()->json(['orden_id' => $orden->id, 'mesa' => $orden->mesa->numero,
            'message' => 'Mesa actualizada.']);
    }

    public function actualizarCubiertos(Request $request, Orden $orden)
    {
        $this->meseroServicio();
        $entregados = $request->validate([
            'cubiertos_entregados' => ['required', 'boolean'],
        ])['cubiertos_entregados'];

        $orden = DB::transaction(function () use ($orden, $entregados) {
            $orden = Orden::lockForUpdate()->findOrFail($orden->id);
            $this->asegurarOrdenOperativa($orden);
            abort_if($orden->estado === 'cancelado', 422, 'No se pueden actualizar los cubiertos de una ficha cancelada.');
            $orden->update(['cubiertos_entregados' => (bool) $entregados]);
            return $orden;
        });

        $this->notificarTrasRespuesta($orden, 'cubiertos', 'mesa');

        return response()->json([
            'message' => $orden->cubiertos_entregados ? 'Cubiertos marcados como entregados.' : 'Cubiertos marcados como pendientes.',
            'orden_id' => $orden->id,
            'cubiertos_entregados' => $orden->cubiertos_entregados,
        ]);
    }

    public function actualizarUbicacionCliente(Request $request, Cliente $cliente)
    {
        $this->meseroServicio();
        $data = $request->validate([
            'direccion' => ['nullable', 'string', 'max:255'],
            'referencia_ubicacion' => ['nullable', 'string', 'max:255'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180'],
            'foto_local' => ['nullable', 'image', 'max:5120'],
            'eliminar_foto' => ['nullable', 'boolean'],
        ]);
        if ($request->boolean('eliminar_foto') && $cliente->foto_local) {
            Storage::disk('public')->delete($cliente->foto_local);
            $data['foto_local'] = null;
        }
        if ($request->hasFile('foto_local')) {
            if ($cliente->foto_local) Storage::disk('public')->delete($cliente->foto_local);
            $data['foto_local'] = $request->file('foto_local')->store('clientes/locales', 'public');
        }
        unset($data['eliminar_foto']);
        $cliente->update($data);
        return response()->json(['message' => 'Ubicación actualizada.', 'ubicacion_entrega' => [
            'direccion' => $cliente->direccion,
            'referencia' => $cliente->referencia_ubicacion,
            'latitud' => $cliente->latitud,
            'longitud' => $cliente->longitud,
            'foto_local_url' => $cliente->foto_local_url,
        ]]);
    }

    private function fichasDeOrden(Orden $orden)
    {
        $destinos = $orden->detalles->map(fn ($detalle) => $detalle->destino_entrega
            ?? $this->destinoPredeterminado($orden))->unique()->values();
        if ($destinos->isEmpty()) {
            $destinos = collect([$this->destinoPredeterminado($orden)]);
        }
        return $destinos->map(fn (string $destino) => $this->ficha($orden, $destino));
    }

    private function ficha(Orden $orden, ?string $destino = null): array
    {
        $destinosOrden = $orden->detalles->map(fn ($detalle) => $detalle->destino_entrega
            ?? $this->destinoPredeterminado($orden))->unique();
        $destino ??= $destinosOrden->first() ?? $this->destinoPredeterminado($orden);
        $esMixta = $destinosOrden->count() > 1;
        $asignacion = $esMixta
            ? $orden->asignacionesServicio->firstWhere('destino_entrega', $destino)
            : null;
        $meseroId = $esMixta ? $asignacion?->mesero_id : $orden->mesero_id;
        $meseroNombre = $esMixta ? $asignacion?->mesero?->name : $orden->mesero?->name;
        $kds = app(KdsEstacionService::class);
        $detalles = $orden->detalles->filter(fn ($detalle) => ($detalle->destino_entrega
            ?? $this->destinoPredeterminado($orden)) === $destino)->map(function ($detalle) use ($kds) {
            $listo = $detalle->estadosEstacion->isNotEmpty()
                && $detalle->estadosEstacion->every(fn ($estado) => in_array($estado->estado, self::ESTADOS_LISTOS, true));
            return [
                'id' => $detalle->id, 'cantidad' => $detalle->cantidad, 'producto' => $detalle->producto?->nombre,
                'producto_id' => $detalle->producto_id, 'imagen_url' => $detalle->producto?->imagen_url,
                'categoria' => $detalle->producto?->categoria?->parent?->nombre ?? $detalle->producto?->categoria?->nombre ?? 'Sin categoría',
                'categoria_directa_id' => $detalle->producto?->categoria_id,
                'categoria_directa' => $detalle->producto?->categoria?->nombre,
                'precio_unitario' => (float) $detalle->precio_unitario,
                'nota' => $detalle->nota, 'listo' => $listo, 'preparacion' => $kds->preparacionServicio($detalle),
                ...app(ServicioColaboracionService::class)->estado($detalle),
                'opciones' => $detalle->opciones->pluck('modificadorOpcion.nombre')->filter()->values(),
                'opciones_resumen' => app(\App\Services\ServicioGuarnicionesService::class)->resumir($detalle),
                'opciones_estilo' => $detalle->opciones->map(fn ($opcion) => [
                    'nombre' => $opcion->modificadorOpcion?->nombre,
                    'color_fondo' => $opcion->modificadorOpcion?->modificador?->color_fondo,
                ])->filter(fn ($opcion) => $opcion['nombre'])->values(),
            ];
        })->values();
        $entregadores = $detalles
            ->filter(fn ($detalle) => !empty($detalle['entregado_por_id']))
            ->map(fn ($detalle) => ['id' => (int) $detalle['entregado_por_id'], 'nombre' => $detalle['entregado_por']])
            ->unique('id')->values();
        $pendientesApoyo = $detalles->filter(fn ($detalle) => empty($detalle['entregado_por_id']));
        $transportistasApoyo = $pendientesApoyo->pluck('llevando_por_id')->filter()->unique()->values();
        $esApoyoCompleto = $pendientesApoyo->isNotEmpty()
            && $transportistasApoyo->count() === 1
            && $pendientesApoyo->every(fn ($detalle) => !empty($detalle['es_apoyo']))
            && $pendientesApoyo->every(fn ($detalle) => (int) ($detalle['llevando_por_id'] ?? 0) === (int) $transportistasApoyo->first());
        $apoyoPorId = $esApoyoCompleto ? (int) $transportistasApoyo->first() : null;
        $apoyoPor = $esApoyoCompleto ? $pendientesApoyo->first()['llevando_por'] : null;
        $apoyoHasta = $esApoyoCompleto ? $pendientesApoyo->first()['llevando_hasta'] : null;
        $esDelivery = $destino === 'delivery';
        $saldo = $esDelivery ? round((float) $orden->saldo_pendiente, 2) : null;
        $montoEsperado = $esDelivery && $orden->delivery_monto_esperado !== null
            ? round((float) $orden->delivery_monto_esperado, 2)
            : null;
        // Cocina y Parrilla usan `servido` para indicar que terminaron su parte.
        // Una ficha solo deja Servicio cuando un mesero registró la entrega real.
        $cierre = $detalles->isNotEmpty() && $pendientesApoyo->isEmpty()
            ? $this->cierreVigente($orden, $destino, $detalles->pluck('id')) : null;
        $grupoEntregado = $orden->estado === 'entregado' || $cierre !== null;
        $tipoVisual = match ($destino) {
            'mesa' => 'dine-in',
            'llevar' => 'to-go',
            'delivery' => 'delivery',
        };
        return [
            'id' => $orden->id, 'numero_orden' => $orden->numero_orden, 'created_at' => $orden->created_at,
            'ficha_clave' => $orden->id.'-'.$destino,
            'version' => (int) $orden->version,
            'destino_entrega' => $destino,
            'es_mixta' => $esMixta,
            'sufijo_ficha' => $esMixta ? match ($destino) {
                'mesa' => 'A',
                'llevar' => 'B',
                'delivery' => 'C',
            } : null,
            'entregada_en' => ($cierre?->created_at ?? $orden->entregada_en)?->toIso8601String(),
            'cierre_entrega_id' => $cierre?->id,
            'cerrada_por_id' => $cierre?->user_id,
            'cubiertos_entregados' => $destino !== 'mesa' ? true : (bool) $orden->cubiertos_entregados,
            'mesa' => $orden->mesa?->numero, 'cliente' => $orden->cliente?->nombre, 'cliente_id' => $orden->cliente_id,
            'observaciones' => $orden->comentarioGeneral(),
            'ubicacion_entrega' => $this->ubicacionEntrega($orden),
            'tipo_orden' => $tipoVisual,
            'tipo_orden_original' => $orden->tipo_orden,
            'tipo_flujo' => $orden->tipo_flujo,
            'estado_preorden' => $orden->estado_preorden,
            'preorden_activada_en' => $orden->preorden_activada_en?->toIso8601String(),
            'fecha_programada' => $orden->fecha_programada?->toIso8601String(),
            'hora' => ($orden->fecha_orden ?? $orden->created_at)?->format('H:i'),
            'tiempo_espera_minutos' => (int) ($orden->fecha_orden ?? $orden->created_at)?->diffInMinutes(now()),
            'mesero' => $meseroNombre, 'mesero_id' => $meseroId, 'estado' => $grupoEntregado ? 'entregado' : $orden->estado, 'detalles' => $detalles,
            'cambios' => $grupoEntregado ? [] : app(\App\Services\ServicioCambiosFichaService::class)
                ->paraDestino($orden, $destino, $esMixta ? null : $this->destinoPredeterminado($orden)),
            'apoyo_por_id' => $apoyoPorId,
            'apoyo_por' => $apoyoPor,
            'apoyo_hasta' => $apoyoHasta,
            'entregado_por_ids' => $entregadores->pluck('id'),
            'entregado_por_nombres' => $entregadores->pluck('nombre'),
            'total' => $esDelivery ? round((float) $orden->total, 2) : null,
            'saldo_pendiente' => $saldo,
            'delivery_monto_esperado' => $montoEsperado,
            'delivery_cambio_preparado' => $esDelivery && (bool) $orden->delivery_cambio_preparado,
            'delivery_cambio' => $montoEsperado !== null && $saldo !== null ? round(max(0, $montoEsperado - $saldo), 2) : null,
            'delivery_cambio_preparado_por' => $orden->deliveryCambioPreparadoPor?->name,
            'delivery_cambio_preparado_en' => $orden->delivery_cambio_preparado_en?->toIso8601String(),
            'listos' => $detalles->where('listo', true)->count(), 'total_items' => $detalles->count(),
            'todo_listo' => $detalles->isNotEmpty() && $detalles->every(fn ($detalle) => $detalle['listo']),
        ];
    }

    private function fichaPreorden(Orden $orden): array
    {
        return [
            'id' => $orden->id,
            'numero_orden' => $orden->numero_orden,
            'mesero_id' => $orden->mesero_id,
            'mesero' => $orden->mesero?->name,
            'tipo_flujo' => 'preorden',
            'created_at' => $orden->created_at,
            'tomada_en' => $orden->tomada_en,
            'mesa' => $orden->mesa?->numero,
            'cliente' => $orden->cliente?->nombre,
            'cliente_id' => $orden->cliente_id,
            'observaciones' => $orden->comentarioGeneral(),
            'ubicacion_entrega' => $this->ubicacionEntrega($orden),
            'tipo_orden' => $orden->tipo_orden,
            'fecha_programada' => $orden->fecha_programada,
            'estado_preorden' => $orden->estado_preorden,
            'detalles' => $orden->detalles->map(fn ($detalle) => [
                'id' => $detalle->id,
                'cantidad' => $detalle->cantidad,
                'producto' => $detalle->producto?->nombre,
                'producto_id' => $detalle->producto_id,
                'imagen_url' => $detalle->producto?->imagen_url,
                'categoria' => $detalle->producto?->categoria?->parent?->nombre ?? $detalle->producto?->categoria?->nombre ?? 'Sin categoría',
                'precio_unitario' => (float) $detalle->precio_unitario,
                'nota' => $detalle->nota,
                'opciones' => $detalle->opciones->pluck('modificadorOpcion.nombre')->filter()->values(),
                'opciones_resumen' => app(\App\Services\ServicioGuarnicionesService::class)->resumir($detalle),
                'opciones_estilo' => $detalle->opciones->map(fn ($opcion) => [
                    'nombre' => $opcion->modificadorOpcion?->nombre,
                    'color_fondo' => $opcion->modificadorOpcion?->modificador?->color_fondo,
                ])->filter(fn ($opcion) => $opcion['nombre'])->values(),
                'listo' => false,
            ])->values(),
            'total_items' => $orden->detalles->count(),
            'bloqueada' => true,
            'preorden_cliente_no_llego' => $orden->tipo_orden !== 'delivery' && $orden->fecha_programada?->isPast(),
            'preorden_proxima' => $orden->tipo_orden !== 'delivery' && $orden->fecha_programada?->lessThanOrEqualTo(now()->addMinutes(5)),
        ];
    }

    private function ubicacionEntrega(Orden $orden): ?array
    {
        $incluyeDelivery = $orden->tipo_orden === 'delivery'
            || $orden->detalles->contains(fn ($detalle) => $detalle->destino_entrega === 'delivery');
        if (!$incluyeDelivery || !$orden->cliente) return null;
        return [
            'direccion' => $orden->cliente->direccion,
            'referencia' => $orden->cliente->referencia_ubicacion,
            'latitud' => $orden->cliente->latitud,
            'longitud' => $orden->cliente->longitud,
            'foto_local_url' => $orden->cliente->foto_local_url,
        ];
    }

    private function asegurarOrdenOperativa(Orden $orden): void
    {
        abort_if($orden->esPreordenProgramada(), 422, 'La preorden está pendiente de activación y no puede procesarse.');
    }

    private function esPedidoMixto(Orden $orden): bool
    {
        return $orden->detalles->map(fn ($detalle) => $detalle->destino_entrega
            ?? $this->destinoPredeterminado($orden))->unique()->count() > 1;
    }

    private function destinoFicha(Orden $orden, ?string $destino): string
    {
        return $destino ?? $this->destinoPredeterminado($orden);
    }

    private function destinoPredeterminado(Orden $orden): string
    {
        return match ($orden->tipo_orden ?: 'dine-in') {
            'delivery' => 'delivery',
            'to-go' => 'llevar',
            default => 'mesa',
        };
    }

    private function destinoFichaParaTomar(Orden $orden, ?string $destino): string
    {
        if ($destino || !$this->esPedidoMixto($orden)) return $this->destinoFicha($orden, $destino);

        // Compatibilidad con teléfonos que todavía conservan la versión anterior:
        // esa pantalla enviaba únicamente el id del pedido. Si una de las dos
        // fichas ya está tomada, la intención solo puede ser tomar la restante.
        $destinos = $orden->detalles->pluck('destino_entrega')->filter()->unique();
        $asignados = $orden->asignacionesServicio->pluck('destino_entrega')->filter()->unique();
        $disponibles = $destinos->diff($asignados)->values();
        if ($disponibles->count() === 1) return (string) $disponibles->first();

        return $this->destinoFicha($orden, null);
    }

    private function destinoFichaParaLiberar(Orden $orden, ?string $destino, int $meseroId): string
    {
        if ($destino || !$this->esPedidoMixto($orden)) return $this->destinoFicha($orden, $destino);

        $propios = $orden->asignacionesServicio
            ->where('mesero_id', $meseroId)
            ->pluck('destino_entrega')
            ->filter()
            ->unique()
            ->values();
        if ($propios->count() === 1) return (string) $propios->first();

        $colaboracion = app(ServicioColaboracionService::class);
        $activos = $propios->filter(function (string $destinoPropio) use ($orden, $colaboracion) {
            $detalles = $orden->detalles->where('destino_entrega', $destinoPropio);
            return $detalles->isNotEmpty() && $detalles->contains(
                fn ($detalle) => empty($colaboracion->estado($detalle)['entregado_por_id'])
            );
        })->values();
        if ($activos->count() === 1) return (string) $activos->first();

        abort(422, 'Actualiza la pantalla para elegir la ficha que deseas liberar.');
    }

    private function responsableFichaId(Orden $orden, string $destino): ?int
    {
        if (!$this->esPedidoMixto($orden)) return $orden->mesero_id ? (int) $orden->mesero_id : null;

        $asignacion = $orden->asignacionesServicio->firstWhere('destino_entrega', $destino);
        return $asignacion?->mesero_id ? (int) $asignacion->mesero_id : null;
    }

    private function restaurarDetalleEntregado(OrdenDetalle $detalle, int $meseroId, KdsEstacionService $kds): void
    {
        $ultimaEntrega = $detalle->historialCambios->sortByDesc('id')->first(
            fn ($cambio) => ($cambio->datos_nuevo['origen'] ?? null) === 'colaboracion_servicio'
                && ($cambio->datos_nuevo['accion'] ?? null) === 'entregar'
        );
        $anterior = $ultimaEntrega?->datos_anterior ?? [];
        $estadosAnteriores = collect($anterior['estados_estacion'] ?? [])->keyBy('estacion_id');

        $kds->sincronizarDetalle($detalle);
        foreach ($detalle->estadosEstacion()->get() as $estadoEstacion) {
            $previo = $estadosAnteriores->get($estadoEstacion->estacion_id);
            $estadoEstacion->update([
                'estado' => $previo['estado'] ?? 'listo_para_recoger',
                'fecha_servido' => $previo['fecha_servido'] ?? null,
            ]);
        }
        $estadoDetalle = $anterior['estado_cocina'] ?? 'listo_para_recoger';
        $detalle->update([
            'estado_cocina' => $estadoDetalle,
            'fecha_servido' => $anterior['fecha_servido'] ?? null,
        ]);
        app(ServicioColaboracionService::class)->registrar($detalle, $meseroId, 'reabrir', [
            'estado_cocina' => 'servido',
            'restaurado_a' => $estadoDetalle,
        ]);
    }

    private function estadoAnteriorEntrega(OrdenDetalle $detalle, ?\Illuminate\Support\Collection $estados = null): array
    {
        return [
            'estado_cocina' => $detalle->estado_cocina,
            'fecha_servido' => $detalle->fecha_servido?->toIso8601String(),
            'estados_estacion' => ($estados ?? $detalle->estadosEstacion()->get())->map(fn ($estado) => [
                'estacion_id' => $estado->estacion_id,
                'estado' => $estado->estado,
                'fecha_servido' => $estado->fecha_servido?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    private function todasLasFichasEntregadas(Orden $orden): bool
    {
        $orden->load('detalles.historialCambios.user');
        $predeterminado = $this->destinoPredeterminado($orden);
        $grupos = $orden->detalles->groupBy(fn (OrdenDetalle $detalle) => $detalle->destino_entrega ?? $predeterminado);
        $colaboracion = app(ServicioColaboracionService::class);

        return $grupos->isNotEmpty() && $grupos->every(
            fn (Collection $detalles, string $destino) => $this->tieneCierreVigente($orden, $destino, $detalles->pluck('id'))
                && $detalles->every(fn ($detalle) => !empty($colaboracion->estado($detalle)['entregado_por_id']))
        );
    }

    private function tieneCierreVigente(Orden $orden, string $destino, Collection $idsDetalles): bool
    {
        return $this->cierreVigente($orden, $destino, $idsDetalles) !== null;
    }

    private function cierreVigente(Orden $orden, string $destino, Collection $idsDetalles): ?HistorialCambioOrden
    {
        // Un cierre no cubre unidades agregadas después al mismo destino.
        $ultimoAdicionalId = $orden->historialCambios
            ->filter(fn ($cambio) => $cambio->tipo_cambio === 'detalle_agregado'
                && $idsDetalles->contains($cambio->orden_detalle_id ?? ($cambio->datos_nuevo['detalle_id'] ?? null)))
            ->max('id') ?? 0;

        $ultimo = $orden->historialCambios->sortByDesc('id')->first(function ($cambio) use ($destino, $ultimoAdicionalId) {
            $datos = $cambio->datos_nuevo ?? [];
            return $cambio->orden_detalle_id === null
                && ($datos['origen'] ?? null) === 'servicio_ficha'
                && in_array($datos['accion'] ?? null, ['entregar', 'deshacer_entrega'], true)
                && ($datos['destino_entrega'] ?? null) === $destino
                && (int) $cambio->id > (int) $ultimoAdicionalId;
        });

        return ($ultimo?->datos_nuevo['accion'] ?? null) === 'entregar' ? $ultimo : null;
    }

    private function registrarEntregaFicha(Orden $orden, int $usuarioId, string $destino, Collection $idsDetalles, array $idsMarcados): void
    {
        $orden->loadMissing('historialCambios');
        if ($this->tieneCierreVigente($orden, $destino, $idsDetalles)) return;

        $orden->historialCambios->push(HistorialCambioOrden::create([
            'orden_id' => $orden->id,
            'orden_detalle_id' => null,
            'user_id' => $usuarioId,
            'tipo_cambio' => 'estado_cambiado',
            'datos_anterior' => ['cubiertos_entregados' => (bool) $orden->cubiertos_entregados],
            'datos_nuevo' => [
                'origen' => 'servicio_ficha',
                'detalle_ids_confirmados' => $idsMarcados,
                'accion' => 'entregar',
                'destino_entrega' => $destino,
            ],
        ]));
        DB::afterCommit(fn () => app(\App\Services\ServicioLogrosService::class)->invalidar($usuarioId));
    }

    private function registrarLiberacion(Orden $orden, int $meseroId, string $motivo): void
    {
        HistorialCambioOrden::create([
            'orden_id' => $orden->id,
            'user_id' => $meseroId,
            'tipo_cambio' => 'estado_cambiado',
            'datos_anterior' => ['mesero_id' => $meseroId, 'tomada_en' => $orden->tomada_en, 'accion' => $motivo],
            'datos_nuevo' => ['mesero_id' => null, 'tomada_en' => null, 'accion' => 'ficha_liberada'],
        ]);
    }

    private function usuarioConAcceso()
    {
        $user = auth('api')->user();
        $rol = mb_strtolower($user?->role?->nombre ?? '');
        abort_unless(in_array($rol, ['mesero', 'despacho', 'admin', 'administrador', 'gerente'], true), 403, 'No tienes acceso a Servicio.');
        return $user;
    }

    private function meseroServicio()
    {
        $user = auth('api')->user();
        $this->asegurarMesero($user);
        return $user;
    }

    private function asegurarMesero($user): void
    {
        abort_unless(mb_strtolower($user?->role?->nombre ?? '') === 'mesero', 403, 'La sesión no pertenece a un mesero.');
    }

    private function esMesero($user): bool
    {
        return mb_strtolower($user?->role?->nombre ?? '') === 'mesero';
    }

    private function esSesionServicio(): bool
    {
        try {
            return \Tymon\JWTAuth\Facades\JWTAuth::getPayload()->get('scope') === 'servicio';
        } catch (\Throwable) {
            return false;
        }
    }

    private function sessionIdActual($user): string
    {
        try {
            return (string) (JWTAuth::getPayload()->get('session_id') ?: 'principal-'.$user->id);
        } catch (\Throwable) {
            return 'principal-'.$user->id;
        }
    }

    private function notificarAsignaciones($ordenes): void
    {
        foreach ($ordenes as $orden) $this->notificar($orden, 'tomada');
    }

    private function notificarTrasRespuesta(Orden $orden, string $accion, ?string $destino = null): void
    {
        $actorId = auth('api')->id();
        $actorNombre = auth('api')->user()?->name;
        if (app()->runningUnitTests()) {
            $this->notificar($orden, $accion, $actorId, $actorNombre, $destino);
            return;
        }

        app()->terminating(fn () => $this->notificar($orden, $accion, $actorId, $actorNombre, $destino));
    }

    private function notificar(
        Orden $orden,
        string $accion = 'actualizada',
        ?int $actorId = null,
        ?string $actorNombre = null,
        ?string $destino = null,
    ): void
    {
        try {
            $ficha = null;
            if ($destino || in_array($accion, ['liberada', 'colaboracion', 'cubiertos'], true)) {
                $orden->load([
                    'mesa:id,numero', 'cliente', 'detalles.producto:id,nombre,categoria_id,imagen', 'detalles.producto.categoria:id,nombre,parent_id', 'detalles.producto.categoria.parent:id,nombre',
                    'detalles.opciones.modificadorOpcion:id,nombre,modificador_id', 'detalles.opciones.modificadorOpcion.modificador:id,nombre,color_fondo,estacion_id',
                    'detalles.combinacion.opciones.modificador', 'detalles.estadosEstacion.estacion:id,codigo', 'detalles.historialCambios.user:id,name',
                    'mesero:id,name', 'historialCambios',
                    'asignacionesServicio.mesero:id,name',
                    'pagos:id,id_orden,monto_pagado', 'deliveryCambioPreparadoPor:id,name',
                ]);
                $fichas = $this->fichasDeOrden($orden);
                $ficha = $destino ? $fichas->firstWhere('destino_entrega', $destino) : ($fichas->count() === 1 ? $fichas->first() : null);
            }
            $evento = ServicioFichaActualizadaEvent::desdeOrden($orden, $accion, $ficha, $destino);
            if ($accion === 'colaboracion') {
                $actorId ??= auth('api')->id();
                $actorNombre ??= auth('api')->user()?->name;
                $evento->actividad = [
                    'user_id' => $actorId,
                    'mensaje' => ($actorNombre ?: 'Otro mesero').' ayudó con productos de tu ficha #'.$orden->numero_orden.'.',
                ];
            }
            event($evento);
            event(new OrdenCocinaActualizadaEvent($orden, [], 'servicio'));
        }
        catch (\Throwable $e) { Log::warning('No se pudo notificar el cambio de servicio.', ['orden_id' => $orden->id, 'error' => $e->getMessage()]); }
    }
}

