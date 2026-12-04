<?php

namespace App\Services;

use App\Models\WebPushSubscription;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

class DiagnosticoWebPush
{
    public const CANAL = 'DIAGNOSTICO';

    public static function identidad(string $endpoint): string
    {
        return hash('sha256', self::CANAL.':'.$endpoint);
    }

    public function alertar(string $origen): void
    {
        try {
            if (!Cache::add('diagnostico-aviso:'.$origen, true, now()->addMinutes(5))) return;
            $dispositivos = WebPushSubscription::query()->where('station_code', self::CANAL)
                ->whereHas('user.role', fn ($query) => $query->whereRaw('LOWER(TRIM(nombre)) IN (?, ?, ?)', ['admin', 'administrador', 'gerente']))
                ->get();
            foreach ($dispositivos as $dispositivo) {
                $this->enviar($dispositivo, 'Se registró un fallo en '.$origen.'. Abre Diagnóstico para revisar.');
            }
        } catch (Throwable $error) {
            error_log('No se pudo preparar el aviso de diagnóstico de Toñito: '.get_class($error));
        }
    }

    public function enviar(WebPushSubscription $dispositivo, string $texto): bool
    {
        try {
            $vapid = config('webpush.vapid');
            if (empty($vapid['public_key']) || empty($vapid['private_key']) || empty($vapid['subject'])) return false;

            $push = new WebPush([
                'VAPID' => ['subject' => $vapid['subject'], 'publicKey' => $vapid['public_key'], 'privateKey' => $vapid['private_key']],
            ], ['TTL' => 1800, 'urgency' => 'high'], new Client([
                'timeout' => 4, 'connect_timeout' => 2, 'allow_redirects' => false,
            ]));
            $reporte = $push->sendOneNotification(Subscription::create([
                'endpoint' => $dispositivo->endpoint, 'publicKey' => $dispositivo->public_key,
                'authToken' => $dispositivo->auth_token, 'contentEncoding' => $dispositivo->content_encoding,
            ]), json_encode(['tonitoNotification' => [
                'title' => 'Diagnóstico de Toñito', 'body' => $texto, 'url' => '/app/diagnostico',
                'matchPath' => '/app/diagnostico', 'tag' => 'diagnostico-tonito', 'showWhenVisible' => true,
            ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            if ($reporte->isSubscriptionExpired()) $dispositivo->delete();

            return $reporte->isSuccess();
        } catch (Throwable $error) {
            error_log('No se pudo enviar el aviso de diagnóstico de Toñito: '.get_class($error));
            return false;
        }
    }
}
