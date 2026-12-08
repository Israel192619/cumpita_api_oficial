<?php

namespace App\Services;

use App\Models\Orden;
use Illuminate\Support\Collection;

class OrdenDestinoService
{
    public function destinoPredeterminado(Orden $orden): string
    {
        return match ($orden->tipo_orden) {
            'to-go' => 'llevar',
            'delivery' => 'delivery',
            default => 'mesa',
        };
    }

    public function normalizarDestinos(Orden $orden, Collection $destinos): Collection
    {
        $predeterminado = $this->destinoPredeterminado($orden);
        return $destinos->map(fn ($destino) => $destino ?: $predeterminado)->unique()->values();
    }

    public function destinosActuales(Orden $orden): Collection
    {
        return $this->normalizarDestinos($orden, $orden->detalles()->pluck('destino_entrega'));
    }

    /** Calcula el tipo general sin cambiar unidades, producción ni entregas. */
    public function cambios(Orden $orden, Collection $destinos): array
    {
        $destinos = $this->normalizarDestinos($orden, $destinos);
        if ($destinos->isEmpty()) return [];

        $cambios = [];
        if ($destinos->count() === 1) {
            $tipo = match ($destinos->first()) {
                'mesa' => 'dine-in',
                'llevar' => 'to-go',
                'delivery' => 'delivery',
                default => $orden->tipo_orden,
            };
            if ($tipo !== $orden->tipo_orden) {
                $cambios = [
                    'tipo_orden' => $tipo,
                    'delivery_monto_esperado' => null,
                    'delivery_cambio_preparado' => false,
                    'delivery_cambio_preparado_por' => null,
                    'delivery_cambio_preparado_en' => null,
                ];
            }
        }
        // Mesa es opcional. En pedidos mixtos solo se conserva si hay productos para mesa.
        if (!$destinos->contains('mesa') && $orden->mesa_id !== null) {
            $cambios['mesa_id'] = null;
        }
        return $cambios;
    }

    public function sincronizar(Orden $orden, ?Collection $destinosAnteriores = null): void
    {
        // Consultar detalles persistidos evita usar una relación anterior a la edición.
        $destinos = $this->destinosActuales($orden);
        $cambios = $this->cambios($orden, $destinos);
        if ($cambios) $orden->update($cambios);
        if ($destinosAnteriores === null || $orden->esPreordenProgramada()
            || ($destinos->diff($destinosAnteriores)->isEmpty() && $destinosAnteriores->diff($destinos)->isEmpty())) return;

        $this->conservarAsignaciones($orden, $destinos, $destinosAnteriores->first());
    }

    /** Se ejecuta con el pedido bloqueado, tanto al editar como al repartir. */
    public function conservarAsignaciones(Orden $orden, Collection $destinos, ?string $destinoAnterior = null): void
    {
        $asignaciones = $orden->asignacionesServicio();
        if ($destinos->count() > 1) {
            $destinoAnterior ??= $this->destinoPredeterminado($orden);
            if ($orden->mesero_id && $destinos->contains($destinoAnterior)) {
                $asignaciones->firstOrCreate(['destino_entrega' => $destinoAnterior], [
                    'mesero_id' => $orden->mesero_id,
                    'tomada_en' => $orden->tomada_en,
                ]);
            }
            if ($orden->mesero_id) $orden->update(['mesero_id' => null, 'tomada_en' => null]);
            $asignaciones->whereNotIn('destino_entrega', $destinos)->delete();
        } else {
            $vigente = $orden->asignacionesServicio->firstWhere('destino_entrega', $destinos->first());
            if ($vigente && !$orden->mesero_id) {
                $orden->update(['mesero_id' => $vigente->mesero_id, 'tomada_en' => $vigente->tomada_en]);
            }
            $asignaciones->delete();
        }
        $orden->unsetRelation('asignacionesServicio');
    }
}
