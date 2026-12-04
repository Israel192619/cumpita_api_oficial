<?php

namespace App\Http\Middleware;

use App\Services\DiagnosticoOperativo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RegistrarDiagnostico
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);
        $ruta = $request->route()?->uri() ?? '';
        $ruta = str_starts_with($ruta, 'api/') ? substr($ruta, 4) : $ruta;
        $origen = match (true) {
            str_starts_with($ruta, 'ajustes-stock'), str_contains($ruta, 'stock-adjust'), str_starts_with($ruta, 'reservas-stock') => 'Inventario',
            str_starts_with($ruta, 'kds/') => 'Cocina y Parrilla',
            str_starts_with($ruta, 'servicio/') => 'Servicio',
            str_starts_with($ruta, 'pos/'), str_starts_with($ruta, 'ordenes'), str_starts_with($ruta, 'cajas') => 'Caja',
            default => null,
        };
        $estado = $respuesta->getStatusCode();
        $conflicto = $origen === 'Inventario' && $estado === 409;
        if ($origen && ($estado >= 500 || $conflicto)) {
            app(DiagnosticoOperativo::class)->incidencia($origen, $conflicto ? 'conflicto' : 'servidor', $ruta, $estado);
        }
        return $respuesta;
    }
}
