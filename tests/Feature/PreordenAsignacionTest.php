<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Event,Queue,Cache};
use App\Models\{Orden,OrdenDetalle,OrdenServicioAsignacion,Producto,Categoria,Role,User};
use App\Services\{PreordenAsignacionService,ServicioAsignacionAutomaticaService,PreordenActivationService};
use Tymon\JWTAuth\Facades\JWTAuth;

class PreordenAsignacionTest extends TestCase {
 use RefreshDatabase;
 private User $a; private User $b; private Producto $producto;
 protected function setUp(): void {
  parent::setUp(); Event::fake();Queue::fake();Cache::flush();$this->travelTo(now()->setDate(2026,11,4)->setTime(12,0));
  $r=Role::create(['nombre'=>'Mesero']);$this->a=User::factory()->create(['role_id'=>$r->id,'asignacion_delivery_automatica'=>false]);$this->b=User::factory()->create(['role_id'=>$r->id,'asignacion_delivery_automatica'=>false]);
  $this->producto=Producto::create(['nombre'=>'Pescado','categoria_id'=>Categoria::create(['nombre'=>'Pescados'])->id,'precio'=>50,'maneja_stock'=>true,'stock'=>100]);
 }
 private function orden(array $extra=[]): Orden {
  $o=Orden::create(array_merge(['user_id'=>$this->a->id,'numero_orden'=>Orden::count()+1,'tipo_flujo'=>'preorden','estado_preorden'=>'programada','fecha_programada'=>now()->addHour(),'tipo_orden'=>'dine-in','estado'=>'pendiente','estado_pago'=>'pendiente','subtotal'=>50,'total'=>50],$extra));
  OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$this->producto->id,'cantidad'=>1,'precio_unitario'=>50,'destino_entrega'=>$o->tipo_orden==='delivery'?'delivery':'mesa','estado_cocina'=>'pendiente']);return $o;
 }
 private function sesiones(bool $a=true,bool $b=true):void {
  $s=app(ServicioAsignacionAutomaticaService::class);
  if($a)$s->registrarYAsignar($this->a,'principal-'.$this->a->id);
  if($b)$s->registrarYAsignar($this->b,'principal-'.$this->b->id);
 }
 public function test_balancea_multiples_preordenes_sin_usar_la_carga_operativa_y_es_idempotente():void {
  $this->sesiones();
  $ids=[];for($i=0;$i<5;$i++)$ids[]=$this->orden()->id;
  $asignadas=app(PreordenAsignacionService::class)->asignarPendientes();$this->assertCount(5,$asignadas);
  $this->assertSame([$this->a->id,$this->b->id,$this->a->id,$this->b->id,$this->a->id],Orden::whereIn('id',$ids)->orderBy('id')->pluck('mesero_id')->all());
  $this->assertCount(0,app(PreordenAsignacionService::class)->asignarPendientes());
  $this->assertDatabaseCount('historial_cambios_orden',5);$this->assertEquals(100,$this->producto->fresh()->stock);
 }
 public function test_recibe_dos_fichas_normales_mientras_espera_y_la_llegada_conserva_responsable():void {
  $this->sesiones(true,false);
  $pre=$this->orden();app(PreordenAsignacionService::class)->asignarPendientes($pre->id);
  $normal=['tipo_flujo'=>'normal','estado_preorden'=>null,'fecha_programada'=>null];$one=$this->orden($normal);$two=$this->orden($normal);
  app(ServicioAsignacionAutomaticaService::class)->registrarYAsignar($this->a,'sesion-a');
  $this->assertSame($this->a->id,$one->fresh()->mesero_id);$this->assertSame($this->a->id,$two->fresh()->mesero_id);
  $this->withToken(JWTAuth::fromUser($this->b))->postJson('/api/servicio/preordenes/'.$pre->id.'/activar')->assertOk();
  $this->assertSame('activada',$pre->fresh()->estado_preorden);$this->assertSame($this->a->id,$pre->fresh()->mesero_id);
  $this->assertSame($this->b->id,$pre->fresh()->preorden_activada_por);$this->assertEquals(100,$this->producto->fresh()->stock);
  $three=$this->orden($normal);app(ServicioAsignacionAutomaticaService::class)->registrarYAsignar($this->a,'sesion-a');$this->assertNull($three->fresh()->mesero_id);
  $this->postJson('/api/servicio/preordenes/'.$pre->id.'/activar')->assertStatus(409);
 }
 public function test_solo_asigna_solicitudes_aceptadas_y_delivery_a_habilitados():void {
  $this->sesiones();
  $pending=$this->orden(['estado_solicitud'=>'pendiente']);$cancelled=$this->orden(['estado'=>'cancelado']);$delivery=$this->orden(['tipo_orden'=>'delivery']);
  app(PreordenAsignacionService::class)->asignarPendientes();$this->assertNull($pending->fresh()->mesero_id);$this->assertNull($cancelled->fresh()->mesero_id);$this->assertNull($delivery->fresh()->mesero_id);
  $this->b->update(['asignacion_delivery_automatica'=>true]);$pending->update(['estado_solicitud'=>'aceptada']);app(PreordenAsignacionService::class)->asignarPendientes();
  $this->assertNotNull($pending->fresh()->mesero_id);$this->assertSame($this->b->id,$delivery->fresh()->mesero_id);
  $delivery->update(['fecha_programada'=>now()->addMinutes(2)]);app(PreordenActivationService::class)->activarDeliveriesProximos();
  $this->assertSame('activada',$delivery->fresh()->estado_preorden);$this->assertSame($this->b->id,$delivery->fresh()->mesero_id);
 }
 public function test_mixta_conserva_responsable_por_destino_al_activar():void {
  $this->sesiones();
  $o=$this->orden(['mesero_id'=>$this->a->id]);OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$this->producto->id,'cantidad'=>1,'precio_unitario'=>50,'destino_entrega'=>'llevar','estado_cocina'=>'pendiente']);
  app(PreordenActivationService::class)->activar($o->id,$this->b->id);
  $this->assertNull($o->fresh()->mesero_id);$this->assertSame([$this->a->id,$this->a->id],OrdenServicioAsignacion::where('orden_id',$o->id)->pluck('mesero_id')->all());
 }
 public function test_tablero_muestra_solo_preordenes_de_hoy_y_la_lista_general_incluye_otro_mesero():void {
  $this->sesiones();
  $hoy=$this->orden(['mesero_id'=>$this->a->id]);$futura=$this->orden(['mesero_id'=>$this->a->id,'fecha_programada'=>now()->addDay()]);$otra=$this->orden(['mesero_id'=>$this->b->id]);
  $response=$this->withToken(JWTAuth::fromUser($this->a))->getJson('/api/servicio/fichas?fecha=2026-11-04')->assertOk();
  $this->assertSame([$hoy->id],array_column($response->json('mis_preordenes_programadas'),'id'));
  $otraFecha=$this->getJson('/api/servicio/fichas?fecha=2026-11-05')->assertOk();
  $this->assertSame([$hoy->id],array_column($otraFecha->json('mis_preordenes_programadas'),'id'));
  $this->assertEqualsCanonicalizing([$hoy->id,$otra->id],array_column($otraFecha->json('preordenes_programadas'),'id'));
  $this->assertSame($this->a->id,$futura->fresh()->mesero_id);
  $this->assertEqualsCanonicalizing([$hoy->id,$otra->id],array_column($response->json('preordenes_programadas'),'id'));
  $this->assertSame($this->a->id,$response->json('mis_preordenes_programadas.0.mesero_id'));
  $this->assertCount(0,$response->json('mis_fichas'));
 }
 public function test_la_creacion_pos_devuelve_la_preorden_con_responsable_desde_la_respuesta():void {
  $this->sesiones();
  $cajero=User::factory()->create(['role_id'=>Role::create(['nombre'=>'Cajero'])->id]);
  $estacion=\App\Models\EstacionTrabajo::firstOrCreate(['codigo'=>'PARRILLA'],['nombre'=>'Parrilla','activa'=>true,'orden'=>1]);
  $this->producto->update(['estacion_id'=>$estacion->id,'activo'=>true]);
  $response=$this->withToken(JWTAuth::fromUser($cajero))->postJson('/api/ordenes',[
   'cliente_nombre'=>'CLIENTE PRUEBA','tipo_flujo'=>'preorden','fecha_programada'=>now()->addDays(2)->format('Y-m-d\TH:i:s'),'tipo_orden'=>'dine-in','subtotal'=>50,'total'=>50,
   'items'=>[['producto_id'=>$this->producto->id,'cantidad'=>1,'precio_unitario'=>50,'destino_entrega'=>'mesa']],
  ]);
  $this->assertSame(201,$response->status(),$response->getContent());
  $this->assertSame($this->a->id,$response->json('orden.mesero_id'));$this->assertSame('programada',$response->json('orden.estado_preorden'));
  $this->assertEquals(99,$this->producto->fresh()->stock);
 }

 public function test_cerrar_sesion_libera_operativas_y_preordenes_y_reasigna_a_otro_conectado():void {
  $this->sesiones();
  $pre=$this->orden(['mesero_id'=>$this->a->id]);
  $normal=$this->orden(['tipo_flujo'=>'normal','estado_preorden'=>null,'fecha_programada'=>null,'mesero_id'=>$this->a->id]);
  $this->withToken(JWTAuth::fromUser($this->a))->postJson('/api/servicio/sesion/cerrar',['liberar_fichas'=>false])->assertStatus(409)->assertJsonPath('fichas_asignadas',2);
  $this->postJson('/api/servicio/sesion/cerrar',['liberar_fichas'=>true])->assertOk();
  $this->assertSame($this->b->id,$pre->fresh()->mesero_id);$this->assertSame($this->b->id,$normal->fresh()->mesero_id);
  $this->assertNotContains($this->a->id,app(ServicioAsignacionAutomaticaService::class)->meserosConSesionActiva());
 }

 public function test_sin_sesiones_no_asigna_y_al_iniciar_actividad_recibe_preorden():void {
  $pre=$this->orden();app(PreordenAsignacionService::class)->asignarPendientes();$this->assertNull($pre->fresh()->mesero_id);
  $this->withToken(JWTAuth::fromUser($this->b))->postJson('/api/servicio/sesion/actividad')->assertOk();
  $this->assertSame($this->b->id,$pre->fresh()->mesero_id);$this->assertEquals(100,$this->producto->fresh()->stock);
 }

 public function test_sesion_vencida_se_reasigna_sin_tocar_preordenes_pasadas():void {
  $this->sesiones(true,false);
  $pre=$this->orden(['mesero_id'=>$this->a->id]);$vieja=$this->orden(['mesero_id'=>$this->a->id,'fecha_programada'=>now()->subDay()]);
  $this->travel(91)->seconds();$this->sesiones(false,true);
  app(PreordenAsignacionService::class)->asignarPendientes();
  $this->assertSame($this->b->id,$pre->fresh()->mesero_id);$this->assertSame($this->a->id,$vieja->fresh()->mesero_id);
  $this->assertCount(0,app(PreordenAsignacionService::class)->asignarPendientes());
 }

 public function test_cierre_con_solo_preorden_requiere_confirmacion_y_sin_otro_conectado_queda_libre():void {
  $this->sesiones(true,false);$pre=$this->orden(['mesero_id'=>$this->a->id]);
  $this->withToken(JWTAuth::fromUser($this->a))->postJson('/api/servicio/sesion/cerrar',['liberar_fichas'=>false])->assertStatus(409)->assertJsonPath('fichas_asignadas',1);
  $this->assertSame($this->a->id,$pre->fresh()->mesero_id);
  $this->postJson('/api/servicio/sesion/cerrar',['liberar_fichas'=>true])->assertOk();
  $this->assertNull($pre->fresh()->mesero_id);$this->assertSame('programada',$pre->fresh()->estado_preorden);
  $this->assertSame('pendiente',$pre->fresh()->estado);$this->assertEquals(100,$this->producto->fresh()->stock);
 }

 public function test_sin_nadie_activo_libera_asignacion_invalida_y_no_repite_historial():void {
  $pre=$this->orden(['mesero_id'=>$this->a->id]);
  $this->assertCount(1,app(PreordenAsignacionService::class)->asignarPendientes());$this->assertNull($pre->fresh()->mesero_id);
  $this->assertCount(0,app(PreordenAsignacionService::class)->asignarPendientes());$this->assertDatabaseCount('historial_cambios_orden',1);
 }

}
