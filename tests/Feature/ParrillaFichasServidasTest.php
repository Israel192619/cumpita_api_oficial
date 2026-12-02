<?php
namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Event, Queue};
use App\Models\{Orden, OrdenDetalle, Categoria, Producto, EstacionTrabajo, Role, User};
use Tymon\JWTAuth\Facades\JWTAuth;

class ParrillaFichasServidasTest extends TestCase
{
    use RefreshDatabase;

    public function test_parrilla_conserva_servidos_hasta_que_mesero_entrega_ficha_completa(): void
    {
        Event::fake(); Queue::fake();
        $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
        $mesero = User::factory()->create(['role_id' => Role::create(['nombre' => 'Mesero'])->id]);
        $parrilla = EstacionTrabajo::create(['codigo' => 'PARRILLA', 'nombre' => 'Parrilla', 'activa' => true, 'orden' => 2]);
        $producto = Producto::create(['nombre' => 'Pacú', 'categoria_id' => Categoria::create(['nombre' => 'Pescados'])->id,
            'estacion_id' => $parrilla->id, 'precio' => 50, 'activo' => true, 'maneja_stock' => false]);
        $orden = Orden::create(['user_id' => $admin->id, 'mesero_id' => $mesero->id, 'numero_orden' => 18,
            'tipo_orden' => 'to-go', 'tipo_flujo' => 'normal', 'estado' => 'listo', 'estado_pago' => 'pendiente', 'subtotal' => 50, 'total' => 50]);
        $detalle = OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $producto->id, 'cantidad' => 1,
            'precio_unitario' => 50, 'estacion_id' => $parrilla->id, 'estado_cocina' => 'servido', 'destino_entrega' => 'llevar']);
        $detalle->estadosEstacion()->create(['estacion_id' => $parrilla->id, 'estado' => 'servido', 'fecha_servido' => now()]);
        $url = '/api/kds/pedidos?estacion=PARRILLA&fecha='.now()->toDateString();
        $this->withToken(JWTAuth::fromUser($admin))->getJson($url)->assertOk()->assertJsonCount(1, 'ordenes')
            ->assertJsonPath('ordenes.0.detalles.0.estado_cocina', 'servido')->assertJsonPath('ordenes.0.mesero.id', $mesero->id);
        $this->withToken(JWTAuth::fromUser($mesero))->postJson('/api/servicio/fichas/'.$orden->id.'/entregar', ['destino_entrega' => 'llevar'])->assertOk();
        $this->assertSame('entregado', $orden->fresh()->estado);
        $this->withToken(JWTAuth::fromUser($admin))->getJson($url)->assertOk()->assertJsonCount(0, 'ordenes');
        $this->getJson($url.'&orden_ids[]='.$orden->id)->assertOk()->assertJsonCount(0, 'ordenes');
    }
}
