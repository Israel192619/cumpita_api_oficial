<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ServicioMiniaturaTest extends TestCase
{
    public function test_reduce_la_foto_y_reutiliza_su_version_webp(): void
    {
        if (!function_exists('imagewebp')) $this->markTestSkipped('La prueba requiere GD con WebP.');

        $archivo = 'foto-'.bin2hex(random_bytes(8)).'.png';
        $ruta = 'productos/'.$archivo;
        $cache = storage_path('app/servicio-miniaturas/v1-'.hash('sha256', $ruta).'.webp');
        Storage::fake('public');
        $imagen = imagecreatetruecolor(720, 480);
        ob_start();
        imagepng($imagen);
        Storage::disk('public')->put($ruta, ob_get_clean());

        try {
            $url = '/api/servicio/miniaturas/'.$archivo;
            $respuesta = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');
            $this->assertSame([112, 112, IMAGETYPE_WEBP], array_slice(getimagesize($cache), 0, 3));
            $this->assertLessThan(Storage::disk('public')->size($ruta), filesize($cache));
            $this->get($url, ['If-None-Match' => $respuesta->headers->get('ETag')])->assertStatus(304);
            Storage::disk('public')->delete($ruta);
            $this->get($url)->assertNotFound();
        } finally {
            if (is_file($cache)) unlink($cache);
        }
    }
}
