<?php

namespace Tests\Feature;

use App\Events\StockActualizadoEvent;
use App\Events\StockPreparadoActualizadoEvent;
use App\Models\Categoria;
use App\Models\Modificador;
use App\Models\ModificadorOpcion;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class AjusteStockMasivoTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_lote_aplica_un_tipo_a_productos_y_opciones_y_conserva_el_historial(): void
    {
        Event::fake([StockActualizadoEvent::class]);
        $admin = $this->usuario('Administrador');
        $producto = $this->producto('Bebida');
        $grupo = Modificador::create(['nombre' => 'Sabores', 'tipo' => 'unico', 'activo' => true]);
        $opcion = ModificadorOpcion::create([
            'modificador_id' => $grupo->id, 'nombre' => 'Naranja', 'precio_extra' => 0,
            'activo' => true, 'maneja_stock' => true, 'stock' => 4,
        ]);
        $this->withToken(JWTAuth::fromUser($admin));

        foreach ([['ENTRADA', 3, 10, 4, 13, 7], ['SALIDA', 1, 13, 7, 12, 6], ['CORRECCION', 0, 12, 6, 0, 0]] as
            [$tipo, $cantidad, $stockProducto, $stockOpcion, $finalProducto, $finalOpcion]) {
            $this->postJson('/api/ajustes-stock/masivo', [
                'tipo' => $tipo, 'motivo' => 'Inventario semanal',
                'items' => [
                    $this->fila($producto, $cantidad, $stockProducto),
                    ['elemento' => 'opcion', 'id' => $opcion->id, 'cantidad' => $cantidad, 'stock_esperado' => $stockOpcion],
                ],
            ])->assertCreated()->assertJsonPath('ajustados', 2);
            $this->assertSame($finalProducto, $producto->fresh()->stock);
            $this->assertSame($finalOpcion, $opcion->fresh()->stock);
        }

        $this->assertDatabaseCount('ajustes_stock', 6);
        $this->assertDatabaseHas('ajustes_stock', [
            'producto_id' => $producto->id, 'stock_anterior' => 12, 'stock_final' => 0,
            'usuario_id' => $admin->id, 'motivo' => 'Inventario semanal',
        ]);
        Event::assertDispatchedTimes(StockActualizadoEvent::class, 6);
    }

    public function test_revierte_todo_el_lote_si_una_fila_es_obsoleta_o_dejaria_stock_invalido(): void
    {
        Event::fake([StockActualizadoEvent::class]);
        $this->withToken(JWTAuth::fromUser($this->usuario('Administrador')));
        $bebida = $this->producto('Bebida');
        $pescado = $this->producto('Pescado', ['maneja_stock_preparado' => true, 'stock_preparado' => 3]);
        foreach ([[7, 9, 409], [8, 10, 422], [11, 10, 422]] as [$cantidad, $esperado, $codigo]) {
            $this->postJson('/api/ajustes-stock/masivo', [
                'tipo' => 'SALIDA',
                'items' => [$this->fila($bebida, 1, 10), $this->fila($pescado, $cantidad, $esperado)],
            ])->assertStatus($codigo);
            $this->assertSame(10, $bebida->fresh()->stock);
            $this->assertSame(10, $pescado->fresh()->stock);
            $this->assertDatabaseCount('ajustes_stock', 0);
        }
        Event::assertNotDispatched(StockActualizadoEvent::class);
    }

    public function test_el_lote_es_administrativo_y_rechaza_filas_repetidas(): void
    {
        $producto = $this->producto('Bebida');
        $fila = $this->fila($producto, 1, 10);
        $this->withToken(JWTAuth::fromUser($this->usuario('Cajero')))
            ->postJson('/api/ajustes-stock/masivo', ['tipo' => 'ENTRADA', 'items' => [$fila]])
            ->assertForbidden();
        $this->withToken(JWTAuth::fromUser($this->usuario('Administrador')))
            ->postJson('/api/ajustes-stock/masivo', ['tipo' => 'ENTRADA', 'items' => [$fila, $fila]])
            ->assertUnprocessable();
        $this->assertSame(10, $producto->fresh()->stock);
    }

    public function test_ajusta_total_y_cortados_en_conjunto_o_por_separado(): void
    {
        Event::fake([StockActualizadoEvent::class, StockPreparadoActualizadoEvent::class]);
        $this->withToken(JWTAuth::fromUser($this->usuario('Administrador')));
        $pescado = $this->producto('Pescado', ['maneja_stock_preparado' => true, 'stock_preparado' => 3]);
        $fila = ['elemento' => 'producto', 'id' => $pescado->id, 'stock_esperado' => 10];

        $this->postJson('/api/ajustes-stock/masivo', [
            'tipo' => 'CORRECCION',
            'items' => [$fila + ['cantidad' => 2, 'cantidad_preparada' => 1, 'stock_preparado_esperado' => 3]],
        ])->assertCreated()->assertJsonPath('ajustados', 2);
        $this->assertSame(2, $pescado->fresh()->stock);
        $this->assertSame(1, $pescado->fresh()->stock_preparado);

        $fila['stock_esperado'] = 2;
        $this->postJson('/api/ajustes-stock/masivo', [
            'tipo' => 'SALIDA', 'items' => [$fila + ['cantidad_preparada' => 1, 'stock_preparado_esperado' => 3]],
        ])->assertConflict();
        $this->postJson('/api/ajustes-stock/masivo', [
            'tipo' => 'SALIDA', 'items' => [$fila + ['cantidad_preparada' => 1]],
        ])->assertUnprocessable();
        $this->postJson('/api/ajustes-stock/masivo', [
            'tipo' => 'ENTRADA', 'items' => [$fila + ['cantidad_preparada' => 2, 'stock_preparado_esperado' => 1]],
        ])->assertUnprocessable();
        $this->postJson('/api/ajustes-stock/masivo', [
            'tipo' => 'SALIDA', 'items' => [$fila + ['cantidad_preparada' => 1, 'stock_preparado_esperado' => 1]],
        ])->assertCreated()->assertJsonPath('ajustados', 1);

        $this->assertSame(2, $pescado->fresh()->stock);
        $this->assertSame(0, $pescado->fresh()->stock_preparado);
        $this->assertDatabaseCount('ajustes_stock', 3);
        $this->assertDatabaseHas('ajustes_stock', [
            'producto_id' => $pescado->id, 'campo_stock' => 'stock_preparado', 'stock_anterior' => 1, 'stock_final' => 0,
        ]);
        Event::assertDispatchedTimes(StockActualizadoEvent::class, 1);
        Event::assertDispatchedTimes(StockPreparadoActualizadoEvent::class, 2);
    }

    private function producto(string $nombre, array $extra = []): Producto
    {
        return Producto::create([
            'categoria_id' => Categoria::firstOrCreate(['nombre' => 'Inventario'])->id,
            'nombre' => $nombre, 'precio' => 1, 'activo' => true, 'maneja_stock' => true, 'stock' => 10,
            ...$extra,
        ]);
    }

    private function usuario(string $rol): User
    {
        return User::factory()->create(['role_id' => Role::firstOrCreate(['nombre' => $rol])->id]);
    }

    private function fila(Producto $producto, int $cantidad, int $esperado): array
    {
        return ['elemento' => 'producto', 'id' => $producto->id, 'cantidad' => $cantidad, 'stock_esperado' => $esperado];
    }
}
