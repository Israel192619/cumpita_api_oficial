<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\{Producto,Categoria,Role,User};
use Tymon\JWTAuth\Facades\JWTAuth;
class AjusteStockPreparadoTest extends TestCase {
 use RefreshDatabase;
 private function setupProduct(): Producto {
  $role=Role::create(['nombre'=>'Administrador']);
  $this->withToken(JWTAuth::fromUser(User::factory()->create(['role_id'=>$role->id])));
  return Producto::create(['nombre'=>'PESCADO','categoria_id'=>Categoria::create(['nombre'=>'Pescados'])->id,'precio'=>50,'maneja_stock'=>true,'stock'=>10,'stock_minimo'=>0,'maneja_stock_preparado'=>true,'stock_preparado'=>4,'stock_pendiente_preparar'=>2]);
 }
 public function test_correction_and_reversal_preserve_total_and_pending(): void {
  $p=$this->setupProduct();
  $id=$this->postJson('/api/ajustes-stock',['producto_id'=>$p->id,'campo_stock'=>'stock_preparado','tipo'=>'CORRECCION','cantidad'=>6,'stock_preparado_esperado'=>4])->assertCreated()->json('ajuste.id');
  $this->assertEquals(6,$p->fresh()->stock_preparado);$this->assertEquals(10,$p->fresh()->stock);$this->assertEquals(2,$p->fresh()->stock_pendiente_preparar);
  $this->getJson('/api/ajustes-stock')->assertOk()->assertJsonPath('ajustes.0.campo_stock','stock_preparado');
  $this->postJson('/api/ajustes-stock/'.$id.'/revertir')->assertOk();
  $this->assertEquals(4,$p->fresh()->stock_preparado);$this->assertEquals(10,$p->fresh()->stock);$this->assertEquals(2,$p->fresh()->stock_pendiente_preparar);
 }
 public function test_rejects_invalid_counts_and_total_below_prepared(): void {
  $p=$this->setupProduct();
  foreach([-1,11,1.5]as $quantity)$this->postJson('/api/ajustes-stock',['producto_id'=>$p->id,'campo_stock'=>'stock_preparado','tipo'=>'CORRECCION','cantidad'=>$quantity,'stock_preparado_esperado'=>4])->assertUnprocessable();
  $this->postJson('/api/ajustes-stock',['producto_id'=>$p->id,'campo_stock'=>'stock_preparado','tipo'=>'ENTRADA','cantidad'=>1])->assertUnprocessable();
  $this->postJson('/api/ajustes-stock',['producto_id'=>$p->id,'tipo'=>'CORRECCION','cantidad'=>3,'stock_esperado'=>10])->assertUnprocessable();
  $this->assertEquals(4,$p->fresh()->stock_preparado);$this->assertDatabaseCount('ajustes_stock',0);
  $this->postJson('/api/ajustes-stock',['producto_id'=>$p->id,'campo_stock'=>'stock_preparado','tipo'=>'CORRECCION','cantidad'=>0,'stock_preparado_esperado'=>4])->assertCreated();
 }
 public function test_prepared_reversal_rejects_count_exceeding_current_total(): void {
  $p=$this->setupProduct();
  $id=$this->postJson('/api/ajustes-stock',['producto_id'=>$p->id,'campo_stock'=>'stock_preparado','tipo'=>'CORRECCION','cantidad'=>0,'stock_preparado_esperado'=>4])->assertCreated()->json('ajuste.id');
  $p->update(['stock'=>2]);
  $this->postJson('/api/ajustes-stock/'.$id.'/revertir')->assertUnprocessable();
  $this->assertEquals(0,$p->fresh()->stock_preparado);
 }
 public function test_joint_adjustment_validates_final_values_and_records_both(): void {
  $p=$this->setupProduct();
  $this->postJson('/api/ajustes-stock',['producto_id'=>$p->id,'tipo'=>'CORRECCION','cantidad'=>3,'stock_esperado'=>10,'stock_preparado_final'=>2,'stock_preparado_esperado'=>4])->assertCreated();
  $this->assertEquals(3,$p->fresh()->stock);$this->assertEquals(2,$p->fresh()->stock_preparado);$this->assertEquals(2,$p->fresh()->stock_pendiente_preparar);
  $this->assertDatabaseHas('ajustes_stock',['campo_stock'=>'stock','stock_anterior'=>10,'stock_final'=>3]);
  $this->assertDatabaseHas('ajustes_stock',['campo_stock'=>'stock_preparado','stock_anterior'=>4,'stock_final'=>2]);
 }
 public function test_joint_invalid_or_stale_values_do_not_save_either_quantity(): void {
  $p=$this->setupProduct();
  $base=['producto_id'=>$p->id,'tipo'=>'CORRECCION','cantidad'=>3,'stock_esperado'=>10,'stock_preparado_esperado'=>4];
  $this->postJson('/api/ajustes-stock',[...$base,'stock_preparado_final'=>5])->assertUnprocessable();
  $this->postJson('/api/ajustes-stock',[...$base,'stock_preparado_final'=>2,'stock_preparado_esperado'=>3])
   ->assertConflict()->assertJsonPath('stock_actual',10)->assertJsonPath('stock_preparado_actual',4);
  $this->postJson('/api/ajustes-stock',[...$base,'stock_preparado_final'=>2,'stock_esperado'=>11])
   ->assertConflict()->assertJsonPath('stock_actual',10)->assertJsonPath('stock_preparado_actual',4);
  $this->assertEquals(10,$p->fresh()->stock);$this->assertEquals(4,$p->fresh()->stock_preparado);$this->assertDatabaseCount('ajustes_stock',0);
 }
 public function test_joint_entry_can_raise_total_and_prepared_together(): void {
  $p=$this->setupProduct();
  $this->postJson('/api/ajustes-stock',['producto_id'=>$p->id,'tipo'=>'ENTRADA','cantidad'=>5,'stock_preparado_final'=>12,'stock_preparado_esperado'=>4])->assertCreated();
  $this->assertEquals(15,$p->fresh()->stock);$this->assertEquals(12,$p->fresh()->stock_preparado);
 }
}
