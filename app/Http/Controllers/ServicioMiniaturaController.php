<?php

namespace App\Http\Controllers;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ServicioMiniaturaController extends Controller
{
    public function __invoke(Request $request, string $archivo, Filesystem $files)
    {
        $ruta = 'productos/'.$archivo;
        $disco = Storage::disk('public');
        abort_unless($disco->exists($ruta), 404);
        $cache = storage_path('app/servicio-miniaturas/v1-'.hash('sha256', $ruta).'.webp');
        if (!$files->isFile($cache)) {
            $miniatura = function_exists('imagewebp') && $disco->size($ruta) <= 2 * 1024 * 1024
                ? $this->reducir($disco->get($ruta))
                : null;
            if ($miniatura === null) return redirect('/storage/'.$ruta);

            $files->ensureDirectoryExists(dirname($cache));
            $files->replace($cache, $miniatura);
        }

        $respuesta = response()->file($cache, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'public, max-age=604800, immutable',
        ]);
        $respuesta->setAutoEtag();
        $respuesta->isNotModified($request);
        return $respuesta;
    }

    private function reducir(?string $bytes): ?string
    {
        if (!$bytes) return null;
        $dimensiones = @getimagesizefromstring($bytes);
        if (!$dimensiones || $dimensiones[0] * $dimensiones[1] > 12_000_000) return null;

        $original = @imagecreatefromstring($bytes);
        if (!$original) return null;
        [$ancho, $alto] = $dimensiones;
        $lado = min($ancho, $alto);
        $salida = min(112, $lado);
        $imagen = imagecreatetruecolor($salida, $salida);
        imagealphablending($imagen, false);
        imagesavealpha($imagen, true);
        imagecopyresampled($imagen, $original, 0, 0, intdiv($ancho - $lado, 2), intdiv($alto - $lado, 2), $salida, $salida, $lado, $lado);
        ob_start();
        try {
            $resultado = imagewebp($imagen, null, 78) ? ob_get_contents() : false;
            return $resultado ?: null;
        } finally {
            ob_end_clean();
        }
    }
}
