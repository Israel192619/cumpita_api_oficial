<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache,DB,Event,Queue};
use App\Models\{User,Role,Orden,HistorialCambioOrden};
use Tymon\JWTAuth\Facades\JWTAuth;

class ServicioLogrosAdminTest extends TestCase
{
 use RefreshDatabase;
 private User $admin; private User $a; private User $b;
 protected function setUp():void {
  parent::setUp();Event::fake();Queue::fake();Cache::flush();$this->travelTo(now()->setDate(2026,11,18)->setTime(12,0));
  $this->admin=User::factory()->create(['name'=>'Admin','role_id'=>Role::create(['nombre'=>'Admin'])->id]);
  $role=Role::create(['nombre'=>'Mesero']);
  $this->a=User::factory()->create(['name'=>'Ana','role_id'=>$role->id,'asignacion_delivery_automatica'=>true]);
  $this->b=User::factory()->create(['name'=>'Bruno','role_id'=>$role->id,'asignacion_delivery_automatica'=>false]);
 }
 private function login(User $u):static { $this->actingAs($u,'api');return $this->withToken(JWTAuth::fromUser($u)); }
 public function test_empieza_apagado_y_no_muestra_logros_al_mesero():void {
  $this->login($this->a)->getJson('/api/servicio/fichas')->assertOk()->assertJsonPath('modo_logros_habilitado',false)->assertJsonPath('logros',null);
 }
 public function test_admin_activa_y_desactiva_sin_alterar_delivery_ni_pos():void {
  DB::table('configuraciones')->insert(['clave'=>'pos.editar_fecha_trabajo','valor'=>false]);
  foreach([true,false]as $value){
   $this->login($this->admin)->putJson('/api/configuracion',['servicio'=>['modo_logros'=>$value]])->assertOk()->assertJsonPath('servicio.modo_logros',$value);
   $this->assertTrue($this->a->fresh()->asignacion_delivery_automatica);$this->assertFalse($this->b->fresh()->asignacion_delivery_automatica);
   $this->assertDatabaseHas('configuraciones',['clave'=>'pos.editar_fecha_trabajo','valor'=>false]);
   $response=$this->login($this->a)->getJson('/api/servicio/fichas')->assertOk()->assertJsonPath('modo_logros_habilitado',$value);
   if($value)$response->assertJsonPath('logros.usuario_id',$this->a->id);else $response->assertJsonPath('logros',null);
  }
 }
 public function test_solo_admin_puede_cambiar_el_modo_y_ver_insignias_de_otros():void {
  $this->login($this->a)->putJson('/api/configuracion',['servicio'=>['modo_logros'=>true]])->assertForbidden();
  $this->getJson('/api/servicio/logros')->assertForbidden();
  $this->assertDatabaseMissing('configuraciones',['clave'=>'servicio.modo_logros','valor'=>true]);
 }
 public function test_admin_consulta_insignias_por_dia_incluso_con_el_modo_apagado():void {
  for($i=0;$i<5;$i++){
   $o=Orden::create(['user_id'=>$this->a->id,'mesero_id'=>$this->a->id,'numero_orden'=>$i+1,'tipo_orden'=>'dine-in','estado'=>'entregado','estado_pago'=>'pendiente','subtotal'=>10,'total'=>10]);
   HistorialCambioOrden::create(['orden_id'=>$o->id,'user_id'=>$this->a->id,'tipo_cambio'=>'estado_cambiado','datos_nuevo'=>['origen'=>'servicio_ficha','accion'=>'entregar','destino_entrega'=>'mesa']]);
  }
  $this->login($this->admin)->getJson('/api/servicio/logros?fecha=2026-11-18')->assertOk()->assertJsonPath('habilitado',false)->assertJsonPath('metas.4.cantidad',25)->assertJsonPath('meseros.0.nombre','Ana')->assertJsonPath('meseros.0.fichas_cerradas',5)->assertJsonPath('meseros.0.insignias.0.nombre','Brújula de Jack Sparrow')->assertJsonPath('meseros.1.fichas_cerradas',0);
  $this->getJson('/api/servicio/logros?fecha=2026-11-17')->assertOk()->assertJsonPath('meseros.0.fichas_cerradas',0)->assertJsonCount(0,'meseros.0.insignias');
 }
 public function test_otros_ajustes_de_delivery_no_cambian_el_modo():void {
  $this->login($this->admin)->putJson('/api/configuracion',['servicio'=>['modo_logros'=>true]])->assertOk();
  $this->putJson('/api/configuracion',['servicio'=>['meseros_delivery_ids'=>[$this->b->id]]])->assertOk()->assertJsonPath('servicio.modo_logros',true);
  $this->assertFalse($this->a->fresh()->asignacion_delivery_automatica);$this->assertTrue($this->b->fresh()->asignacion_delivery_automatica);
 }
 public function test_valida_el_interruptor_y_la_fecha():void {
  $this->login($this->admin)->putJson('/api/configuracion',['servicio'=>['modo_logros'=>'incorrecto']])->assertUnprocessable();
  $this->getJson('/api/servicio/logros?fecha=incorrecta')->assertUnprocessable();
 }

 public function test_admin_ve_el_catalogo_correcto_por_fecha(): void {
  $this->travelTo(now()->setDate(2026,11,26)->setTime(12,0));
  $this->login($this->admin)->getJson('/api/servicio/logros?fecha=2026-11-25')->assertOk()->assertJsonCount(12,'metas')->assertJsonPath('metas.0.nombre','Brújula de Jack Sparrow');
  $this->getJson('/api/servicio/logros?fecha=2026-11-26')->assertOk()->assertJsonCount(9,'metas')->assertJsonPath('metas.0.nombre','Guantelete del Infinito')->assertJsonPath('metas.8.cantidad',45)->assertJsonPath('metas.8.nombre','Voyager 1');
 }
}
