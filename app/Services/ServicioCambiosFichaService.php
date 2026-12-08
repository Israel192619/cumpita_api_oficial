<?php

namespace App\Services;

use App\Models\Orden;

class ServicioCambiosFichaService
{
    public function paraDestino(Orden $orden, string $destino, ?string $destinoAnteriorPorDefecto, ?int $estacionId = null): array
    {
        return $orden->historialCambios
            ->filter(fn ($historial) => in_array($historial->tipo_cambio, [
                'detalle_agregado', 'detalle_eliminado', 'detalle_modificado',
            ], true))
            ->map(function ($historial) use ($destino, $destinoAnteriorPorDefecto, $estacionId) {
                $antes = $this->detalle($historial->datos_anterior, $destino, $destinoAnteriorPorDefecto, $estacionId);
                $despues = $this->detalle($historial->datos_nuevo, $destino, $destinoAnteriorPorDefecto, $estacionId);
                if ($antes === $despues) return null;

                return [
                    'id' => (int) $historial->id,
                    'usuario_id' => $historial->user_id === null ? null : (int) $historial->user_id,
                    'antes' => $antes,
                    'despues' => $despues,
                ];
            })->filter()->sortBy('id')->values()->all();
    }

    private function detalle(?array $datos, string $destino, ?string $defecto, ?int $estacionId): ?array
    {
        if (!$datos || ($datos['destino_entrega'] ?? $defecto) !== $destino) return null;
        if ($estacionId !== null && !in_array($estacionId, $datos['estaciones_ids'] ?? [(int) ($datos['estacion_id'] ?? 0)], true)) return null;

        $opciones = collect($datos['modificadores'] ?? [])
            ->map(fn ($opcion) => is_array($opcion) ? ($opcion['nombre'] ?? null) : $opcion)
            ->filter()->sort()->values()->all();

        return [
            'producto' => $datos['producto_nombre'] ?? 'Producto',
            'cantidad' => (int) ($datos['cantidad'] ?? 1),
            'combinacion' => $datos['combinacion_nombre'] ?? null,
            'opciones' => $opciones,
            'nota' => $datos['nota'] ?? null,
        ];
    }
}
