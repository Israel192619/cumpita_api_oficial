<?php

namespace App\Services;

use App\Events\StockPreparadoActualizadoEvent;
use App\Models\Producto;

class StockPreparadoService
{
    /** Positivo consume por una venta; negativo devuelve por edición o cancelación. */
    public function ajustarPorVenta(?Producto $producto, int $diferencia): void
    {
        if (!$producto || !$producto->maneja_stock_preparado || $diferencia === 0) return;
        $producto = Producto::lockForUpdate()->findOrFail($producto->id);
        if (!$producto->maneja_stock_preparado) return;
        $preparado = (int) ($producto->stock_preparado ?? 0);
        $pendiente = (int) ($producto->stock_pendiente_preparar ?? 0);
        if ($diferencia > 0) {
            $consumido = min($preparado, $diferencia);
            $preparado -= $consumido;
            $pendiente += $diferencia - $consumido;
        } else {
            $devuelto = abs($diferencia);
            $cubiertoPendiente = min($pendiente, $devuelto);
            $pendiente -= $cubiertoPendiente;
            $preparado += $devuelto - $cubiertoPendiente;
        }
        $producto->stock_preparado = $preparado;
        $producto->stock_pendiente_preparar = $pendiente;
        $producto->save();
        StockPreparadoActualizadoEvent::dispatch((int) $producto->id);
    }

    public function registrarPreparados(Producto $producto, int $cantidad): Producto
    {
        $producto = Producto::lockForUpdate()->findOrFail($producto->id);
        abort_unless($producto->maneja_stock_preparado, 422, 'Este producto no controla porciones preparadas.');
        $pendiente = (int) ($producto->stock_pendiente_preparar ?? 0);
        $cubierto = min($pendiente, $cantidad);
        $reservaNueva = $cantidad - $cubierto;
        abort_if(
            (int) ($producto->stock_preparado ?? 0) + $reservaNueva > (int) ($producto->stock ?? 0),
            422,
            'La cantidad cortada supera el stock disponible.'
        );
        $producto->stock_pendiente_preparar = $pendiente - $cubierto;
        $producto->stock_preparado = (int) ($producto->stock_preparado ?? 0) + $reservaNueva;
        $producto->save();
        StockPreparadoActualizadoEvent::dispatch((int) $producto->id);
        return $producto;
    }
}
