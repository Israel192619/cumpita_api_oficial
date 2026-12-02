<?php

namespace Tests\Feature;

use App\Models\{Producto, Categoria, User, Role, AjusteStock};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ProductoImportTest extends TestCase
{
    use RefreshDatabase;
    private function loginAdmin(): void
    {
        $role = Role::firstOrCreate(['nombre' => 'Administrador']);
        $this->withToken(JWTAuth::fromUser(User::factory()->create(['role_id' => $role->id])));
    }
    private function product(array $extra = []): Producto
    {
        return Producto::create(['nombre' => 'COCA', 'sku' => 'BEB-001', 'categoria_id' => Categoria::firstOrCreate(['nombre' => 'Bebidas'])->id, 'precio' => 4, 'maneja_stock' => true, 'stock' => 48, 'stock_minimo' => 2, ...$extra]);
    }
    private function preview(array $rows, string $mode = 'productos')
    {
        return $this->postJson('/api/productos-excel/preview', ['modo' => $mode, 'filas' => $rows]);
    }
    public function test_preview_does_not_write_and_confirm_only_changes_prices_once(): void
    {
        $this->loginAdmin(); $p = $this->product();
        $response = $this->preview([['id' => $p->id, 'sku' => $p->sku, 'nombre' => 'IGNORAR', 'precio' => '5,50', 'stock' => 0]], 'precios')->assertOk();
        $this->assertEquals(4, $p->fresh()->precio);
        $token = $response->json('token');
        $this->postJson('/api/productos-excel/confirmar', compact('token'))->assertOk();
        $this->assertEquals('5.50', $p->fresh()->precio); $this->assertEquals('COCA', $p->fresh()->nombre); $this->assertEquals(48, $p->fresh()->stock);
        $this->postJson('/api/productos-excel/confirmar', compact('token'))->assertStatus(409);
    }
    public function test_creates_product_and_initial_stock_audit(): void
    {
        $this->loginAdmin(); $category = Categoria::create(['nombre' => 'Bebidas']);
        $token = $this->preview([['sku' => '0001', 'nombre' => 'JUGO', 'categoria_id' => $category->id, 'precio' => '5', 'maneja_stock' => 'SI', 'stock' => 12]])->assertOk()->json('token');
        $this->assertDatabaseCount('productos', 0);
        $this->postJson('/api/productos-excel/confirmar', compact('token'))->assertOk();
        $this->assertDatabaseHas('productos', ['sku' => '0001', 'stock' => 12]);
        $this->assertDatabaseHas('ajustes_stock', ['tipo' => 'ENTRADA', 'stock_anterior' => 0, 'stock_final' => 12]);
    }
    public function test_rejects_invalid_rows_as_whole_batch(): void
    {
        $this->loginAdmin(); $p = $this->product();
        foreach (['-1', '1.234', '1e3', '1,000.00', '=2+2'] as $price) {
            $this->preview([['id' => $p->id, 'precio' => '5'], ['sku' => 'BAD', 'nombre' => 'X', 'precio' => $price]], 'precios')->assertUnprocessable();
            $this->assertEquals(4, $p->fresh()->precio);
        }
        $this->preview([['id' => $p->id, 'precio' => 5], ['sku' => $p->sku, 'precio' => 6]], 'precios')->assertUnprocessable();
        $this->preview([['id' => $p->id, 'sku' => 'OTHER', 'precio' => 5]], 'precios')->assertUnprocessable();
    }
    public function test_detects_concurrent_sale_and_rolls_back_entire_batch(): void
    {
        $this->loginAdmin(); $p = $this->product(); $p2 = $this->product(['sku' => 'BEB-002']);
        $token = $this->preview([['id' => $p->id, 'precio' => 6], ['id' => $p2->id, 'precio' => 7]], 'precios')->assertOk()->json('token');
        $p2->update(['stock' => 47]);
        $this->postJson('/api/productos-excel/confirmar', compact('token'))->assertStatus(409);
        $this->assertEquals(4, $p->fresh()->precio); $this->assertEquals(4, $p2->fresh()->precio);
    }
    public function test_existing_stock_and_relations_are_preserved_and_blank_fields_do_not_clear(): void
    {
        $this->loginAdmin(); $p = $this->product(['descripcion' => 'ORIGINAL', 'imagen' => 'productos/a.jpg']);
        $token = $this->preview([['id' => $p->id, 'nombre' => 'NUEVO', 'descripcion' => '', 'stock' => 1]])->assertOk()->json('token');
        $this->postJson('/api/productos-excel/confirmar', compact('token'))->assertOk();
        $this->assertEquals(48, $p->fresh()->stock); $this->assertEquals('ORIGINAL', $p->fresh()->descripcion); $this->assertEquals('productos/a.jpg', $p->fresh()->imagen);
        $this->assertDatabaseCount('ajustes_stock', 0);
        $this->preview([['id' => $p->id, 'maneja_stock' => 'NO']])->assertUnprocessable();
    }
    public function test_rejects_stale_export_and_invalid_category(): void
    {
        $this->loginAdmin(); $p = $this->product();
        $this->preview([['id' => $p->id, 'updated_at' => '2000-01-01', 'precio' => 5]])->assertUnprocessable();
        Categoria::create(['nombre' => 'Hija', 'parent_id' => $p->categoria_id]);
        $this->preview([['id' => $p->id, 'categoria_id' => $p->categoria_id]])->assertUnprocessable();
    }
    public function test_attached_images_are_uploaded_only_on_confirmation(): void
    {
        Storage::fake('local'); Storage::fake('public');
        $this->loginAdmin(); $p = $this->product();
        // Actual PNG bytes; GD extension is not required.
        $photo = UploadedFile::fake()->createWithContent('coca.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aE1cAAAAASUVORK5CYII='));
        $token = $this->post('/api/productos-excel/preview', ['modo' => 'productos', 'filas' => json_encode([['id' => $p->id, 'imagen_archivo' => 'coca.png']]), 'imagenes' => [$photo]])->assertOk()->json('token');
        $this->assertNull($p->fresh()->imagen);
        $this->postJson('/api/productos-excel/confirmar', compact('token'))->assertOk();
        Storage::disk('public')->assertExists($p->fresh()->imagen);
    }
    public function test_non_admin_cannot_import_or_export(): void
    {
        $role = Role::create(['nombre' => 'Mesero']);
        $this->withToken(JWTAuth::fromUser(User::factory()->create(['role_id' => $role->id])));
        $this->getJson('/api/productos-excel/catalogo')->assertForbidden();
        $this->preview([['id' => 1, 'precio' => 2]])->assertForbidden();
        $this->postJson('/api/productos-excel/confirmar', ['token' => (string) \Illuminate\Support\Str::uuid()])->assertForbidden();
    }
    public function test_new_product_without_stock_and_malformed_cell_types(): void
    {
        $this->loginAdmin(); $category = Categoria::create(['nombre' => 'Platos']);
        $token = $this->preview([['sku' => 'PL-1', 'nombre' => 'POLLO', 'categoria_id' => $category->id, 'precio' => 17]])->assertOk()->json('token');
        $this->postJson('/api/productos-excel/confirmar', compact('token'))->assertOk();
        $this->assertDatabaseHas('productos', ['sku' => 'PL-1', 'maneja_stock' => false]);
        $this->preview([['sku' => ['array-malformado'], 'precio' => 1]])->assertUnprocessable();
        $this->preview([['sku' => 'PL-1', 'desconocido' => 'valor']])->assertUnprocessable();
    }
}
