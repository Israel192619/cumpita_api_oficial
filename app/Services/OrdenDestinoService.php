<?php

namespace App\Services;

use App\Models\Orden;
use Illuminate\Support\Collection;

class OrdenDestinoService
{
    /** Calcula el tipo general sin cambiar unidades, producción ni entregas. */
    public function cambios(Orden $orden, Collection $destinos): array
    {
        $predeterminado = match ($orden->tipo_orden) {
            'to-go' => 'llevar',
            'delivery' => 'delivery',
            default => 'mesa',
        };
        $destinos = $destinos->map(fn ($destino) => $destino ?: $predeterminado)->unique()->values();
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

    public function sincronizar(Orden $orden): void
    {
        // Consultar detalles persistidos evita usar una relación anterior a la edición.
        $cambios = $this->cambios($orden, $orden->detalles()->pluck('destino_entrega'));
        if ($cambios) $orden->update($cambios);
    }
}
