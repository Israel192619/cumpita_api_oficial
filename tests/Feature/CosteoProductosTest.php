<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\ClienteProductoDescuento;
use App\Models\EstacionTrabajo;
use App\Models\Modificador;
use App\Models\ModificadorOpcion;
use App\Models\Orden;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class CosteoProductosTest extends TestCase
{
    use RefreshDatabase;

    public function test_compra_recalcula_solo_las_ventas_nuevas_y_el_reintento_no_duplica_stock(): void
    {
        [$admin, $cajero, $cliente, $producto] = $this->escenario();
        $url = '/api/costos-productos/'.$producto->id;
        $this->withToken(JWTAuth::fromUser($cajero))->getJson($url)->assertForbidden();
        $sinCosto = $this->vender($cajero, $cliente, $producto);
        $this->assertNull($sinCosto->detalles()->first()->costo_unitario);

        $this->withToken(JWTAuth::fromUser($admin))->putJson($url, ['metodo' => 'promedio', 'costo_unitario' => 5])->assertOk();
        $primera = $this->vender($cajero, $cliente, $producto);
        $this->assertSame('5.0000', $primera->detalles()->first()->costo_unitario);
        $compra = ['operacion_id' => (string) Str::uuid(), 'cantidad' => 6, 'costo_unitario' => 6];
        $this->withToken(JWTAuth::fromUser($admin))->postJson($url.'/compras', $compra)->assertOk()->assertJsonPath('costo_unitario', '5.6000');
        $this->postJson($url.'/compras', $compra)->assertOk()->assertJsonPath('stock', 10);
        $this->postJson($url.'/compras', [...$compra, 'cantidad' => 7])->assertConflict();
        $this->assertDatabaseCount('ajustes_stock', 1);

        $segunda = $this->vender($cajero, $cliente, $producto);
        $this->assertSame('5.6000', $segunda->detalles()->first()->costo_unitario);
        $detalle = $primera->detalles()->first();
        $this->putJson('/api/ordenes/'.$primera->id, ['expected_version' => $primera->version, 'items' => [[
            'orden_detalle_id' => $detalle->id, 'producto_id' => $producto->id, 'cantidad' => 1, 'precio_unitario' => 10, 'nota' => 'SIN HIELO',
        ]]])->assertOk();
        $this->assertSame('5.0000', $detalle->fresh()->costo_unitario);
        $fecha = now()->toDateString();
        $this->withToken(JWTAuth::fromUser($admin))->getJson("/api/reportes/rentabilidad?desde=$fecha&hasta=$fecha")
            ->assertOk()->assertJsonPath('resumen.unidades_vendidas', 3)->assertJsonPath('resumen.unidades_sin_costo', 1)
            ->assertJsonPath('resumen.total_generado', 30)->assertJsonPath('resumen.venta_con_costo', 20)
            ->assertJsonPath('resumen.costo', 10.6)->assertJsonPath('resumen.ganancia', 9.4)->assertJsonPath('resumen.margen', 47);
    }

    public function test_receta_captura_el_costo_por_porcion_y_considera_descuento_y_cancelacion(): void
    {
        [$admin, $cajero, $cliente, $producto] = $this->escenario();
        $producto->update(['precio' => 60]);
        $this->withToken(JWTAuth::fromUser($admin))->putJson('/api/costos-productos/'.$producto->id, ['metodo' => 'receta', 'receta' => [
            ['nombre' => 'Pescado', 'costo' => 300, 'porciones' => 8], ['nombre' => 'Guarnición', 'costo' => 20, 'porciones' => 8],
        ]])->assertOk()->assertJsonPath('costo_unitario', '40.0000');
        ClienteProductoDescuento::create(['cliente_id' => $cliente->id, 'producto_id' => $producto->id, 'tipo' => 'monto', 'valor' => 5, 'activo' => true]);
        $orden = $this->vender($cajero, $cliente, $producto);
        $cancelada = $this->vender($cajero, $cliente, $producto);
        $cancelada->update(['estado' => 'cancelado']);

        $this->assertSame('40.0000', $orden->detalles()->first()->costo_unitario);
        $fecha = now()->toDateString();
        $this->withToken(JWTAuth::fromUser($admin))->getJson("/api/reportes/rentabilidad?desde=$fecha&hasta=$fecha")
            ->assertOk()->assertJsonPath('resumen.unidades_vendidas', 1)->assertJsonPath('resumen.total_generado', 55)
            ->assertJsonPath('resumen.ganancia', 15)->assertJsonPath('resumen.margen', 27.27);
    }

    public function test_compra_por_sabor_aumenta_el_inventario_general_y_captura_el_costo_una_vez(): void
    {
        [$admin, $cajero, $cliente, $producto] = $this->escenario();
        $grupo = Modificador::create(['nombre' => 'Sabor', 'tipo' => 'unico', 'activo' => true]);
        $opcion = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Durazno', 'precio_extra' => 0, 'activo' => true, 'maneja_stock' => true, 'stock' => 4]);
        $producto->opciones()->attach($opcion->id);
        $url = '/api/costos-productos/'.$producto->id;
        $this->withToken(JWTAuth::fromUser($admin))->putJson($url, ['metodo' => 'opciones'])->assertOk();
        $this->putJson($url.'/opciones/'.$opcion->id, ['costo_unitario' => 5])->assertOk();
        $this->postJson($url.'/compras', ['operacion_id' => (string) Str::uuid(), 'opcion_id' => $opcion->id,
            'cantidad' => 6, 'costo_unitario' => 6])->assertOk()->assertJsonPath('stock', 12)->assertJsonPath('opciones.0.stock', 10);
        $orden = $this->vender($cajero, $cliente, $producto, [['modificador_opcion_id' => $opcion->id, 'precio_extra' => 0]]);
        $this->assertSame('5.6000', $orden->detalles()->first()->costo_unitario);
        $this->assertSame(11, $producto->fresh()->stock);
        $this->assertSame(9, $opcion->fresh()->stock);

        $otroSabor = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Manzana', 'precio_extra' => 0, 'activo' => true, 'maneja_stock' => true, 'stock' => 3]);
        $producto->opciones()->attach($otroSabor->id);
        $this->withToken(JWTAuth::fromUser($admin))->putJson($url.'/opciones/'.$otroSabor->id, ['costo_unitario' => 8])->assertOk();
        $this->postJson($url.'/compras', ['operacion_id' => (string) Str::uuid(), 'opcion_id' => $opcion->id, 'cantidad' => 1, 'costo_unitario' => 10])->assertOk();
        $detalle = $orden->detalles()->first();
        $this->withToken(JWTAuth::fromUser($cajero))->putJson('/api/ordenes/'.$orden->id, ['expected_version' => $orden->version, 'items' => [[
            'orden_detalle_id' => $detalle->id, 'producto_id' => $producto->id, 'cantidad' => 1, 'precio_unitario' => 10,
            'modificadores' => [['modificador_opcion_id' => $otroSabor->id, 'precio_extra' => 0]],
        ]]])->assertOk();
        $this->assertSame('8.0000', $detalle->fresh()->costo_unitario);
        $this->assertSame('6.0000', $opcion->fresh()->costo_unitario);
        $this->assertSame(11, $opcion->fresh()->stock);
        $this->assertSame(2, $otroSabor->fresh()->stock);
        $this->assertSame(12, $producto->fresh()->stock);
    }

    private function escenario(): array
    {
        Event::fake();
        $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
        $cajero = User::factory()->create(['role_id' => Role::create(['nombre' => 'Cajero'])->id]);
        $cliente = Cliente::create(['nombre' => 'Cliente de prueba']);
        $categoria = Categoria::create(['nombre' => 'Pruebas']);
        $estacion = EstacionTrabajo::create(['nombre' => 'Cocina', 'codigo' => 'COCINA', 'activa' => true, 'orden' => 1]);
        $producto = Producto::create(['categoria_id' => $categoria->id, 'estacion_id' => $estacion->id,
            'nombre' => 'Producto de prueba', 'precio' => 10, 'activo' => true, 'maneja_stock' => true, 'stock' => 6]);
        return [$admin, $cajero, $cliente, $producto];
    }

    private function vender(User $cajero, Cliente $cliente, Producto $producto, array $opciones = []): Orden
    {
        $respuesta = $this->withToken(JWTAuth::fromUser($cajero))->postJson('/api/ordenes', [
            'cliente_id' => $cliente->id, 'tipo_orden' => 'dine-in', 'subtotal' => (float) $producto->precio,
            'total' => (float) $producto->precio, 'items' => [['producto_id' => $producto->id,
                'cantidad' => 1, 'precio_unitario' => (float) $producto->precio, 'modificadores' => $opciones]],
        ])->assertCreated()->assertJsonMissingPath('orden.detalles.0.costo_unitario');
        return Orden::findOrFail($respuesta->json('orden.id'));
    }
}
