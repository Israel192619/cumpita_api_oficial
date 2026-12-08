<?php

namespace App\Services;

use App\Models\Orden;

class ServicioCambiosFichaService
{
    public function paraDestino(Orden $orden, string $destino, ?string $destinoAnteriorPorDefecto): array
    {
        return $orden->historialCambios
            ->filter(fn ($historial) => in_array($historial->tipo_cambio, [
                'detalle_agregado', 'detalle_eliminado', 'detalle_modificado',
            ], true))
            ->map(function ($historial) use ($destino, $destinoAnteriorPorDefecto) {
                $antes = $this->detalle($historial->datos_anterior, $destino, $destinoAnteriorPorDefecto);
                $despues = $this->detalle($historial->datos_nuevo, $destino, $destinoAnteriorPorDefecto);
                if ($antes === $despues) return null;

                return [
                    'id' => (int) $historial->id,
                    'usuario_id' => $historial->user_id === null ? null : (int) $historial->user_id,
                    'antes' => $antes,
                    'despues' => $despues,
                ];
            })->filter()->sortBy('id')->values()->all();
    }

    private function detalle(?array $datos, string $destino, ?string $defecto): ?array
    {
        if (!$datos || ($datos['destino_entrega'] ?? $defecto) !== $destino) return null;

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
