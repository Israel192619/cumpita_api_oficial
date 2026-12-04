<?php

namespace App\Services;

use App\Models\Producto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

class DiagnosticoOperativo
{
    public const SECCIONES = ['incidencias', 'productos', 'modificadores'];

    public function incidencia(string $origen, string $tipo, string $operacion, ?int $estado = null, array $detalle = []): void
    {
        $this->registrar('incidencias', [
            'origen' => $origen, 'tipo' => $tipo, 'operacion' => $operacion, 'estado' => $estado,
            ...($detalle ? ['detalle' => $detalle] : []),
        ]);

        if ($tipo === 'servidor' || $tipo === 'interfaz') {
            app()->terminating(fn () => app(DiagnosticoWebPush::class)->alertar($origen));
        }
    }

    public function cambioModelo(Model $modelo): void
    {
        $tipo = $modelo instanceof Producto ? 'productos' : 'modificadores';
        $campos = $modelo instanceof Producto ? ['stock', 'stock_preparado'] : ['stock'];
        foreach ($campos as $campo) {
            if (!$modelo->wasChanged($campo)) continue;
            $datos = [
                'id' => (int) $modelo->getKey(), 'nombre' => $modelo->nombre,
                'campo' => $campo, 'anterior' => $modelo->getOriginal($campo), 'actual' => $modelo->{$campo},
                'operacion' => request()->route()?->uri() ?? 'sistema',
            ];
            $conexion = $modelo->getConnection();
            if ($conexion->transactionLevel() > 0) {
                $conexion->afterCommit(fn () => $this->registrar($tipo, $datos));
            } else {
                $this->registrar($tipo, $datos);
            }
        }
    }

    public function registrar(string $seccion, array $datos): void
    {
        try {
            Log::channel('diagnostico_'.$seccion)->info('diagnostico', $datos);
        } catch (Throwable $error) {
            // Un fallo del diagnóstico no debe impedir una venta ni reintentar un ajuste.
            error_log('No se pudo escribir el diagnóstico de Toñito: '.get_class($error));
        }
    }

    public function leer(string $seccion, string $fecha): array
    {
        $ruta = storage_path("logs/diagnostico-{$seccion}-{$fecha}.log");
        if (!is_file($ruta)) return ['registros' => [], 'limitado' => false];

        $archivo = fopen($ruta, 'rb');
        if ($archivo === false) throw new \RuntimeException('No se pudo abrir el registro de diagnóstico.');
        try {
            // Lectura acotada, incluso en días con mucho movimiento.
            $bytes = fstat($archivo)['size'];
            $inicio = max(0, $bytes - 262144);
            fseek($archivo, $inicio);
            if ($inicio > 0) fgets($archivo);
            $lineas = explode("\n", (string) stream_get_contents($archivo, 262144));
        } finally {
            fclose($archivo);
        }

        $registros = [];
        foreach (array_reverse($lineas) as $linea) {
            $entrada = json_decode($linea, true);
            if (!is_array($entrada) || !isset($entrada['datetime'], $entrada['context'])) continue;
            $registros[] = ['fecha' => $entrada['datetime'], ...$entrada['context']];
            if (count($registros) > 150) break;
        }

        return [
            'registros' => array_slice($registros, 0, 150),
            'limitado' => $inicio > 0 || count($registros) > 150,
        ];
    }
}
