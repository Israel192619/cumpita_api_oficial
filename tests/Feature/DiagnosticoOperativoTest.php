<?php

namespace Tests\Feature;

use App\Models\{Categoria, Modificador, ModificadorOpcion, Producto, Role, User, WebPushSubscription};
use App\Services\{DiagnosticoOperativo, DiagnosticoWebPush};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Log, Route};
use Psr\Log\LoggerInterface;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class DiagnosticoOperativoTest extends TestCase
{
    use RefreshDatabase;

    public function test_soporte_solo_puede_leer_el_diagnostico(): void
    {
        $url = '/api/diagnostico?seccion=incidencias&fecha='.today()->toDateString();
        $this->getJson($url)->assertUnauthorized();
        $presas = '/api/diagnostico?seccion=presas&fecha='.today()->toDateString();
        $this->getJson($presas)->assertUnauthorized();
        $this->ingresar('Cajero');
        $this->getJson($url)->assertForbidden();
        $this->getJson($presas)->assertForbidden();
        $this->ingresar('Soporte');
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/diagnostico?seccion=../../laravel&fecha='.today()->toDateString())->assertUnprocessable();
        $this->getJson('/api/reportes/ventas')->assertForbidden();
        $this->getJson('/api/ajustes-stock')->assertForbidden();
        $this->postJson('/api/ajustes-stock')->assertForbidden();
        $this->postJson('/api/diagnostico/avisos')->assertForbidden();
        $this->postJson('/api/diagnostico/soporte')->assertForbidden();
        $this->postJson('/api/diagnostico/incidencias')->assertForbidden();
    }

    public function test_reporte_de_presas_incluye_pedidos_sin_cobrar_y_separa_preordenes_programadas(): void
    {
        $usuario = $this->ingresar('Soporte');
        $fecha = today();
        $producto = Producto::create([
            'categoria_id' => Categoria::create(['nombre' => 'Pollos'])->id,
            'nombre' => 'Pollo doble presa', 'precio' => 25, 'activo' => true,
        ]);
        $grupo = Modificador::create(['nombre' => 'Presas de pollo', 'tipo' => 'multiple', 'activo' => true]);
        $grupoAnterior = Modificador::create(['nombre' => 'Segunda presa', 'tipo' => 'multiple', 'activo' => false]);
        $otroGrupo = Modificador::create(['nombre' => 'Guarniciones', 'tipo' => 'multiple', 'activo' => true]);
        $pierna = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Pierna', 'activo' => true, 'maneja_stock' => true, 'stock' => 1]);
        $ala = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Ala', 'activo' => true, 'maneja_stock' => true, 'stock' => 0]);
        $piernaAnterior = ModificadorOpcion::create(['modificador_id' => $grupoAnterior->id, 'nombre' => 'pierna', 'activo' => true, 'maneja_stock' => true, 'stock' => 20]);
        $yuca = ModificadorOpcion::create(['modificador_id' => $otroGrupo->id, 'nombre' => 'Yuca', 'activo' => true]);

        $registrar = function (array $opciones, int $cantidad = 1, array $datos = []) use ($usuario, $producto, $fecha) {
            $orden = DB::table('ordenes')->insertGetId([
                'numero_orden' => 1, 'user_id' => $usuario->id, 'created_at' => $fecha,
                ...$datos,
            ]);
            $detalle = DB::table('orden_detalles')->insertGetId([
                'orden_id' => $orden, 'producto_id' => $producto->id, 'cantidad' => $cantidad,
            ]);
            DB::table('orden_detalle_opciones')->insert(array_map(fn ($id) => [
                'orden_detalle_id' => $detalle, 'modificador_opcion_id' => $id,
            ], $opciones));
        };
        $registrar([$pierna->id, $pierna->id, $yuca->id], 2);
        $registrar([$piernaAnterior->id], datos: ['estado' => 'entregado', 'estado_pago' => 'completado']);
        $registrar([$pierna->id], datos: ['estado_pago' => 'parcial', 'estado_preorden' => 'activada', 'tipo_flujo' => 'preorden',
            'fecha_orden' => $fecha, 'created_at' => $fecha->copy()->subDay()]);
        $registrar([$pierna->id], datos: ['estado' => 'cancelado']);
        $registrar([$pierna->id], datos: ['estado_solicitud' => 'pendiente', 'estado_preorden' => 'programada', 'tipo_flujo' => 'preorden']);
        $registrar([$pierna->id], datos: ['estado_solicitud' => 'aceptada', 'estado_preorden' => 'programada', 'tipo_flujo' => 'preorden',
            'solicitud_revisada_en' => $fecha, 'created_at' => $fecha->copy()->subDay()]);
        $registrar([$pierna->id], datos: ['created_at' => $fecha->copy()->subDay()]);

        $res = $this->getJson('/api/diagnostico?seccion=presas&fecha='.$fecha->toDateString())
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('reporte.totales', ['vendidas' => 6, 'sin_pago' => 4, 'pago_parcial' => 1, 'programadas' => 1])
            ->assertJsonCount(2, 'reporte.presas');
        $presas = collect($res->json('reporte.presas'))->keyBy(fn ($fila) => strtolower($fila['presa']));
        $this->assertSame(1, $presas['pierna']['stock_actual']);
        $this->assertSame(6, $presas['pierna']['vendidas']);
        $this->assertSame(0, $presas['ala']['stock_actual']);
        $this->assertSame(0, $presas['ala']['vendidas']);
    }

    public function test_administracion_puede_preparar_el_rol_sin_duplicarlo(): void
    {
        $this->ingresar('Administrador');
        $rol = $this->postJson('/api/diagnostico/soporte')->assertOk()->json('rol_id');
        $this->postJson('/api/diagnostico/soporte')->assertOk()->assertJsonPath('rol_id', $rol);
        $this->assertDatabaseHas('roles', ['id' => $rol, 'nombre' => 'Soporte']);
    }

    public function test_registra_la_operacion_fallida_sin_copiar_el_mensaje_privado(): void
    {
        Route::get('api/pos/fallo-prueba', fn () => abort(500, 'texto privado de ejemplo'))->middleware('api');
        $log = \Mockery::mock(LoggerInterface::class);
        $log->shouldReceive('info')->with('diagnostico', [
            'origen' => 'Caja', 'tipo' => 'servidor', 'operacion' => 'pos/fallo-prueba', 'estado' => 500,
        ])->once();
        Log::shouldReceive('channel')->with('diagnostico_incidencias')->once()->andReturn($log);
        $registro = \Mockery::mock(DiagnosticoWebPush::class);
        $registro->shouldReceive('alertar')->with('Caja')->once();
        $this->instance(DiagnosticoWebPush::class, $registro);

        $this->getJson('/api/pos/fallo-prueba')->assertStatus(500);
    }

    public function test_acepta_el_detalle_acotado_y_rechaza_urls_y_mensajes_libres(): void
    {
        $this->ingresar('Parrilla');
        $log = \Mockery::mock(LoggerInterface::class);
        $detalle = ['clase' => 'tipo', 'dispositivo' => 'tv', 'referencia' => 'chunk-EFGH5678.js:23:41'];
        $log->shouldReceive('info')->with('diagnostico', [
            'origen' => 'Parrilla', 'tipo' => 'interfaz', 'operacion' => 'error-de-interfaz', 'estado' => null, 'detalle' => $detalle,
        ])->once();
        Log::shouldReceive('channel')->with('diagnostico_incidencias')->once()->andReturn($log);
        $avisos = \Mockery::mock(DiagnosticoWebPush::class);
        $avisos->shouldReceive('alertar')->with('Parrilla')->once();
        $this->instance(DiagnosticoWebPush::class, $avisos);

        $ruta = '/api/diagnostico/incidencias';
        $incidencia = ['origen' => 'Parrilla', 'operacion' => 'error-de-interfaz'];
        $this->postJson($ruta, [...$incidencia, 'detalle' => [...$detalle, 'mensaje' => 'dato privado']])->assertUnprocessable();
        $this->postJson($ruta, [...$incidencia, 'detalle' => [...$detalle, 'referencia' => 'https://example.com/chunk-EFGH5678.js:23:41']])->assertUnprocessable();
        $this->postJson($ruta, [...$incidencia, 'detalle' => $detalle])->assertNoContent();
    }

    public function test_registra_por_separado_cambios_confirmados_de_producto_y_opcion(): void
    {
        $producto = Producto::create([
            'categoria_id' => Categoria::create(['nombre' => 'Bebidas'])->id,
            'nombre' => 'Bebida', 'precio' => 10, 'activo' => true, 'maneja_stock' => true, 'stock' => 4,
        ]);
        $grupo = Modificador::create(['nombre' => 'Sabores', 'tipo' => 'unico', 'activo' => true]);
        $opcion = ModificadorOpcion::create([
            'modificador_id' => $grupo->id, 'nombre' => 'Naranja', 'precio_extra' => 0,
            'activo' => true, 'maneja_stock' => true, 'stock' => 5,
        ]);

        $registros = [];
        $diagnostico = \Mockery::mock(DiagnosticoOperativo::class)->makePartial();
        $diagnostico->shouldReceive('registrar')->twice()->andReturnUsing(function ($seccion, $datos) use (&$registros) {
            $registros[$seccion] = [$datos['anterior'], $datos['actual']];
        });
        $this->instance(DiagnosticoOperativo::class, $diagnostico);

        DB::transaction(fn () => $producto->decrement('stock'));
        DB::transaction(fn () => $opcion->increment('stock', 2));
        DB::beginTransaction();
        $producto->increment('stock', 8);
        DB::rollBack();

        $this->assertSame(['productos' => [4, 3], 'modificadores' => [5, 7]], $registros);
    }

    public function test_el_aviso_de_diagnostico_conserva_la_suscripcion_de_parrilla(): void
    {
        $admin = $this->ingresar('Administrador');
        $endpoint = 'https://fcm.googleapis.com/fcm/send/dispositivo-de-prueba';
        $datos = ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'pw', 'auth' => 'auth']];
        $this->postJson('/api/web-push/subscriptions', $datos)->assertOk();
        $avisos = \Mockery::mock(DiagnosticoWebPush::class);
        $avisos->shouldReceive('enviar')->once()->withArgs(fn (WebPushSubscription $dispositivo, string $texto) =>
            $dispositivo->user_id === $admin->id && $dispositivo->station_code === 'DIAGNOSTICO'
        )->andReturnTrue();
        $this->instance(DiagnosticoWebPush::class, $avisos);

        $this->postJson('/api/diagnostico/avisos', $datos)->assertOk()->assertJsonPath('prueba_enviada', true);
        $this->postJson('/api/diagnostico/avisos/estado', ['endpoint' => $endpoint])->assertOk()->assertJsonPath('activo', true);
        $this->assertDatabaseCount('web_push_subscriptions', 2);
        $this->deleteJson('/api/diagnostico/avisos', ['endpoint' => $endpoint])->assertNoContent();
        $this->assertDatabaseHas('web_push_subscriptions', ['station_code' => 'PARRILLA', 'endpoint' => $endpoint]);
        $this->assertDatabaseMissing('web_push_subscriptions', ['station_code' => 'DIAGNOSTICO']);
        $this->postJson('/api/diagnostico/avisos', [...$datos, 'endpoint' => 'https://example.com/not-permitted'])->assertUnprocessable();
    }

    private function ingresar(string $rol): User
    {
        $usuario = User::factory()->create(['role_id' => Role::create(['nombre' => $rol])->id]);
        $this->withToken(JWTAuth::fromUser($usuario));
        return $usuario;
    }
}
