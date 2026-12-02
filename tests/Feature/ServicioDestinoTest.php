<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use App\Models\{Orden,OrdenDetalle,Producto,Categoria,Role,User};
use Tymon\JWTAuth\Facades\JWTAuth;
class ServicioDestinoTest extends TestCase {
 use RefreshDatabase;
 private function pedido(): array {
  Event::fake();
  $role=Role::create(['nombre'=>'Mesero']);$user=User::factory()->create(['role_id'=>$role->id]);$this->withToken(JWTAuth::fromUser($user));
  $p=Producto::create(['nombre'=>'Pollo','categoria_id'=>Categoria::create(['nombre'=>'Pollos'])->id,'precio'=>28,'maneja_stock'=>true,'stock'=>10]);
  $o=Orden::create(['user_id'=>$user->id,'mesero_id'=>$user->id,'numero_orden'=>1,'tipo_orden'=>'dine-in','subtotal'=>56,'total'=>56,'estado'=>'preparando','estado_pago'=>'pendiente']);
  $d=OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$p->id,'cantidad'=>2,'precio_unitario'=>28,'destino_entrega'=>'mesa','estado_cocina'=>'en_preparacion']);
  return [$o,$d,$p,$user];
 }
 public function test_change_preserves_products_prices_stock_and_preparation(): void {
  [$o,$d,$p]=$this->pedido();$actual='mesa';
  foreach(['llevar'=>'to-go','delivery'=>'delivery','mesa'=>'dine-in']as $destino=>$tipo){
   $this->patchJson('/api/servicio/fichas/'.$o->id.'/destino',['destino'=>$destino,'destino_actual'=>$actual])->assertOk();
   $this->assertSame($tipo,$o->fresh()->tipo_orden);$this->assertSame($destino,$d->fresh()->destino_entrega);
   $this->assertSame('en_preparacion',$d->fresh()->estado_cocina);$this->assertSame(2,$d->fresh()->cantidad);$this->assertEquals(28,$d->fresh()->precio_unitario);$this->assertEquals(56,$o->fresh()->total);$this->assertEquals(10,$p->fresh()->stock);$actual=$destino;
  }
  $this->assertNull($o->fresh()->mesa_id);$this->assertDatabaseCount('historial_cambios_orden',3);
 }
 public function test_rejects_stale_closed_or_other_waiter(): void {
  [$o]=$this->pedido();
  $this->patchJson('/api/servicio/fichas/'.$o->id.'/destino',['destino'=>'delivery','destino_actual'=>'llevar'])->assertStatus(409);
  $o->update(['estado'=>'entregado']);
  $this->patchJson('/api/servicio/fichas/'.$o->id.'/destino',['destino'=>'delivery','destino_actual'=>'mesa'])->assertUnprocessable();
  $o->update(['estado'=>'preparando','mesero_id'=>null]);
  $this->patchJson('/api/servicio/fichas/'.$o->id.'/destino',['destino'=>'delivery','destino_actual'=>'mesa'])->assertForbidden();
 }
 public function test_rejects_mixed_without_touching_either_group(): void {
  [$o,$d,$p]=$this->pedido();
  OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$p->id,'cantidad'=>1,'precio_unitario'=>28,'destino_entrega'=>'llevar','estado_cocina'=>'pendiente']);
  $this->patchJson('/api/servicio/fichas/'.$o->id.'/destino',['destino'=>'delivery','destino_actual'=>'mesa'])->assertUnprocessable();
  $this->assertSame('mesa',$d->fresh()->destino_entrega);$this->assertDatabaseCount('historial_cambios_orden',0);
 }
}
