<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ReportePresasPollo
{
    private const GRUPOS = [
        'presa de pollo', 'presas de pollo', 'presa', 'presas', 'primera presa', 'segunda presa',
    ];

    public function consultar(string $fecha): array
    {
        $inicio = CarbonImmutable::parse($fecha, 'America/La_Paz')->startOfDay();
        $fin = $inicio->addDay();
        // Al aceptar una solicitud programada ya se descuenta su stock.
        $fechaPedido = "CASE WHEN orden.estado_preorden = 'programada'
            THEN COALESCE(orden.solicitud_revisada_en, orden.created_at)
            ELSE COALESCE(orden.fecha_orden, orden.created_at) END";
        $programada = "COALESCE(orden.estado_preorden, '') = 'programada'";

        $opciones = DB::table('modificador_opciones as opcion')
            ->join('modificadores as grupo', 'grupo.id', '=', 'opcion.modificador_id')
            ->whereIn(DB::raw('LOWER(TRIM(grupo.nombre))'), self::GRUPOS);

        $conteo = (clone $opciones)
            ->join('orden_detalle_opciones as seleccion', 'seleccion.modificador_opcion_id', '=', 'opcion.id')
            ->join('orden_detalles as detalle', 'detalle.id', '=', 'seleccion.orden_detalle_id')
            ->join('ordenes as orden', 'orden.id', '=', 'detalle.orden_id')
            ->where('orden.estado', '<>', 'cancelado')
            ->whereRaw("COALESCE(orden.estado_preorden, '') <> 'cancelada'")
            ->where(fn ($q) => $q->whereNull('orden.estado_solicitud')->orWhere('orden.estado_solicitud', 'aceptada'))
            ->whereRaw("($fechaPedido) >= ? AND ($fechaPedido) < ?", [$inicio, $fin])
            ->groupBy('opcion.id')
            ->select('opcion.id')
            ->selectRaw("SUM(CASE WHEN NOT ($programada) THEN detalle.cantidad ELSE 0 END) AS vendidas")
            ->selectRaw("SUM(CASE WHEN NOT ($programada) AND orden.estado_pago = 'pendiente' THEN detalle.cantidad ELSE 0 END) AS sin_pago")
            ->selectRaw("SUM(CASE WHEN NOT ($programada) AND orden.estado_pago = 'parcial' THEN detalle.cantidad ELSE 0 END) AS pago_parcial")
            ->selectRaw("SUM(CASE WHEN $programada THEN detalle.cantidad ELSE 0 END) AS programadas");

        $filas = $opciones->leftJoinSub($conteo, 'conteo', 'conteo.id', '=', 'opcion.id')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('grupo.activo', true)->where('opcion.activo', true))
                ->orWhereNotNull('conteo.id'))
            ->orderBy('opcion.nombre')
            ->get([
                'opcion.nombre', 'conteo.vendidas', 'conteo.sin_pago', 'conteo.pago_parcial', 'conteo.programadas',
                DB::raw('CASE WHEN grupo.activo AND opcion.activo AND opcion.maneja_stock THEN opcion.stock END AS stock'),
            ]);

        $campos = ['vendidas', 'sin_pago', 'pago_parcial', 'programadas'];
        $presas = $filas->groupBy(fn ($fila) => mb_strtolower(trim($fila->nombre)))
            ->map(function ($opciones) use ($campos) {
                $stock = $opciones->pluck('stock')->filter(fn ($cantidad) => $cantidad !== null);

                return [
                    'presa' => trim($opciones->first()->nombre),
                    ...array_combine($campos, array_map(fn ($campo) => (int) $opciones->sum($campo), $campos)),
                    'stock_actual' => $stock->isEmpty() ? null : (int) $stock->sum(),
                ];
            })->values();

        return [
            'presas' => $presas->all(),
            'totales' => array_combine($campos, array_map(fn ($campo) => $presas->sum($campo), $campos)),
        ];
    }
}
