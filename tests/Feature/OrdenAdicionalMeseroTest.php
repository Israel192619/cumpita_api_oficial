<?php

namespace Tests\Feature;

use App\Events\OrdenCocinaActualizadaEvent;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\EstacionTrabajo;
use App\Models\Mesa;
use App\Models\Modificador;
use App\Models\ModificadorOpcion;
use App\Models\Orden;
use App\Models\OrdenDetalle;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class OrdenAdicionalMeseroTest extends TestCase
{
    use RefreshDatabase;

    public function test_mesero_busca_y_agrega_sin_poder_alterar_precio(): void
    {
        Event::fake([OrdenCocinaActualizadaEvent::class]);
        [$mesero, $orden, $producto] = $this->escenario();
        $modificador = Modificador::create(['nombre' => 'Guarnición', 'tipo' => 'unico', 'requerido' => true, 'activo' => true]);
        $opcion = ModificadorOpcion::create(['modificador_id' => $modificador->id, 'nombre' => 'Mote', 'precio_extra' => 0, 'activo' => true]);
        $producto->opciones()->attach($opcion->id, ['predeterminado' => false]);
        OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $producto->id, 'estacion_id' => $producto->estacion_id, 'cantidad' => 1, 'precio_unitario' => 20]);
        $orden->update(['estado' => 'listo']);
        $token = JWTAuth::fromUser($mesero);

        $this->withToken($token)->getJson('/api/servicio/ordenes/buscar?q=Ana')
            ->assertOk()->assertJsonPath('ordenes.0.id', $orden->id);

        $this->withToken($token)->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", [
            'producto_id' => $producto->id, 'cantidad' => 2, 'precio_unitario' => 1,
            'subtotal' => 1, 'total' => 1, 'modificador_opcion_ids' => [$opcion->id],
        ])->assertCreated()->assertJsonPath('orden.total', '100.00');

        $this->assertDatabaseCount('orden_detalles', 3);
        $this->assertDatabaseHas('orden_detalles', ['orden_id' => $orden->id, 'precio_unitario' => '40.00']);
        $this->assertDatabaseHas('productos', ['id' => $producto->id, 'stock' => 8]);
        $this->assertDatabaseHas('ordenes', ['id' => $orden->id, 'estado' => 'preparando', 'estado_pago' => 'pendiente']);
        $this->assertDatabaseCount('historial_cambios_orden', 2);
        $this->assertDatabaseHas('historial_cambios_orden', ['orden_id' => $orden->id, 'user_id' => $mesero->id, 'tipo_cambio' => 'detalle_agregado']);
        $this->assertDatabaseCount('orden_detalle_estaciones', 3);
        Event::assertDispatched(OrdenCocinaActualizadaEvent::class, fn ($event) => $event->ordenId === $orden->id);

        $cajaRole = Role::create(['nombre' => 'Cajero']);
        $cajero = User::factory()->create(['role_id' => $cajaRole->id]);
        $this->withToken(JWTAuth::fromUser($cajero))->getJson('/api/ordenes')
            ->assertOk()->assertJsonPath('ordenes.0.id', $orden->id)
            ->assertJsonPath('ordenes.0.ultimo_cambio_mesero_en', fn ($value) => filled($value));
    }

    public function test_busqueda_incluye_ordenes_historicas_por_numero_cliente_y_mesa(): void
    {
        [$mesero, $orden] = $this->escenario();
        $orden->update(['estado' => 'entregado']);
        $token = JWTAuth::fromUser($mesero);

        foreach (['1050', 'Ana', '8'] as $termino) {
            $this->withToken($token)->getJson('/api/servicio/ordenes/buscar?q='.$termino)
                ->assertOk()->assertJsonPath('ordenes.0.id', $orden->id)
                ->assertJsonPath('ordenes.0.puede_agregar', true);
        }
        $this->withToken($token)->getJson('/api/servicio/ordenes/'.$orden->id)
            ->assertOk()->assertJsonPath('orden.puede_agregar', true);
    }

    public function test_preorden_programada_se_bloquea_y_activada_admite_adicional(): void
    {
        [$mesero, $orden, $producto] = $this->escenario();
        $token = JWTAuth::fromUser($mesero);
        $orden->update(['tipo_flujo' => 'preorden', 'estado_preorden' => 'programada']);

        $payload = ['producto_id' => $producto->id, 'cantidad' => 1, 'modificador_opcion_ids' => []];
        $this->withToken($token)->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", $payload)->assertStatus(422);
        $orden->update(['estado_preorden' => 'activada']);
        $this->withToken($token)->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", $payload)->assertCreated();
    }

    public function test_usuario_no_mesero_no_puede_usar_operacion(): void
    {
        [, $orden, $producto] = $this->escenario();
        $role = Role::create(['nombre' => 'Despacho']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $this->withToken(JWTAuth::fromUser($user))->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", [
            'producto_id' => $producto->id, 'cantidad' => 1,
        ])->assertForbidden();

        $meseroRole = Role::where('nombre', 'Mesero')->firstOrFail();
        $mesero = User::factory()->create(['role_id' => $meseroRole->id]);
        $tokenMesero = JWTAuth::fromUser($mesero);
        $this->withToken($tokenMesero)->postJson("/api/ordenes/{$orden->id}/activar-preorden")->assertForbidden();
        $this->withToken($tokenMesero)->postJson('/api/pagos-ordenes', [])->assertForbidden();
    }

    public function test_entregada_admite_adicional_y_regresa_a_atencion(): void
    {
        Event::fake([OrdenCocinaActualizadaEvent::class]);
        [$mesero, $orden, $producto] = $this->escenario();
        $orden->update(['estado' => 'entregado', 'entregada_en' => now(), 'mesero_id' => $mesero->id]);
        $anterior = OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $producto->id,
            'estacion_id' => $producto->estacion_id, 'cantidad' => 1, 'precio_unitario' => 20, 'estado_cocina' => 'servido']);
        $token = JWTAuth::fromUser($mesero);
        $this->withToken($token)->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", [
            'producto_id' => $producto->id, 'cantidad' => 1,
        ])->assertCreated()->assertJsonPath('orden.estado', 'preparando')
            ->assertJsonPath('orden.total', '60.00')->assertJsonPath('orden.detalles.0.categoria', 'Platos');
        $this->assertDatabaseHas('ordenes', ['id' => $orden->id, 'entregada_en' => null, 'mesero_id' => $mesero->id]);
        $this->assertDatabaseHas('orden_detalles', ['id' => $anterior->id, 'estado_cocina' => 'servido']);
        $this->assertDatabaseHas('orden_detalles', ['orden_id' => $orden->id, 'estado_cocina' => 'pendiente']);
        $this->withToken($token)->getJson('/api/servicio/fichas')->assertOk()
            ->assertJsonPath('mis_fichas.0.id', $orden->id)
            ->assertJsonPath('mis_fichas.0.detalles.0.categoria', 'Platos')
            ->assertJsonCount(0, 'mis_entregadas');
        $orden->update(['estado' => 'cancelado']);
        $this->withToken($token)->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", [
            'producto_id' => $producto->id, 'cantidad' => 1,
        ])->assertStatus(422);
    }

    public function test_adicional_respeta_reservas_ajenas_y_consume_solo_la_propia(): void
    {
        [$mesero, $orden, $producto] = $this->escenario();
        $token = JWTAuth::fromUser($mesero);
        $otra = (string) \Illuminate\Support\Str::uuid();
        $propia = (string) \Illuminate\Support\Str::uuid();
        $this->withToken($token)->postJson('/api/reservas-stock/sincronizar', [
            'sesion_id' => $otra, 'items' => [['producto_id' => $producto->id, 'cantidad' => 9]], 'opciones' => [],
        ])->assertOk();
        $this->withToken($token)->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", [
            'producto_id' => $producto->id, 'cantidad' => 2,
        ])->assertUnprocessable();
        $this->assertEquals(10, $producto->fresh()->stock);
        $this->withToken($token)->postJson('/api/servicio/reservas-stock/sincronizar', [
            'sesion_id' => $propia, 'items' => [['producto_id' => $producto->id, 'cantidad' => 1]], 'opciones' => [],
        ])->assertOk();
        $this->withToken($token)->getJson('/api/servicio/productos?reserva_sesion='.$propia)
            ->assertOk()->assertJsonPath('productos.0.stock_disponible', 1);
        $this->withToken($token)->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", [
            'producto_id' => $producto->id, 'cantidad' => 1, 'reserva_sesion' => $propia,
        ])->assertCreated();
        $this->assertEquals(9, $producto->fresh()->stock);
        $this->assertDatabaseMissing('reservas_stock', ['sesion_id' => $propia]);
        $this->assertDatabaseHas('reservas_stock', ['sesion_id' => $otra, 'cantidad' => 9]);
    }

    public function test_reservas_de_presas_se_comparten_con_pos_y_se_liberan_al_cancelar(): void
    {
        [$mesero, $orden, $producto] = $this->escenario();
        $grupo = Modificador::create(['nombre' => 'Presas', 'tipo' => 'multiple', 'requerido' => true, 'activo' => true]);
        $opcion = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Pecho', 'precio_extra' => 0, 'activo' => true, 'maneja_stock' => true, 'stock' => 2]);
        $producto->opciones()->attach($opcion->id, ['predeterminado' => false]);
        $token = JWTAuth::fromUser($mesero);
        $sesion = (string) \Illuminate\Support\Str::uuid();
        $this->withToken($token)->postJson('/api/servicio/reservas-stock/sincronizar', [
            'sesion_id' => $sesion, 'items' => [], 'opciones' => [['modificador_opcion_id' => $opcion->id, 'cantidad' => 2]],
        ])->assertOk();
        $this->withToken($token)->getJson('/api/productos')->assertOk()
            ->assertJsonPath('productos.0.modificadores.0.opciones.0.stock_disponible', 0);
        $this->withToken($token)->postJson('/api/reservas-stock/sincronizar', [
            'sesion_id' => (string) \Illuminate\Support\Str::uuid(), 'items' => [], 'opciones' => [['modificador_opcion_id' => $opcion->id, 'cantidad' => 1]],
        ])->assertUnprocessable();
        $payload = ['producto_id' => $producto->id, 'cantidad' => 1, 'modificador_opcion_ids' => [$opcion->id]];
        $this->withToken($token)->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", $payload)->assertUnprocessable();
        $this->assertEquals(10, $producto->fresh()->stock);
        $this->withToken($token)->deleteJson('/api/servicio/reservas-stock', ['sesion_id' => $sesion])->assertNoContent();
        $this->withToken($token)->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", $payload)->assertCreated();
        $this->assertEquals(1, $opcion->fresh()->stock);
    }

    public function test_conserva_mesero_y_checks_al_agregar_y_quitar_otro_destino(): void
    {
        Event::fake();
        [$mesero, $orden, $producto] = $this->escenario();
        $tomada = now()->subMinutes(5)->startOfSecond();
        $orden->update(['mesero_id' => $mesero->id, 'tomada_en' => $tomada]);
        $otro = User::factory()->create(['role_id' => $mesero->role_id]);
        $cajero = User::factory()->create(['role_id' => Role::create(['nombre' => 'Cajero'])->id]);
        $base = ['orden_id' => $orden->id, 'producto_id' => $producto->id, 'estacion_id' => $producto->estacion_id,
            'cantidad' => 1, 'precio_unitario' => 40, 'destino_entrega' => 'mesa', 'estado_cocina' => 'pendiente'];
        $marcado = OrdenDetalle::create($base);
        $pendiente = OrdenDetalle::create($base);
        $token = JWTAuth::fromUser($mesero);
        $this->withToken($token)->patchJson('/api/servicio/detalles/'.$marcado->id.'/confirmar')->assertOk();
        $this->postJson("/api/servicio/ordenes/{$orden->id}/adicionales", [
            'producto_id' => $producto->id, 'cantidad' => 1, 'destino_entrega' => 'llevar',
        ])->assertCreated();

        $this->assertNull($orden->fresh()->mesero_id);
        $this->assertDatabaseHas('orden_servicio_asignaciones', [
            'orden_id' => $orden->id, 'destino_entrega' => 'mesa', 'mesero_id' => $mesero->id,
            'tomada_en' => $tomada->toDateTimeString(),
        ]);
        $this->withToken(JWTAuth::fromUser($otro))->getJson('/api/servicio/fichas')->assertOk()
            ->assertJsonCount(1, 'mis_fichas')->assertJsonPath('mis_fichas.0.destino_entrega', 'llevar');
        $this->withToken($token)->getJson('/api/servicio/fichas')->assertOk()
            ->assertJsonPath('mis_fichas.0.destino_entrega', 'mesa')
            ->assertJsonPath('mis_fichas.0.detalles.0.servido', true);

        $itemsMesa = collect([$marcado, $pendiente])->map(fn ($detalle) => [
            'orden_detalle_id' => $detalle->id, 'producto_id' => $producto->id, 'cantidad' => 1,
            'precio_unitario' => 40, 'destino_entrega' => 'mesa',
        ])->all();
        $url = '/api/ordenes/'.$orden->id;
        $this->withToken(JWTAuth::fromUser($cajero))->putJson($url, [
            'expected_version' => $orden->fresh()->version, 'items' => $itemsMesa,
        ])->assertOk();
        $this->assertSame($mesero->id, $orden->fresh()->mesero_id);
        $this->assertSame($tomada->toDateTimeString(), $orden->fresh()->tomada_en->toDateTimeString());
        $this->assertFalse($orden->asignacionesServicio()->exists());

        $this->putJson($url, [
            'expected_version' => $orden->fresh()->version,
            'items' => [...$itemsMesa, ['producto_id' => $producto->id, 'cantidad' => 1, 'precio_unitario' => 40, 'destino_entrega' => 'llevar']],
        ])->assertOk();
        $this->assertSame($mesero->id, $orden->asignacionesServicio()->where('destino_entrega', 'mesa')->value('mesero_id'));
        $this->assertFalse($orden->asignacionesServicio()->where('destino_entrega', 'llevar')->exists());
        $this->assertSame('servido', $marcado->fresh()->estado_cocina);
    }

    private function escenario(): array
    {
        $role = Role::create(['nombre' => 'Mesero']);
        $mesero = User::factory()->create(['role_id' => $role->id]);
        $cliente = Cliente::create(['nombre' => 'Ana Cliente']);
        $mesa = Mesa::create(['numero' => '8', 'capacidad' => 4, 'estado' => 'ocupada']);
        $padre = Categoria::create(['nombre' => 'Platos']);
        $categoria = Categoria::create(['nombre' => 'Pescados', 'parent_id' => $padre->id]);
        $estacion = EstacionTrabajo::create(['nombre' => 'Parrilla', 'codigo' => 'PARRILLA', 'activa' => true, 'orden' => 1]);
        $producto = Producto::create(['categoria_id' => $categoria->id, 'estacion_id' => $estacion->id,
            'nombre' => 'Pescado', 'precio' => 40, 'activo' => true, 'maneja_stock' => true, 'stock' => 10, 'stock_minimo' => 1]);
        $orden = Orden::create(['user_id' => $mesero->id, 'cliente_id' => $cliente->id, 'mesa_id' => $mesa->id,
            'numero_orden' => 1050, 'subtotal' => 20, 'descuento' => 0, 'total' => 20, 'estado' => 'pendiente', 'estado_pago' => 'pendiente']);
        return [$mesero, $orden, $producto];
    }
}
