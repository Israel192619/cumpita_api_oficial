<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Orden;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class PosResumenAutorTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_resumen_muestra_el_autor_del_pedido_y_no_el_mesero_asignado(): void
    {
        Event::fake();
        $cajero = User::factory()->create(['role_id' => Role::firstOrCreate(['nombre' => 'Cajero'])->id]);
        $rolMesero = Role::firstOrCreate(['nombre' => 'Mesero']);
        $sam = User::factory()->create(['name' => 'Sam', 'role_id' => $rolMesero->id]);
        $asignado = User::factory()->create(['name' => 'Otro mesero', 'role_id' => $rolMesero->id]);
        $cliente = Cliente::create(['nombre' => 'María López']);
        $orden = Orden::create([
            'user_id' => $sam->id, 'mesero_id' => $asignado->id, 'cliente_id' => $cliente->id,
            'numero_orden' => 1, 'tipo_orden' => 'to-go', 'fecha_orden' => now(),
            'subtotal' => 18, 'total' => 18, 'estado' => 'pendiente', 'estado_pago' => 'pendiente',
        ]);

        $this->withToken(JWTAuth::fromUser($cajero))
            ->getJson('/api/pos/ordenes-resumen')
            ->assertOk()
            ->assertJsonPath('ordenes.0.id', $orden->id)
            ->assertJsonPath('ordenes.0.creado_por_id', $sam->id)
            ->assertJsonPath('ordenes.0.creado_por_nombre', 'Sam')
            ->assertJsonPath('ordenes.0.cliente_nombre', 'María López');
    }
}
