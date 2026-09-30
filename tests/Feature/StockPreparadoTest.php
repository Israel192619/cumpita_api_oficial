<?php

namespace Tests\Feature;

use App\Events\StockPreparadoActualizadoEvent;
use App\Models\Categoria;
use App\Models\EstacionTrabajo;
use App\Models\Producto;
use App\Services\StockPreparadoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class StockPreparadoTest extends TestCase
{
    use RefreshDatabase;

    public function test_ventas_generan_pendiente_y_los_cortes_lo_cubren_antes_de_crear_reserva(): void
    {
        Event::fake([StockPreparadoActualizadoEvent::class]);
        $categoria = Categoria::create(['nombre' => 'Pescados']);
        $parrilla = EstacionTrabajo::create(['codigo' => 'PARRILLA', 'nombre' => 'Parrilla', 'activa' => true, 'orden' => 1]);
        $producto = Producto::create([
            'categoria_id' => $categoria->id, 'estacion_id' => $parrilla->id,
            'nombre' => 'Pescado grande', 'precio' => 50, 'activo' => true,
            'maneja_stock' => true, 'stock' => 20, 'stock_minimo' => 2,
            'maneja_stock_preparado' => true, 'stock_preparado' => 2,
        ]);
        $servicio = app(StockPreparadoService::class);

        $servicio->ajustarPorVenta($producto, 5);
        $this->assertDatabaseHas('productos', [
            'id' => $producto->id, 'stock_preparado' => 0, 'stock_pendiente_preparar' => 3,
        ]);

        $servicio->registrarPreparados($producto, 5);
        $this->assertDatabaseHas('productos', [
            'id' => $producto->id, 'stock_preparado' => 2, 'stock_pendiente_preparar' => 0,
        ]);
        Event::assertDispatched(StockPreparadoActualizadoEvent::class);
    }

    public function test_devolver_una_venta_reduce_primero_el_pendiente_de_corte(): void
    {
        $categoria = Categoria::create(['nombre' => 'Pescados']);
        $parrilla = EstacionTrabajo::create(['codigo' => 'PARRILLA', 'nombre' => 'Parrilla', 'activa' => true, 'orden' => 1]);
        $producto = Producto::create([
            'categoria_id' => $categoria->id, 'estacion_id' => $parrilla->id,
            'nombre' => 'Pescado', 'precio' => 50, 'activo' => true,
            'maneja_stock' => true, 'stock' => 20, 'stock_minimo' => 2,
            'maneja_stock_preparado' => true, 'stock_preparado' => 0,
            'stock_pendiente_preparar' => 4,
        ]);

        app(StockPreparadoService::class)->ajustarPorVenta($producto, -3);

        $this->assertDatabaseHas('productos', [
            'id' => $producto->id, 'stock_preparado' => 0, 'stock_pendiente_preparar' => 1,
        ]);
    }
}
