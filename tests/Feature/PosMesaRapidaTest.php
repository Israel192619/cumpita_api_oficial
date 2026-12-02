<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use App\Models\{Orden,Mesa,Role,User};
use Tymon\JWTAuth\Facades\JWTAuth;
class PosMesaRapidaTest extends TestCase {
 use RefreshDatabase;
 private function datos(): array {
  Event::fake();$u=User::factory()->create(['role_id'=>Role::create(['nombre'=>'Cajero'])->id]);$this->withToken(JWTAuth::fromUser($u));
  $o=Orden::create(['user_id'=>$u->id,'numero_orden'=>1,'tipo_orden'=>'dine-in','subtotal'=>30,'total'=>30,'estado'=>'pendiente','estado_pago'=>'parcial']);
  $m=Mesa::firstOrCreate(['numero'=>'7'],['capacidad'=>4,'estado'=>'libre']);return [$o,$m];
 }
 public function test_assigns_and_changes_only_table_with_history(): void {
  [$o,$m]=$this->datos();
  $this->patchJson('/api/ordenes/'.$o->id.'/mesa',['mesa_id'=>$m->id,'mesa_actual_id'=>null])->assertOk()->assertJsonPath('mesa.numero','7');
  $this->assertEquals(30,$o->fresh()->total);$this->assertSame('parcial',$o->fresh()->estado_pago);$this->assertSame('pendiente',$o->fresh()->estado);
  $next=Mesa::firstOrCreate(['numero'=>'8'],['capacidad'=>4,'estado'=>'libre']);
  $this->patchJson('/api/ordenes/'.$o->id.'/mesa',['mesa_id'=>$next->id,'mesa_actual_id'=>$m->id])->assertOk();
  $this->assertSame($next->id,$o->fresh()->mesa_id);$this->assertDatabaseCount('historial_cambios_orden',2);
 }
 public function test_rejects_other_destinations_closed_and_stale_changes(): void {
  [$o,$m]=$this->datos();
  foreach(['delivery','to-go']as $tipo){$o->update(['tipo_orden'=>$tipo]);$this->patchJson('/api/ordenes/'.$o->id.'/mesa',['mesa_id'=>$m->id,'mesa_actual_id'=>null])->assertUnprocessable();}
  $o->update(['tipo_orden'=>'dine-in','mesa_id'=>$m->id]);
  $this->patchJson('/api/ordenes/'.$o->id.'/mesa',['mesa_id'=>$m->id,'mesa_actual_id'=>null])->assertStatus(409);
  foreach(['cancelado','entregado']as $estado){$o->update(['estado'=>$estado]);$this->patchJson('/api/ordenes/'.$o->id.'/mesa',['mesa_id'=>$m->id,'mesa_actual_id'=>$m->id])->assertUnprocessable();}
  $this->assertDatabaseCount('historial_cambios_orden',0);
 }
 public function test_waiter_cannot_use_pos_table_endpoint(): void {
  [$o,$m]=$this->datos();$u=User::factory()->create(['role_id'=>Role::create(['nombre'=>'Mesero'])->id]);$this->withToken(JWTAuth::fromUser($u));
  $this->patchJson('/api/ordenes/'.$o->id.'/mesa',['mesa_id'=>$m->id,'mesa_actual_id'=>null])->assertForbidden();
 }
}
