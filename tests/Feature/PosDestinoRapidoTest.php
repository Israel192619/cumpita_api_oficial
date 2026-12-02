<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use App\Models\{Orden,OrdenDetalle,Producto,Categoria,Mesa,Role,User};
use Tymon\JWTAuth\Facades\JWTAuth;
class PosDestinoRapidoTest extends TestCase {
 use RefreshDatabase;
 private function datos(): array {
  Event::fake();$u=User::factory()->create(['role_id'=>Role::create(['nombre'=>'Cajero'])->id]);$this->withToken(JWTAuth::fromUser($u));
  $p=Producto::create(['nombre'=>'Pollo','categoria_id'=>Categoria::create(['nombre'=>'Pollos'])->id,'precio'=>28,'maneja_stock'=>true,'stock'=>10]);
  $o=Orden::create(['user_id'=>$u->id,'numero_orden'=>1,'tipo_orden'=>'dine-in','subtotal'=>56,'total'=>56,'estado'=>'pendiente','estado_pago'=>'parcial','tipo_flujo'=>'preorden','estado_preorden'=>'programada','fecha_programada'=>now()->addDays(2)]);
  $d=OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$p->id,'cantidad'=>2,'precio_unitario'=>28,'destino_entrega'=>'mesa','estado_cocina'=>'pendiente']);return [$o,$d,$p];
 }
 public function test_all_destinations_preserve_schedule_items_stock_and_payment(): void {
  [$o,$d,$p]=$this->datos();$fecha=$o->fresh()->fecha_programada->toISOString();$actual='dine-in';
  foreach(['to-go'=>'llevar','delivery'=>'delivery','dine-in'=>'mesa']as $tipo=>$destino){
   $this->patchJson('/api/ordenes/'.$o->id.'/destino',['tipo_orden'=>$tipo,'tipo_actual'=>$actual])->assertOk()->assertJsonPath('orden.tipo_orden',$tipo);
   $this->assertSame($destino,$d->fresh()->destino_entrega);$this->assertSame(2,$d->fresh()->cantidad);$this->assertEquals(28,$d->fresh()->precio_unitario);$this->assertEquals(10,$p->fresh()->stock);
   $this->assertSame('programada',$o->fresh()->estado_preorden);$this->assertSame($fecha,$o->fresh()->fecha_programada->toISOString());$this->assertSame('parcial',$o->fresh()->estado_pago);$this->assertEquals(56,$o->fresh()->total);$actual=$tipo;
  }
 }
 public function test_leaving_table_clears_table_and_rejects_stale_and_closed(): void {
  [$o]=$this->datos();$m=Mesa::firstOrCreate(['numero'=>'7'],['capacidad'=>4,'estado'=>'libre']);$o->update(['mesa_id'=>$m->id]);
  $this->patchJson('/api/ordenes/'.$o->id.'/destino',['tipo_orden'=>'delivery','tipo_actual'=>'dine-in'])->assertOk();$this->assertNull($o->fresh()->mesa_id);
  $this->patchJson('/api/ordenes/'.$o->id.'/destino',['tipo_orden'=>'to-go','tipo_actual'=>'dine-in'])->assertStatus(409);
  $o->update(['estado'=>'entregado']);$this->patchJson('/api/ordenes/'.$o->id.'/destino',['tipo_orden'=>'to-go','tipo_actual'=>'delivery'])->assertUnprocessable();
 }
 public function test_mixed_order_is_not_changed(): void {
  [$o,$d,$p]=$this->datos();OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$p->id,'cantidad'=>1,'precio_unitario'=>28,'destino_entrega'=>'llevar','estado_cocina'=>'pendiente']);
  $this->patchJson('/api/ordenes/'.$o->id.'/destino',['tipo_orden'=>'delivery','tipo_actual'=>'dine-in'])->assertUnprocessable();$this->assertSame('mesa',$d->fresh()->destino_entrega);
 }
}
