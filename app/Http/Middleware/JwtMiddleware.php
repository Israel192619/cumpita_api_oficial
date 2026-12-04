<?php

namespace App\Http\Middleware;

use Tymon\JWTAuth\Facades\JWTAuth;
use Exception;
use App\Models\TvDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class JwtMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        try {
            JWTAuth::factory()->emptyClaims();
            $user = JWTAuth::parseToken()->authenticate();
            $deviceId = JWTAuth::getPayload()->get('tv_device_id');
            if ($deviceId) {
                $device = TvDevice::find($deviceId);
                if (!$user || !$device || !$device->permits($user)) return response()->json(['error' => 'TV no autorizada'], 401);
            }
        } catch (Exception $e) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }
        if (mb_strtolower(trim($user?->role?->nombre ?? '')) === 'soporte') {
            $ruta = $request->route()?->uri();
            $lectura = $request->isMethod('GET') && in_array($ruta, ['api/me', 'api/diagnostico'], true);
            abort_unless($lectura || ($request->isMethod('POST') && $ruta === 'api/logout'), 403,
                'Esta cuenta solo tiene acceso de lectura a Diagnóstico.');
        }

        return $next($request);
    }
}
