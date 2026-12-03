<?php

namespace Tests\Feature;

use App\Models\{Categoria, Modificador, ModificadorOpcion, Producto, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class AjusteStockCorreccionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['nombre' => 'Administrador']);
        $this->withToken(JWTAuth::fromUser(User::factory()->create(['role_id' => $role->id])));
    }

    public function test_protege_el_stock_del_producto_si_hubo_una_venta_y_acepta_el_conteo_revisado(): void
    {
        $producto = Producto::create([
            'categoria_id' => Categoria::create(['nombre' => 'Bebidas'])->id,
            'nombre' => 'Bebida', 'precio' => 10, 'activo' => true, 'maneja_stock' => true, 'stock' => 12,
        ]);
        $conteo = ['producto_id' => $producto->id, 'tipo' => 'CORRECCION', 'cantidad' => 10];

        $this->postJson('/api/ajustes-stock', $conteo)->assertUnprocessable();
        $producto->decrement('stock');
        $this->postJson('/api/ajustes-stock', [...$conteo, 'stock_esperado' => 12])
            ->assertConflict()->assertJsonPath('stock_actual', 11)->assertJsonPath('stock_preparado_actual', null);

        $this->assertSame(11, $producto->fresh()->stock);
        $this->assertDatabaseCount('ajustes_stock', 0);

        $this->postJson('/api/ajustes-stock', [...$conteo, 'stock_esperado' => 11, 'cantidad' => 9])
            ->assertCreated()->assertJsonPath('ajuste.stock_anterior', 11)->assertJsonPath('ajuste.stock_final', 9);
        $this->assertSame(9, $producto->fresh()->stock);
    }

    public function test_una_devolucion_en_una_opcion_invalida_el_conteo_pero_no_impide_sumar_una_entrada(): void
    {
        $grupo = Modificador::create(['nombre' => 'Sabores', 'tipo' => 'unico', 'activo' => true]);
        $opcion = ModificadorOpcion::create([
            'modificador_id' => $grupo->id, 'nombre' => 'Naranja', 'precio_extra' => 0,
            'activo' => true, 'maneja_stock' => true, 'stock' => 5,
        ]);
        $opcion->increment('stock');

        $this->postJson('/api/ajustes-stock', [
            'modificador_opcion_id' => $opcion->id, 'tipo' => 'CORRECCION', 'cantidad' => 3, 'stock_esperado' => 5,
        ])->assertConflict()->assertJsonPath('stock_actual', 6);
        $this->assertSame(6, $opcion->fresh()->stock);
        $this->assertDatabaseCount('ajustes_stock', 0);

        $this->postJson('/api/ajustes-stock', [
            'modificador_opcion_id' => $opcion->id, 'tipo' => 'ENTRADA', 'cantidad' => 2,
        ])->assertCreated()->assertJsonPath('ajuste.stock_final', 8);
        $this->assertSame(8, $opcion->fresh()->stock);
    }
}
