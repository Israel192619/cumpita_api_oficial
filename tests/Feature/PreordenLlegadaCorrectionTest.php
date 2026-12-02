<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Event,Queue};
use App\Models\{Orden,OrdenDetalle,Producto,Categoria,Role,User,EstacionTrabajo,HistorialCambioOrden};
use App\Services\PreordenActivationService;
use Tymon\JWTAuth\Facades\JWTAuth;

class PreordenLlegadaCorrectionTest extends TestCase
{
 use RefreshDatabase;
 private User $caja;private User $mesero;private Producto $producto;private Orden $orden;private OrdenDetalle $detalle;
 protected function setUp():void {
  parent::setUp();Event::fake();Queue::fake();$this->travelTo(now()->setDate(2026,11,5)->setTime(13,0));
  $this->caja=User::factory()->create(['role_id'=>Role::create(['nombre'=>'Cajero'])->id]);$this->mesero=User::factory()->create(['role_id'=>Role::create(['nombre'=>'Mesero'])->id]);
  $station=EstacionTrabajo::create(['nombre'=>'Cocina','codigo'=>'COCINA','activa'=>true]);
  $this->producto=Producto::create(['nombre'=>'Pollo','categoria_id'=>Categoria::create(['nombre'=>'Platillos'])->id,'estacion_id'=>$station->id,'precio'=>20,'maneja_stock'=>true,'stock'=>10]);
  $this->orden=Orden::create(['user_id'=>$this->caja->id,'mesero_id'=>$this->mesero->id,'numero_orden'=>1,'tipo_orden'=>'dine-in','tipo_flujo'=>'preorden','estado_preorden'=>'activada','fecha_programada'=>now()->subMinute(),'preorden_activada_en'=>now()->subSeconds(30),'preorden_activada_por'=>$this->caja->id,'fecha_orden'=>now(),'estado'=>'preparando','estado_pago'=>'parcial','subtotal'=>20,'total'=>20]);
  $this->detalle=OrdenDetalle::create(['orden_id'=>$this->orden->id,'producto_id'=>$this->producto->id,'estacion_id'=>$station->id,'cantidad'=>1,'precio_unitario'=>20,'estado_cocina'=>'en_preparacion','destino_entrega'=>'mesa']);
 }
 private function requestAs(User $u) {return $this->withToken(JWTAuth::fromUser($u))->postJson('/api/ordenes/'.$this->orden->id.'/corregir-llegada');}
 public function test_caja_corrige_sin_duplicar_ni_revertir_preparacion_stock_o_pagos():void {
  $states=$this->detalle->estadosEstacion()->get()->toArray();$payment=$this->orden->estado_pago;
  $this->requestAs($this->caja)->assertOk()->assertJsonPath('orden.estado_preorden','programada');
  $this->assertNull($this->orden->fresh()->preorden_activada_en);$this->assertSame($this->mesero->id,$this->orden->fresh()->mesero_id);$this->assertSame($payment,$this->orden->fresh()->estado_pago);$this->assertSame(10,$this->producto->fresh()->stock);$this->assertSame('en_preparacion',$this->detalle->fresh()->estado_cocina);$this->assertSame($states,$this->detalle->fresh()->estadosEstacion()->get()->toArray());$this->assertDatabaseCount('ordenes',1);$this->assertDatabaseCount('orden_detalles',1);$this->assertDatabaseCount('pagos_ordenes',0);
  $this->assertDatabaseHas('historial_cambios_orden',['orden_id'=>$this->orden->id,'user_id'=>$this->caja->id,'tipo_cambio'=>'estado_cambiado']);
  app(PreordenActivationService::class)->activar($this->orden->id,$this->caja->id);$this->assertSame('activada',$this->orden->fresh()->estado_preorden);$this->assertSame(10,$this->producto->fresh()->stock);$this->assertDatabaseCount('ordenes',1);$this->assertSame('en_preparacion',$this->detalle->fresh()->estado_cocina);
 }
 public function test_solo_pos_tiene_permiso_y_no_se_repite_la_correccion():void {
  $this->requestAs($this->mesero)->assertForbidden();$this->requestAs($this->caja)->assertOk();$this->requestAs($this->caja)->assertConflict();
 }
 public function test_rechaza_delivery_canceladas_entregadas_y_no_activadas():void {
  foreach([['tipo_orden'=>'delivery'],['estado'=>'cancelado'],['estado'=>'entregado']]as $change){$before=$this->orden->fresh()->getAttributes();$this->orden->update($change);$this->requestAs($this->caja)->assertUnprocessable();$this->orden->forceFill($before)->save();}
  $this->orden->update(['estado_preorden'=>'programada']);$this->requestAs($this->caja)->assertConflict();
 }
 public function test_no_oculta_productos_entregados_o_en_camino():void {
  foreach(['entregar','llevar']as $action){HistorialCambioOrden::create(['orden_id'=>$this->orden->id,'orden_detalle_id'=>$this->detalle->id,'user_id'=>$this->mesero->id,'tipo_cambio'=>'estado_cambiado','datos_nuevo'=>['origen'=>'colaboracion_servicio','accion'=>$action]]);$this->requestAs($this->caja)->assertUnprocessable();$this->assertSame('activada',$this->orden->fresh()->estado_preorden);}
 }
}
