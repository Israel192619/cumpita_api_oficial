<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use App\Models\{Orden,OrdenDetalle,OrdenDetalleEstacion,EstacionTrabajo};
use App\Services\ServicioColaEstacionesService;

class ServicioColaEstacionesTest extends TestCase
{
 use RefreshDatabase;
 private int $cocina; private int $parrilla;
 protected function setUp():void {parent::setUp();$this->cocina=EstacionTrabajo::create(['nombre'=>'Cocina','codigo'=>'COCINA','activa'=>true,'orden'=>1])->id;$this->parrilla=EstacionTrabajo::create(['nombre'=>'Parrilla','codigo'=>'PARRILLA','activa'=>true,'orden'=>2])->id;}
 private function orden(int $id,string $hora,array $extra=[]):Orden {return (new Orden)->forceFill(array_merge(['id'=>$id,'estado'=>'pendiente','tipo_flujo'=>'normal','created_at'=>'2026-11-04 '.$hora,'fecha_orden'=>'2026-11-04 '.$hora],$extra))->setRelation('detalles',collect());}
 private function detalle(Orden $o,int $id,string $destino,array $estados,int $principal):void {
  $d=(new OrdenDetalle)->forceFill(['id'=>$id,'destino_entrega'=>$destino,'estacion_id'=>$principal]);$d->setRelation('estadosEstacion',collect($estados)->map(fn($estado,$id)=>(new OrdenDetalleEstacion)->forceFill(['estacion_id'=>$id,'estado'=>$estado])));$o->detalles->push($d);
 }
 private function ficha(Orden $o,string $destino,array $ids,array $extra=[]):array {return array_merge(['id'=>$o->id,'ficha_clave'=>$o->id.'-'.$destino,'numero_orden'=>$o->id,'destino_entrega'=>$destino,'mesero_id'=>7,'mesero'=>'Ana','cliente'=>'Cliente','mesa'=>null,'estado'=>'pendiente','detalles'=>array_map(fn($id)=>['id'=>$id],$ids)],$extra);}
 public function test_posiciones_globales_por_estacion_priorizan_activadas_y_respetan_llegada_efectiva():void {
  $a=$this->orden(1,'10:00');$b=$this->orden(2,'10:01');$pre=$this->orden(3,'11:00',['tipo_flujo'=>'preorden','estado_preorden'=>'activada','preorden_activada_en'=>'2026-11-04 11:00']);
  foreach([$a,$b,$pre]as $o)$this->detalle($o,$o->id,'mesa',[$this->cocina=>'pendiente'],$this->cocina);
  $fichas=collect([$this->ficha($a,'mesa',[1]),$this->ficha($b,'mesa',[2],['mesero_id'=>8,'mesero'=>'Bruno']),$this->ficha($pre,'mesa',[3])]);
  $colas=app(ServicioColaEstacionesService::class)->construir(collect([$b,$pre,$a]),$fichas);
  $this->assertSame([3,1,2],array_column($colas[0]['pendientes'],'orden_id'));$this->assertSame([1,2,3],array_column($colas[0]['pendientes'],'posicion'));$this->assertSame('Bruno',$colas[0]['pendientes'][2]['mesero']);$this->assertEmpty($colas[1]['pendientes']);
 }
 public function test_mixtas_modificadores_y_dependencias_conservan_su_ficha_y_estacion():void {
  $o=$this->orden(1,'10:00');$this->detalle($o,11,'mesa',[$this->cocina=>'pendiente',$this->parrilla=>'en_preparacion'],$this->parrilla);$this->detalle($o,12,'delivery',[$this->cocina=>'servido'],$this->cocina);
  $f=collect([$this->ficha($o,'mesa',[11]),$this->ficha($o,'delivery',[12],['mesero_id'=>8])]);DB::enableQueryLog();DB::flushQueryLog();
  $colas=app(ServicioColaEstacionesService::class)->construir(collect([$o]),$f);$this->assertCount(1,DB::getQueryLog());DB::disableQueryLog();
  $this->assertSame('1-mesa',$colas[0]['pendientes'][0]['ficha_clave']);$this->assertTrue($colas[0]['pendientes'][0]['espera_otra_estacion']);$this->assertFalse($colas[1]['pendientes'][0]['espera_otra_estacion']);$this->assertSame('en_preparacion',$colas[1]['pendientes'][0]['estado']);
  $this->assertSame('1-delivery',$colas[0]['terminadas'][0]['ficha_clave']);$this->assertNull($colas[0]['terminadas'][0]['posicion']);$this->assertSame(8,$colas[0]['terminadas'][0]['mesero_id']);
 }
 public function test_excluye_programadas_canceladas_y_entregadas_y_cierra_huecos():void {
  $ordenes=collect([$this->orden(1,'10:00',['tipo_flujo'=>'preorden','estado_preorden'=>'programada']),$this->orden(2,'10:01',['estado'=>'cancelado']),$this->orden(3,'10:02',['estado'=>'entregado']),$this->orden(4,'10:03'),$this->orden(5,'10:04')]);$fichas=collect();
  foreach($ordenes as $o){$this->detalle($o,$o->id,'mesa',[$this->cocina=>'pendiente'],$this->cocina);$fichas->push($this->ficha($o,'mesa',[$o->id],$o->id===4?['estado'=>'entregado']:[]));}
  $colas=app(ServicioColaEstacionesService::class)->construir($ordenes,$fichas);$this->assertSame([5],array_column($colas[0]['pendientes'],'orden_id'));$this->assertSame(1,$colas[0]['pendientes'][0]['posicion']);
 }

 public function test_el_tablero_incluye_posiciones_de_todos_los_meseros_sin_modificar_ordenes():void {
  \Illuminate\Support\Facades\Event::fake();\Illuminate\Support\Facades\Queue::fake();
  $role=\App\Models\Role::create(['nombre'=>'Mesero']);$a=\App\Models\User::factory()->create(['name'=>'Ana','role_id'=>$role->id]);$b=\App\Models\User::factory()->create(['name'=>'Bruno','role_id'=>$role->id]);
  $product=\App\Models\Producto::create(['categoria_id'=>\App\Models\Categoria::create(['nombre'=>'Platillos'])->id,'nombre'=>'Pollo','precio'=>20,'estacion_id'=>$this->cocina]);
  foreach([$b,$a]as $i=>$user){$o=Orden::create(['numero_orden'=>$i+1,'user_id'=>$a->id,'mesero_id'=>$user->id,'tipo_orden'=>'dine-in','estado'=>'pendiente','estado_pago'=>'pendiente','subtotal'=>20,'total'=>20,'fecha_orden'=>now()->subMinutes(10-$i)]);OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$product->id,'estacion_id'=>$this->cocina,'cantidad'=>1,'precio_unitario'=>20,'estado_cocina'=>'pendiente','destino_entrega'=>'mesa']);}
  $token=\Tymon\JWTAuth\Facades\JWTAuth::fromUser($a);$response=$this->withToken($token)->getJson('/api/servicio/fichas')->assertOk();
  $response->assertJsonPath('cola_estaciones.0.pendientes.0.mesero','Bruno')->assertJsonPath('cola_estaciones.0.pendientes.1.mesero','Ana')->assertJsonPath('cola_estaciones.0.pendientes.1.posicion',2);
  $this->assertDatabaseCount('ordenes',2);$this->assertDatabaseCount('pagos_ordenes',0);$this->assertSame('pendiente',Orden::first()->estado);
 }
}


