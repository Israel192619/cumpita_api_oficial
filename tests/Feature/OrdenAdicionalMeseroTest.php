<?php

namespace Tests\Feature;

use App\Events\OrdenCocinaActualizadaEvent;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\EstacionTrabajo;
use App\Models\HistorialCambioOrden;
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
use Illuminate\Support\Facades\Hash;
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

    public function test_mesero_quita_producto_y_devuelve_stock_de_producto_y_opciones(): void
    {
        [$mesero, $orden, $producto] = $this->escenario();
        $producto->update(['stock' => 8]);
        $grupo = Modificador::create(['nombre' => 'Presas', 'tipo' => 'multiple', 'requerido' => true, 'activo' => true]);
        $opcion = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Pecho', 'precio_extra' => 2, 'activo' => true, 'maneja_stock' => true, 'stock' => 3]);
        $conservar = OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $producto->id,
            'estacion_id' => $producto->estacion_id, 'cantidad' => 1, 'precio_unitario' => 20]);
        $quitar = OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $producto->id,
            'estacion_id' => $producto->estacion_id, 'cantidad' => 1, 'precio_unitario' => 20]);
        $quitar->opciones()->create(['modificador_opcion_id' => $opcion->id, 'precio_extra' => 2]);
        $orden->update(['cliente_id' => null]);

        $this->withHeaders(['X-Service-Request' => '1', 'X-Service-Session' => '1'])
            ->withToken(JWTAuth::fromUser($mesero))->putJson("/api/ordenes/{$orden->id}", [
            'expected_version' => $orden->fresh()->version,
            'tipo_orden' => 'dine-in',
            'subtotal' => 20,
            'total' => 20,
            'items' => [[
                'orden_detalle_id' => $conservar->id,
                'producto_id' => $producto->id,
                'cantidad' => 1,
                'precio_unitario' => 20,
                'modificadores' => [],
                'destino_entrega' => 'mesa',
            ]],
        ])->assertOk()->assertJsonPath('orden.total', '20.00');

        $this->assertDatabaseMissing('orden_detalles', ['id' => $quitar->id]);
        $this->assertEquals(9, $producto->fresh()->stock);
        $this->assertEquals(4, $opcion->fresh()->stock);
        $this->assertDatabaseHas('historial_cambios_orden', ['orden_id' => $orden->id, 'tipo_cambio' => 'detalle_eliminado', 'user_id' => $mesero->id]);
    }

    public function test_mesero_cancela_pedido_sin_pago_y_devuelve_todo_el_stock(): void
    {
        [$mesero, $orden, $producto] = $this->escenario();
        $rolAutorizador = Role::create(['nombre' => 'Encargado']);
        $autorizador = User::factory()->create([
            'role_id' => $rolAutorizador->id,
            'pin' => Hash::make('8642'),
        ]);
        $producto->update(['stock' => 8]);
        OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $producto->id,
            'estacion_id' => $producto->estacion_id, 'cantidad' => 2, 'precio_unitario' => 20]);

        $this->withToken(JWTAuth::fromUser($mesero))->postJson("/api/servicio/ordenes/{$orden->id}/cancelar", [
            'motivo' => 'Cliente canceló',
            'autorizador_id' => $autorizador->id,
            'pin' => '8642',
        ])->assertOk()->assertJsonPath('message', 'Pedido cancelado. El stock fue devuelto.');

        $this->assertDatabaseHas('ordenes', ['id' => $orden->id, 'estado' => 'cancelado', 'estado_pago' => 'completado']);
        $this->assertEquals(10, $producto->fresh()->stock);
        $this->assertDatabaseHas('historial_cambios_orden', ['orden_id' => $orden->id, 'tipo_cambio' => 'orden_cancelada', 'user_id' => $autorizador->id]);
        $historial = HistorialCambioOrden::where('orden_id', $orden->id)->where('tipo_cambio', 'orden_cancelada')->firstOrFail();
        $this->assertSame($mesero->id, $historial->datos_nuevo['solicitado_por_id']);
        $this->assertSame($autorizador->id, $historial->datos_nuevo['autorizado_por_id']);
        $this->assertSame('Cliente canceló', $historial->datos_nuevo['motivo']);
    }

    public function test_pin_incorrecto_no_cancela_ni_devuelve_stock(): void
    {
        [$mesero, $orden, $producto] = $this->escenario();
        $rolAutorizador = Role::create(['nombre' => 'Administrador']);
        $autorizador = User::factory()->create([
            'role_id' => $rolAutorizador->id,
            'pin' => Hash::make('8642'),
        ]);
        $producto->update(['stock' => 8]);
        OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $producto->id,
            'estacion_id' => $producto->estacion_id, 'cantidad' => 2, 'precio_unitario' => 20]);

        $this->withToken(JWTAuth::fromUser($mesero))->postJson("/api/servicio/ordenes/{$orden->id}/cancelar", [
            'motivo' => 'Cliente canceló',
            'autorizador_id' => $autorizador->id,
            'pin' => '1111',
        ])->assertUnauthorized()->assertJsonPath('message', 'PIN de autorización incorrecto.');

        $this->assertDatabaseHas('ordenes', ['id' => $orden->id, 'estado' => 'pendiente']);
        $this->assertEquals(8, $producto->fresh()->stock);
        $this->assertDatabaseMissing('historial_cambios_orden', ['orden_id' => $orden->id, 'tipo_cambio' => 'orden_cancelada']);
    }

    public function test_lista_solo_autorizadores_con_rol_permitido_y_pin(): void
    {
        [$mesero] = $this->escenario();
        $rolEncargado = Role::create(['nombre' => 'Encargado']);
        $rolCajero = Role::create(['nombre' => 'Cajero']);
        $permitido = User::factory()->create(['name' => 'Ana Encargada', 'role_id' => $rolEncargado->id, 'pin' => Hash::make('1234')]);
        User::factory()->create(['name' => 'Sin Pin', 'role_id' => $rolEncargado->id, 'pin' => null]);
        User::factory()->create(['name' => 'Caja Con Pin', 'role_id' => $rolCajero->id, 'pin' => Hash::make('1234')]);

        $this->withToken(JWTAuth::fromUser($mesero))->getJson('/api/servicio/autorizadores-cancelacion')
            ->assertOk()
            ->assertJsonCount(1, 'autorizadores')
            ->assertJsonPath('autorizadores.0.id', $permitido->id)
            ->assertJsonPath('autorizadores.0.nombre', 'Ana Encargada');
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
