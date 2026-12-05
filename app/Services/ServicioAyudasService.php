<?php

namespace App\Services;

use App\Models\{HistorialCambioOrden, OrdenDetalle};
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ServicioAyudasService
{
    public function registrar(OrdenDetalle $detalle, int $ayudanteId, ?\Carbon\CarbonInterface $creadaEn = null): void
    {
        DB::transaction(function () use ($detalle, $ayudanteId, $creadaEn) {
            $orden = $detalle->orden()->lockForUpdate()->firstOrFail();
            $orden->load(['detalles', 'asignacionesServicio']);
            $predeterminado = match ($orden->tipo_orden) {
                'delivery' => 'delivery', 'to-go' => 'llevar', default => 'mesa',
            };
            $destino = $detalle->destino_entrega ?? $predeterminado;
            $responsableId = $this->responsableId($orden, $destino);
            if (!$responsableId || (int) $responsableId === $ayudanteId || $orden->estado === 'cancelado') return;

            $ayuda = HistorialCambioOrden::where('orden_id', $orden->id)
                ->where('user_id', $ayudanteId)
                ->where('datos_nuevo->origen', 'servicio_ayuda_automatica')
                ->where('datos_nuevo->destino_entrega', $destino)->first();
            $producto = $detalle->producto?->nombre ?? 'Producto';
            if ($ayuda) {
                $datos = $ayuda->datos_nuevo;
                $datos['productos'] = array_values(array_unique([...$datos['productos'], $producto]));
                $ayuda->update(['datos_nuevo' => $datos]);
            } else {
                $ayuda = HistorialCambioOrden::create([
                    'orden_id' => $orden->id, 'user_id' => $ayudanteId, 'tipo_cambio' => 'estado_cambiado',
                    'datos_nuevo' => [
                        'origen' => 'servicio_ayuda_automatica', 'destino_entrega' => $destino,
                        'responsable_id' => (int) $responsableId, 'productos' => [$producto],
                    ],
                ]);
            }
            if ($ayuda->wasRecentlyCreated && $creadaEn) {
                $ayuda->forceFill(['created_at' => $creadaEn])->save();
            }
            $fecha = $ayuda->created_at->toDateString();
            DB::afterCommit(fn () => app(ServicioLogrosService::class)->invalidar($ayudanteId, $fecha));
        });
    }

    private function responsableId(\App\Models\Orden $orden, string $destino): ?int
    {
        $predeterminado = match ($orden->tipo_orden) {
            'delivery' => 'delivery', 'to-go' => 'llevar', default => 'mesa',
        };
        $mixto = $orden->detalles->map(fn ($item) => $item->destino_entrega ?? $predeterminado)->unique()->count() > 1;
        $id = $mixto ? $orden->asignacionesServicio->firstWhere('destino_entrega', $destino)?->mesero_id : $orden->mesero_id;
        return $id ? (int) $id : null;
    }

    public function recuperarAnteriores(\App\Models\Orden $orden): void
    {
        $registradas = $orden->historialCambios->where('datos_nuevo.origen', 'servicio_ayuda_automatica')
            ->mapWithKeys(fn ($ayuda) => [$ayuda->user_id.':'.$ayuda->datos_nuevo['destino_entrega'] => true])->all();
        foreach ($orden->detalles as $detalle) {
            $entrega = $detalle->historialCambios->sortByDesc('id')->first(
                fn ($cambio) => ($cambio->datos_nuevo['origen'] ?? null) === 'colaboracion_servicio'
            );
            if (!$entrega || ($entrega->datos_nuevo['accion'] ?? null) !== 'entregar') continue;
            // Una entrega histórica no demuestra quién era responsable entonces.
            $asignacionOriginal = $orden->historialCambios->filter(fn ($cambio) =>
                ($cambio->datos_nuevo['accion'] ?? null) === 'asignacion_automatica'
                && ($cambio->datos_nuevo['destino_entrega'] ?? null) === ($detalle->destino_entrega ?? match ($orden->tipo_orden) {
                    'delivery' => 'delivery', 'to-go' => 'llevar', default => 'mesa',
                }) && $cambio->created_at->lte($entrega->created_at)
            )->sortByDesc('id')->first();
            $responsableOriginal = $entrega->datos_nuevo['responsable_id'] ?? $asignacionOriginal?->datos_nuevo['mesero_id'] ?? null;
            if (!$responsableOriginal || (int) $responsableOriginal === (int) $entrega->user_id) continue;
            $destino = $detalle->destino_entrega ?? match ($orden->tipo_orden) {
                'delivery' => 'delivery', 'to-go' => 'llevar', default => 'mesa',
            };
            if ($this->responsableId($orden, $destino) !== (int) $responsableOriginal) continue;
            $clave = $entrega->user_id.':'.$destino;
            if (isset($registradas[$clave])) continue;
            $this->registrar($detalle, (int) $entrega->user_id, $entrega->created_at);
            $registradas[$clave] = true;
        }
    }

    public function creditos(): Builder
    {
        return DB::table('historial_cambios_orden as h')
            ->join('ordenes as o', 'o.id', '=', 'h.orden_id')
            ->where('h.datos_nuevo->origen', 'servicio_ayuda_automatica')
            ->where('o.estado', '!=', 'cancelado')
            // Una entrega propia no se convierte en ayuda tras una reasignación.
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('historial_cambios_orden as asignacion_original')
                    ->whereColumn('asignacion_original.orden_id', 'h.orden_id')
                    ->whereColumn('asignacion_original.datos_nuevo->mesero_id', 'h.user_id')
                    ->where('asignacion_original.datos_nuevo->accion', 'asignacion_automatica')
                    ->whereColumn('asignacion_original.datos_nuevo->destino_entrega', 'h.datos_nuevo->destino_entrega')
                    ->whereColumn('asignacion_original.created_at', '<=', 'h.created_at')
                    ->whereNotExists(function ($later) {
                        $later->selectRaw('1')->from('historial_cambios_orden as asignacion_posterior')
                            ->whereColumn('asignacion_posterior.orden_id', 'h.orden_id')
                            ->where('asignacion_posterior.datos_nuevo->accion', 'asignacion_automatica')
                            ->whereColumn('asignacion_posterior.datos_nuevo->destino_entrega', 'h.datos_nuevo->destino_entrega')
                            ->whereColumn('asignacion_posterior.created_at', '<=', 'h.created_at')
                            ->whereColumn('asignacion_posterior.id', '>', 'asignacion_original.id');
                    });
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('historial_cambios_orden as revision')
                    ->whereColumn('revision.orden_id', 'h.orden_id')
                    ->where('revision.datos_nuevo->origen', 'servicio_ayuda')
                    ->where('revision.datos_nuevo->accion', 'rechazar')
                    ->whereColumn('revision.datos_nuevo->ayudante_id', 'h.user_id')
                    ->whereColumn('revision.datos_nuevo->destino_entrega', 'h.datos_nuevo->destino_entrega');
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('historial_cambios_orden as cierre')
                    ->whereColumn('cierre.orden_id', 'h.orden_id')->whereNull('cierre.orden_detalle_id')
                    ->whereColumn('cierre.user_id', 'h.user_id')
                    ->where('cierre.datos_nuevo->origen', 'servicio_ficha')
                    ->where('cierre.datos_nuevo->accion', 'entregar')
                    ->whereNotExists(fn ($reversion) => ServicioLogrosService::buscarReversionPosterior($reversion, 'cierre'))
                    ->whereColumn('cierre.datos_nuevo->destino_entrega', 'h.datos_nuevo->destino_entrega');
            })
            ->whereExists(function ($query) {
                $query->selectRaw('1')->from('historial_cambios_orden as entrega')
                    ->join('orden_detalles as detalle', 'detalle.id', '=', 'entrega.orden_detalle_id')
                    ->whereColumn('entrega.orden_id', 'h.orden_id')
                    ->whereColumn('entrega.user_id', 'h.user_id')
                    ->whereRaw("COALESCE(detalle.destino_entrega, CASE o.tipo_orden WHEN 'delivery' THEN 'delivery' WHEN 'to-go' THEN 'llevar' ELSE 'mesa' END) = ".$query->getGrammar()->wrap('h.datos_nuevo->destino_entrega'))
                    ->where('entrega.datos_nuevo->origen', 'colaboracion_servicio')
                    ->where('entrega.datos_nuevo->accion', 'entregar')
                    ->whereNotExists(function ($later) {
                        $later->selectRaw('1')->from('historial_cambios_orden as siguiente')
                            ->whereColumn('siguiente.orden_detalle_id', 'entrega.orden_detalle_id')
                            ->whereColumn('siguiente.id', '>', 'entrega.id')
                            ->where('siguiente.datos_nuevo->origen', 'colaboracion_servicio');
                    });
            });
    }

    public function notificaciones(int $responsableId): array
    {
        $hoy = \Carbon\CarbonImmutable::today(config('app.timezone'));
        return $this->creditos()->where('h.datos_nuevo->responsable_id', $responsableId)
            ->where('h.created_at', '>=', $hoy->toDateTimeString())
            ->where('h.created_at', '<', $hoy->addDay()->toDateTimeString())
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')->from('historial_cambios_orden as revision')
                    ->whereColumn('revision.orden_id', 'h.orden_id')
                    ->where('revision.datos_nuevo->origen', 'servicio_ayuda')
                    ->whereColumn('revision.datos_nuevo->ayudante_id', 'h.user_id')
                    ->whereColumn('revision.datos_nuevo->destino_entrega', 'h.datos_nuevo->destino_entrega');
            })
            ->join('users as ayudante', 'ayudante.id', '=', 'h.user_id')
            ->orderByDesc('h.created_at')->get(['h.*', 'o.numero_orden', 'ayudante.name as ayudante'])
            ->map(function ($ayuda) {
                $datos = json_decode($ayuda->datos_nuevo, true, 512, JSON_THROW_ON_ERROR);
                return [
                    'orden_id' => $ayuda->orden_id, 'numero_orden' => $ayuda->numero_orden,
                    'destino_entrega' => $datos['destino_entrega'], 'ayudante_id' => $ayuda->user_id,
                    'ayudante' => $ayuda->ayudante, 'productos' => $datos['productos'],
                    'fecha' => substr($ayuda->created_at, 0, 10),
                ];
            })->all();
    }

    public function invalidar(int $ordenId): void
    {
        $ayudas = HistorialCambioOrden::where('orden_id', $ordenId)
            ->where('datos_nuevo->origen', 'servicio_ayuda_automatica')->get();
        foreach ($ayudas as $ayuda) {
            $usuarioId = (int) $ayuda->user_id;
            $fecha = $ayuda->created_at->toDateString();
            DB::afterCommit(fn () => app(ServicioLogrosService::class)->invalidar($usuarioId, $fecha));
        }
    }
}
