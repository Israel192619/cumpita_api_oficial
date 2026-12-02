<?php
namespace App\Services;

use App\Models\OrdenDetalle;

class ServicioGuarnicionesService
{
    public function resumir(OrdenDetalle $detalle): array
    {
        $actuales = $detalle->opciones->map(fn ($fila) => $fila->modificadorOpcion)->filter();
        $esGuarnicion = fn ($opcion) => in_array(mb_strtolower(trim($opcion->modificador?->nombre ?? '')), ['guarnicion', 'guarniciones'], true);
        $combinacion = $detalle->combinacion;
        $nombre = $combinacion?->nombre ?? $detalle->combinacion_nombre;
        $esClasica = in_array(mb_strtolower(trim($nombre ?? '')), ['normal', 'alternativo', 'alternativa'], true);
        $resumen = [];
        if ($combinacion && $esClasica) {
            $base = $combinacion->opciones->filter($esGuarnicion)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $seleccionadas = $actuales->filter($esGuarnicion)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($base === $seleccionadas) {
                $resumen[] = $nombre;
                $actuales = $actuales->reject($esGuarnicion);
            }
        }
        // Presas, términos y otros modificadores se conservan, incluidas repeticiones.
        foreach ($actuales->groupBy('nombre') as $nombreOpcion => $opciones) {
            $resumen[] = $opciones->count() > 1 ? $nombreOpcion.' ×'.$opciones->count() : $nombreOpcion;
        }
        return $resumen;
    }
}
