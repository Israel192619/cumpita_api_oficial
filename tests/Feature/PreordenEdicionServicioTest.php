<?php
namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Event, Queue};
use App\Models\{Orden, OrdenDetalle, Producto, Categoria, Cliente, Role, User};
use Tymon\JWTAuth\Facades\JWTAuth;

class PreordenEdicionServicioTest extends TestCase
{
    use RefreshDatabase;

    private function escenario(array $extra = []): array
    {
        Event::fake(); Queue::fake();
        $rol = Role::create(['nombre' => 'Mesero']);
        $creador = User::factory()->create(['role_id' => $rol->id]);
        $mesero = User::factory()->create(['role_id' => $rol->id]);
        $cliente = Cliente::create(['nombre' => 'Cliente preorden']);
        $producto = Producto::create(['nombre' => 'Pescado', 'categoria_id' => Categoria::create(['nombre' => 'Pescados'])->id,
            'precio' => 50, 'maneja_stock' => true, 'stock' => 10, 'activo' => true]);
        $orden = Orden::create(array_merge(['user_id' => $creador->id, 'mesero_id' => $creador->id,
            'cliente_id' => $cliente->id, 'numero_orden' => 20, 'tipo_orden' => 'to-go', 'tipo_flujo' => 'preorden',
            'estado_preorden' => 'programada', 'fecha_programada' => now()->addHours(2), 'estado' => 'pendiente',
            'estado_pago' => 'pendiente', 'subtotal' => 50, 'total' => 50], $extra));
        OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $producto->id, 'cantidad' => 1, 'precio_unitario' => 50,
            'estado_cocina' => 'pendiente', 'destino_entrega' => 'llevar']);
        return [$mesero, $orden->fresh(), $producto];
    }

    public function test_mesero_edita_preorden_del_equipo_desde_servicio_y_luego_confirma_llegada(): void
    {
        [$mesero, $orden, $producto] = $this->escenario();
        $this->withToken(JWTAuth::fromUser($mesero))->withHeader('X-Service-Request', '1');
        $this->getJson('/api/ordenes/'.$orden->id)->assertOk();
        $this->putJson('/api/ordenes/'.$orden->id, ['expected_version' => $orden->version, 'observaciones' => 'Sin sal'])
            ->assertOk();
        $this->assertSame('Sin sal', $orden->fresh()->observaciones);
        $this->assertSame('programada', $orden->fresh()->estado_preorden);
        $this->assertEquals(10, $producto->fresh()->stock);
        $this->assertDatabaseCount('ordenes', 1);
        $this->postJson('/api/servicio/preordenes/'.$orden->id.'/activar')->assertOk();
        $this->assertSame('activada', $orden->fresh()->estado_preorden);
    }

    public function test_sin_flujo_servicio_no_permite_editar_la_preorden_de_otro_usuario(): void
    {
        [$mesero, $orden] = $this->escenario();
        $this->withToken(JWTAuth::fromUser($mesero))->getJson('/api/ordenes/'.$orden->id)->assertForbidden();
        $this->putJson('/api/ordenes/'.$orden->id, ['expected_version' => $orden->version, 'observaciones' => 'No guardar'])->assertForbidden();
    }

    public function test_preserva_control_de_version_y_bloqueos_de_otras_ordenes(): void
    {
        [$mesero, $orden] = $this->escenario();
        $this->withToken(JWTAuth::fromUser($mesero))->withHeader('X-Service-Request', '1');
        $this->putJson('/api/ordenes/'.$orden->id, ['expected_version' => $orden->version + 1, 'observaciones' => 'No guardar'])->assertStatus(409);
        foreach (['entregado', 'cancelado'] as $estado) {
            $orden->update(['estado' => $estado]);
            $this->getJson('/api/ordenes/'.$orden->id)->assertForbidden();
        }
        $orden->update(['estado' => 'pendiente', 'tipo_flujo' => 'normal', 'estado_preorden' => null, 'mesero_id' => null]);
        $this->getJson('/api/ordenes/'.$orden->id)->assertForbidden();
    }
}
