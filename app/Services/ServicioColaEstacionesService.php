<?php
namespace App\Services;

use App\Models\{EstacionTrabajo, Orden};
use Illuminate\Support\Collection;

/** Proyección de lectura; reutiliza órdenes y estados ya cargados por Servicio. */
class ServicioColaEstacionesService
{
    public function construir(Collection $ordenes, Collection $fichas): array
    {
        // Mismo orden del tablero KDS: activadas primero, llegada efectiva e ID.
        $ordenadas = $ordenes->filter(fn ($o) => in_array($o->estado, ['pendiente', 'preparando', 'listo'], true)
            && !($o->tipo_flujo === 'preorden' && $o->estado_preorden !== 'activada'))
            ->sort(function ($a, $b) {
                $prioridad = fn ($o) => $o->tipo_flujo === 'preorden' && $o->estado_preorden === 'activada' ? 0 : 1;
                $fecha = fn ($o) => ($o->preorden_activada_en ?? $o->fecha_orden ?? $o->created_at)?->getTimestamp() ?? 0;
                return $prioridad($a) <=> $prioridad($b) ?: $fecha($a) <=> $fecha($b) ?: $a->id <=> $b->id;
            });
        $porOrden = $fichas->groupBy('id');
        return EstacionTrabajo::where('activa', true)->whereIn('codigo', ['COCINA', 'PARRILLA'])->orderBy('orden')->get(['id', 'nombre', 'codigo'])
            ->map(function ($estacion) use ($ordenadas, $porOrden) {
                $pendientes = []; $terminadas = [];
                foreach ($ordenadas as $orden) {
                    foreach ($porOrden->get($orden->id, collect()) as $ficha) {
                        if (in_array($ficha['estado'] ?? '', ['entregado', 'cancelado'], true)) continue;
                        $ids = collect($ficha['detalles'])->pluck('id');
                        $detalles = $orden->detalles->filter(fn ($d) => $ids->contains($d->id)
                            && $d->estadosEstacion->contains('estacion_id', $estacion->id));
                        if ($detalles->isEmpty()) continue;
                        $estado = fn ($d) => $d->estadosEstacion->firstWhere('estacion_id', $estacion->id)->estado;
                        $abiertos = $detalles->filter(fn ($d) => in_array($estado($d), ['pendiente', 'en_preparacion', 'listo_para_recoger'], true));
                        $bloqueada = $abiertos->contains(function ($d) use ($estacion) {
                            if ((int) $d->estacion_id === (int) $estacion->id) return false;
                            $principal = $d->estadosEstacion->firstWhere('estacion_id', $d->estacion_id);
                            return $principal && !in_array($principal->estado, ['listo_para_recoger', 'recogido', 'servido'], true);
                        });
                        $fila = [
                            'ficha_clave' => $ficha['ficha_clave'], 'orden_id' => $orden->id,
                            'numero_orden' => $ficha['numero_orden'], 'sufijo_ficha' => $ficha['sufijo_ficha'] ?? null,
                            'cliente' => $ficha['cliente'], 'mesa' => $ficha['mesa'], 'destino_entrega' => $ficha['destino_entrega'],
                            'mesero_id' => $ficha['mesero_id'], 'mesero' => $ficha['mesero'],
                            'preorden' => $orden->tipo_flujo === 'preorden', 'espera_otra_estacion' => $bloqueada,
                            'estado' => $abiertos->isEmpty() ? 'terminada' : ($abiertos->contains(fn ($d) => $estado($d) === 'en_preparacion') ? 'en_preparacion' : 'pendiente'),
                            'posicion' => $abiertos->isEmpty() ? null : count($pendientes) + 1,
                        ];
                        if ($abiertos->isEmpty()) $terminadas[] = $fila; else $pendientes[] = $fila;
                    }
                }
                return ['id' => $estacion->id, 'nombre' => $estacion->nombre, 'codigo' => $estacion->codigo, 'pendientes' => $pendientes, 'terminadas' => $terminadas];
            })->all();
    }
}


