<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\WebPushSubscription;
use App\Services\DiagnosticoOperativo;
use App\Services\DiagnosticoWebPush;
use App\Services\ReportePresasPollo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DiagnosticoController extends Controller
{
    public function index(Request $request, DiagnosticoOperativo $diagnostico, ReportePresasPollo $presas): JsonResponse
    {
        $datos = $request->validate([
            'seccion' => ['required', Rule::in([...DiagnosticoOperativo::SECCIONES, 'presas'])],
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.now()->subDays(14)->toDateString()],
        ]);

        $resultado = $datos['seccion'] === 'presas'
            ? ['reporte' => $presas->consultar($datos['fecha'])]
            : $diagnostico->leer($datos['seccion'], $datos['fecha']);

        return response()->json($resultado)
            ->header('Cache-Control', 'no-store');
    }

    public function incidencia(Request $request, DiagnosticoOperativo $diagnostico): JsonResponse
    {
        $datos = $request->validate([
            'origen' => ['required', 'in:Caja,Inventario,Cocina,Parrilla,Servicio'],
            'operacion' => ['required', 'in:error-de-interfaz,conexion-perdida'],
            'detalle' => ['sometimes', 'prohibited_unless:operacion,error-de-interfaz', 'array:clase,dispositivo,referencia'],
            'detalle.clase' => ['required_with:detalle', 'in:modulo,peticion,tipo,referencia,sintaxis,otra'],
            'detalle.dispositivo' => ['required_with:detalle', 'in:tv,web'],
            'detalle.referencia' => ['sometimes', 'string', 'regex:/\A(?:main|chunk|polyfills)-[A-Za-z0-9_-]{6,24}\.js:[1-9][0-9]{0,6}:[1-9][0-9]{0,6}\z/'],
        ]);
        $tipo = $datos['operacion'] === 'error-de-interfaz' ? 'interfaz' : 'conexion';
        $diagnostico->incidencia($datos['origen'], $tipo, $datos['operacion'], detalle: $datos['detalle'] ?? []);

        return response()->json(null, 204);
    }

    public function prepararSoporte(): JsonResponse
    {
        $rol = Role::query()->whereRaw('LOWER(TRIM(nombre)) = ?', ['soporte'])->first()
            ?? Role::firstOrCreate(['nombre' => 'Soporte'], ['descripcion' => 'Consulta de solo lectura de Diagnóstico']);

        return response()->json(['rol_id' => $rol->id]);
    }

    public function avisos(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'endpoint' => ['required', 'string', 'url:https', 'max:4096'],
            'keys.p256dh' => ['required', 'string', 'max:256', 'regex:/^[A-Za-z0-9_-]+=*$/'],
            'keys.auth' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_-]+=*$/'],
        ]);
        $url = parse_url($datos['endpoint']);
        $host = strtolower($url['host'] ?? '');
        $permitido = in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'], true)
            || str_ends_with($host, '.push.apple.com') || str_ends_with($host, '.notify.windows.com');
        abort_unless($permitido && !isset($url['user']) && !isset($url['pass']) && !isset($url['port']), 422,
            'El servicio de notificaciones de este navegador no es compatible.');

        $dispositivo = WebPushSubscription::updateOrCreate(
            ['endpoint_hash' => DiagnosticoWebPush::identidad($datos['endpoint'])],
            [
                'user_id' => $request->user('api')->id, 'station_code' => DiagnosticoWebPush::CANAL,
                'endpoint' => $datos['endpoint'], 'public_key' => $datos['keys']['p256dh'],
                'auth_token' => $datos['keys']['auth'], 'content_encoding' => 'aes128gcm', 'last_seen_at' => now(),
            ],
        );

        return response()->json(['activo' => true, 'prueba_enviada' => app(DiagnosticoWebPush::class)
            ->enviar($dispositivo, 'Aviso de prueba de este dispositivo.')]);
    }

    public function estadoAvisos(Request $request): JsonResponse
    {
        return response()->json(['activo' => $this->dispositivo($request)->exists()])
            ->header('Cache-Control', 'no-store');
    }

    public function desactivarAvisos(Request $request): JsonResponse
    {
        $this->dispositivo($request)->delete();

        return response()->json(null, 204);
    }

    private function dispositivo(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $datos = $request->validate(['endpoint' => ['required', 'string', 'max:4096']]);

        return WebPushSubscription::query()->where('station_code', DiagnosticoWebPush::CANAL)
            ->where('user_id', $request->user('api')->id)
            ->where('endpoint_hash', DiagnosticoWebPush::identidad($datos['endpoint']));
    }
}
