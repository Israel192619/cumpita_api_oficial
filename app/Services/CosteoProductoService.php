<?php

namespace App\Services;

use App\Models\ModificadorOpcion;
use App\Models\Producto;
use Illuminate\Support\Collection;

class CosteoProductoService
{
    public static function promedio(int $stock, ?float $costo, int $cantidad, float $nuevo, ?float $subtotal = null): ?float
    {
        if ($stock > 0 && $costo === null) {
            return null;
        }

        return round(($stock * ($costo ?? 0) + ($subtotal ?? ($cantidad * $nuevo))) / ($stock + $cantidad), 4);
    }

    public static function captura(Producto $producto, array $ids = [], ?Collection $opciones = null, ?array $original = null): array
    {
        $metodo = $original['metodo'] ?? $producto->metodo_costo;
        if (! $metodo) {
            return [];
        }

        $base = $original ? $original['base'] : $producto->costo_unitario;
        $costo = $base;
        $partes = [];
        if ($metodo === 'opciones') {
            $opciones ??= ModificadorOpcion::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $guardadas = collect($original['opciones'] ?? [])->groupBy('id');
            foreach ($ids as $id) {
                $guardada = $guardadas->get($id)?->shift();
                $opcion = $opciones->get($id);
                if (! $guardada && ! $opcion?->maneja_stock) {
                    continue;
                }
                if ($guardada) {
                    $partes[] = $guardada;
                    continue;
                }
                $inventario = $opcion->costo_unitario;
                $hereda = $opcion->heredaCosto($base);
                $valor = $hereda ? $base : $inventario;
                $partes[] = [
                    'registro' => DiarioCosto::venta($opcion, $inventario, $hereda),
                    'id' => (int) $id,
                    'costo' => $valor === null ? null : (float) $valor,
                    'hereda_costo' => $hereda,
                    'costo_inventario' => $inventario === null ? null : (float) $inventario,
                ];
            }
            $costo = match (true) {
                $partes === [] => $base,
                collect($partes)->contains(fn ($parte) => $parte['costo'] === null) => null,
                default => round(array_sum(array_column($partes, 'costo')), 4),
            };
        }

        return [
            'costo_unitario' => $costo,
            'costo_partes' => ['registro' => $metodo === 'promedio' ? DiarioCosto::venta($producto, $base) : null, 'metodo' => $metodo, 'base' => $base, 'opciones' => $partes],
        ];
    }

    public static function reponer(Producto|ModificadorOpcion $inventario, int $cantidad, mixed $costo): void
    {
        if (is_array($costo)) {
            $inventario->reposicionCosto = $costo;
            $costo = DiarioCosto::valor($costo);
        }
        if ($costo !== null && (! ($inventario instanceof Producto) || $inventario->metodo_costo === 'promedio')) {
            $inventario->costo_unitario = self::promedio($inventario->stock, $inventario->costo_unitario, $cantidad, (float) $costo);
        }
        $inventario->stock += $cantidad;
        $inventario->save();
    }

    public static function costoOpcion(?array $partes, int $id, int $indice): ?array
    {
        $opciones = array_values(array_filter($partes['opciones'] ?? [], fn ($parte) => $parte['id'] === $id));

        $parte = $opciones[$indice] ?? null;
        if ($parte && array_key_exists('costo_inventario', $parte)) {
            $parte['costo'] = $parte['costo_inventario'];
        }

        return $parte;
    }

    public static function costoInventario(?array $partes): ?array
    {
        return ($partes['metodo'] ?? null) === 'promedio' && $partes['base'] !== null ? ['costo' => $partes['base'], 'registro' => $partes['registro'] ?? null] : null;
    }
}
