<?php
namespace Tests\Feature;
use Tests\TestCase;

use Illuminate\Support\Facades\{Cache,Event,Queue,DB};
use App\Models\{Orden,OrdenDetalle,Producto,Categoria,Role,User,HistorialCambioOrden};
use App\Models\{EstacionTrabajo, OrdenServicioAsignacion};
use App\Services\ServicioLogrosService;
use Tymon\JWTAuth\Facades\JWTAuth;

class ServicioLogrosTest extends TestCase
{

 private User $a; private User $b;
 protected function setUp(): void {
  parent::setUp();
  // Necesita commits reales; cada caso usa únicamente SQLite en memoria.
  $this->assertSame('sqlite',DB::connection()->getDriverName());
  $this->assertSame(':memory:',DB::connection()->getDatabaseName());
  $this->artisan('migrate:fresh',['--force'=>true]);
  Event::fake();Queue::fake();Cache::flush();DB::table('configuraciones')->insert(['clave'=>'servicio.modo_logros','valor'=>true]);$this->travelTo(now()->setDate(2026,11,18)->setTime(12,0));
  $r=Role::create(['nombre'=>'Mesero']);$this->a=User::factory()->create(['role_id'=>$r->id]);$this->b=User::factory()->create(['role_id'=>$r->id]);
 }
 private function order(array $extra=[]): Orden {
  return Orden::create(array_merge(['user_id'=>$this->a->id,'mesero_id'=>$this->a->id,'numero_orden'=>Orden::count()+1,'tipo_orden'=>'dine-in','tipo_flujo'=>'normal','estado'=>'entregado','estado_pago'=>'pendiente','subtotal'=>50,'total'=>50],$extra));
 }
 private function close(Orden $o,User $u,string $destino='mesa',?string $fecha=null,string $origen='servicio_ficha'): HistorialCambioOrden {
  $h=HistorialCambioOrden::create(['orden_id'=>$o->id,'user_id'=>$u->id,'tipo_cambio'=>'estado_cambiado','datos_nuevo'=>['origen'=>$origen,'accion'=>'entregar','destino_entrega'=>$destino]]);
  if($fecha)$h->forceFill(['created_at'=>$fecha])->save();return $h;
 }
 private function total(User $u, string $fecha='2026-11-18'): int { return app(ServicioLogrosService::class)->resumen($u->id,$fecha)['fichas_cerradas']; }
 public function test_no_duplica_cierres_y_los_destinos_mixtos_cuentan_separados():void {
  $o=$this->order();$this->close($o,$this->a);$this->close($o,$this->a);$this->close($o,$this->b);
  $this->close($o,$this->b,'llevar');$this->assertSame(1,$this->total($this->a));$this->assertSame(1,$this->total($this->b));
 }
 public function test_excluye_canceladas_y_los_checks_de_productos():void {
  $o=$this->order();$this->close($o,$this->a,'mesa',null,'colaboracion_servicio');
  $this->close($this->order(['estado'=>'cancelado']),$this->a);$this->assertSame(0,$this->total($this->a));
 }
 public function test_separa_dias_y_usuario_y_cuenta_entregas_de_pedidos_antiguos():void {
  $o=$this->order();$o->forceFill(['created_at'=>'2026-11-01 10:00:00'])->save();$this->close($o,$this->a);
  $yesterday=$this->order();$this->close($yesterday,$this->a,'mesa','2026-11-17 23:59:59');$this->close($yesterday,$this->a);
  $this->close($this->order(),$this->b);$this->assertSame(1,$this->total($this->a));$this->assertSame(1,$this->total($this->a,'2026-11-17'));$this->assertSame(1,$this->total($this->b));
 }
 public function test_cuenta_a_la_persona_que_cerro_y_no_al_responsable_actual():void {
  $o=$this->order();$this->close($o,$this->b);$this->assertSame(0,$this->total($this->a));$this->assertSame(1,$this->total($this->b));
 }
 public function test_reutiliza_cache_y_no_consulta_por_cada_actualizacion_del_tablero():void {
  $this->close($this->order(),$this->a);$this->assertSame(1,$this->total($this->a));
  DB::enableQueryLog();DB::flushQueryLog();for($i=0;$i<10;$i++)$this->assertSame(1,$this->total($this->a));$this->assertCount(0,DB::getQueryLog());DB::disableQueryLog();
  $this->close($this->order(),$this->a);$this->assertSame(1,$this->total($this->a));app(ServicioLogrosService::class)->invalidar($this->a->id);$this->assertSame(2,$this->total($this->a));
 }
 public function test_entrega_real_refresca_progreso_sin_tocar_stock_ni_pagos():void {
  $o=$this->order(['estado'=>'pendiente']);$p=Producto::create(['nombre'=>'Pescado','categoria_id'=>Categoria::create(['nombre'=>'Pescados'])->id,'precio'=>50,'maneja_stock'=>true,'stock'=>10]);
  OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$p->id,'cantidad'=>1,'precio_unitario'=>50,'destino_entrega'=>'mesa','estado_cocina'=>'pendiente']);
  $this->assertSame(0,$this->total($this->a));
  $this->withToken(JWTAuth::fromUser($this->a))->postJson('/api/servicio/fichas/'.$o->id.'/entregar-completa',['destino_entrega'=>'mesa'])->assertOk();
  $this->assertSame(1,$this->total($this->a));$this->assertEquals(10,$p->fresh()->stock);$this->assertEquals(50,$o->fresh()->total);$this->assertDatabaseCount('pagos_ordenes',0);
  $this->getJson('/api/servicio/fichas')->assertOk()->assertJsonPath('logros.fichas_cerradas',1)->assertJsonPath('logros.metas.4.cantidad',25);
 }

 public function test_ambas_rutas_entregan_el_destino_solicitado_en_un_pedido_mixto(): void
 {
  $estacion = EstacionTrabajo::firstOrCreate(['codigo' => 'COCINA'], ['nombre' => 'Cocina', 'activa' => true, 'orden' => 1]);
  $producto = Producto::create([
   'nombre' => 'Sopa', 'categoria_id' => Categoria::create(['nombre' => 'Extras'])->id,
   'estacion_id' => $estacion->id, 'precio' => 25, 'maneja_stock' => true, 'stock' => 10,
  ]);
  $this->withToken(JWTAuth::fromUser($this->a));

  foreach (['entregar', 'entregar-completa'] as $ruta) {
   $orden = $this->order(['estado' => 'preparando', 'tipo_orden' => 'delivery']);
   foreach (['delivery', 'llevar'] as $destino) {
    OrdenServicioAsignacion::create(['orden_id' => $orden->id, 'destino_entrega' => $destino, 'mesero_id' => $this->a->id, 'tomada_en' => now()]);
    $detalle = OrdenDetalle::create([
     'orden_id' => $orden->id, 'producto_id' => $producto->id, 'estacion_id' => $estacion->id,
     'cantidad' => 1, 'precio_unitario' => 25, 'destino_entrega' => $destino, 'estado_cocina' => 'servido',
    ]);
    $detalle->estadosEstacion()->create(['estacion_id' => $estacion->id, 'estado' => 'servido']);
   }
   $base = '/api/servicio/fichas/'.$orden->id.'/';
   $this->postJson($base.$ruta)->assertUnprocessable();
   $this->postJson($base.'entregar', ['destino_entrega' => 'delivery'])->assertOk()->assertJsonPath('destino_entrega', 'delivery');
   $this->assertSame('preparando', $orden->fresh()->estado);
   $this->postJson($base.$ruta, ['destino_entrega' => 'llevar'])->assertOk()->assertJsonPath('destino_entrega', 'llevar');
   $this->assertSame('entregado', $orden->fresh()->estado);
   $cierres = $orden->historialCambios()->where('datos_nuevo->origen', 'servicio_ficha')->orderBy('id')->get();
   $this->assertSame(['delivery', 'llevar'], $cierres->map(fn ($cierre) => $cierre->datos_nuevo['destino_entrega'])->all());
  }

  $this->assertSame(4, $this->total($this->a));
  $this->assertSame(10, $producto->fresh()->stock);
 }
 public function test_deshacer_una_entrega_restaura_solo_esa_ficha_y_permite_cerrarla_de_nuevo(): void
 {
  $orden = $this->order(['estado' => 'preparando', 'mesero_id' => null, 'cubiertos_entregados' => false]);
  $estacion = EstacionTrabajo::firstOrCreate(['codigo' => 'COCINA'], ['nombre' => 'Cocina', 'activa' => true, 'orden' => 1]);
  $parrilla = EstacionTrabajo::firstOrCreate(['codigo' => 'PARRILLA'], ['nombre' => 'Parrilla', 'activa' => true, 'orden' => 2]);
  $producto = Producto::create([
   'nombre' => 'Pollo', 'categoria_id' => Categoria::create(['nombre' => 'Pollos'])->id,
   'estacion_id' => $estacion->id, 'precio' => 25, 'maneja_stock' => true, 'stock' => 10,
  ]);
  $pescado = Producto::create([
   'nombre' => 'Pescado', 'categoria_id' => Categoria::create(['nombre' => 'Pescados'])->id,
   'estacion_id' => $parrilla->id, 'precio' => 25, 'maneja_stock' => false,
  ]);
  $detalles = [];
  foreach (['mesa' => $this->a, 'llevar' => $this->b] as $destino => $mesero) {
   OrdenServicioAsignacion::create(['orden_id' => $orden->id, 'destino_entrega' => $destino, 'mesero_id' => $mesero->id]);
   $detalles[$destino] = OrdenDetalle::create([
    'orden_id' => $orden->id, 'producto_id' => $producto->id, 'estacion_id' => $estacion->id,
    'cantidad' => 1, 'precio_unitario' => 25, 'destino_entrega' => $destino, 'estado_cocina' => 'pendiente',
   ]);
   OrdenDetalle::create([
    'orden_id' => $orden->id, 'producto_id' => $pescado->id, 'estacion_id' => $parrilla->id,
    'cantidad' => 1, 'precio_unitario' => 25, 'destino_entrega' => $destino, 'estado_cocina' => 'pendiente',
   ]);
  }
  $base = '/api/servicio/fichas/'.$orden->id.'/';
  $tokenA = JWTAuth::fromUser($this->a);
  $tokenB = JWTAuth::fromUser($this->b);
  $this->withToken($tokenA)->postJson($base.'entregar-completa', ['destino_entrega' => 'mesa'])->assertOk();
  $cierre = $this->getJson('/api/servicio/fichas')->assertOk()->json('mis_entregadas.0.cierre_entrega_id');
  $this->assertNotNull($cierre);
  $this->withToken($tokenB)->postJson($base.'entregar-completa', ['destino_entrega' => 'llevar'])->assertOk();
  $this->assertSame('entregado', $orden->fresh()->estado);

  $datos = ['destino_entrega' => 'mesa', 'cierre_entrega_id' => $cierre];
  $this->postJson($base.'deshacer-entrega', $datos)->assertForbidden();
  $this->assertSame(1, $this->total($this->a));
  $this->withToken($tokenA)->postJson($base.'deshacer-entrega', $datos)->assertOk();
  $this->assertSame('preparando', $orden->fresh()->estado);
  $this->assertNull($orden->fresh()->entregada_en);
  $this->assertFalse((bool) $orden->fresh()->cubiertos_entregados);
  $this->assertSame('pendiente', $detalles['mesa']->fresh()->estadosEstacion()->firstOrFail()->estado);
  $this->assertSame('servido', $detalles['llevar']->fresh()->estado_cocina);
  $this->getJson('/api/servicio/fichas')->assertOk()
   ->assertJsonPath('mis_fichas.0.destino_entrega', 'mesa')->assertJsonCount(0, 'mis_entregadas');
  $this->assertSame(0, $this->total($this->a));
  $this->assertSame(1, $this->total($this->b));

  $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
  $this->withToken(JWTAuth::fromUser($admin));
  foreach (['COCINA', 'PARRILLA'] as $codigo) {
   $tablero = collect($this->getJson('/api/kds/pedidos?estacion='.$codigo)->assertOk()->json('ordenes'))->keyBy('sufijo_ficha');
   $this->assertTrue($tablero['A']['detalles'][0]['entrega_deshecha']);
   $this->assertSame('pendiente', $tablero['A']['detalles'][0]['estado_cocina']);
   $this->assertArrayNotHasKey('entrega_deshecha', $tablero['B']['detalles'][0]);
   $this->assertSame('servido', $tablero['B']['detalles'][0]['estado_cocina']);
  }

  $this->withToken($tokenA)->postJson($base.'entregar-completa', ['destino_entrega' => 'mesa'])->assertOk();
  $this->assertSame('entregado', $orden->fresh()->estado);
  $this->postJson($base.'deshacer-entrega', $datos)->assertConflict();
  $this->assertSame(1, $this->total($this->a));
  $this->assertSame(10, $producto->fresh()->stock);
  $this->assertDatabaseCount('pagos_ordenes', 0);
 }

 public function test_dos_meseros_pueden_confirmar_sus_fichas_a_y_b_aunque_ambos_hayan_marcado_los_productos(): void
 {
  $orden = $this->order(['estado' => 'listo', 'mesero_id' => null, 'cubiertos_entregados' => false]);
  $estacion = EstacionTrabajo::firstOrCreate(['codigo' => 'COCINA'], ['nombre' => 'Cocina', 'activa' => true, 'orden' => 1]);
  $producto = Producto::create([
   'nombre' => 'Plato', 'categoria_id' => Categoria::create(['nombre' => 'Platos'])->id,
   'estacion_id' => $estacion->id, 'precio' => 25,
  ]);
  $tokens = ['mesa' => JWTAuth::fromUser($this->a), 'llevar' => JWTAuth::fromUser($this->b)];
  $detalles = [];
  foreach (['mesa' => $this->a, 'llevar' => $this->b] as $destino => $mesero) {
   OrdenServicioAsignacion::create(['orden_id' => $orden->id, 'destino_entrega' => $destino, 'mesero_id' => $mesero->id, 'tomada_en' => now()]);
   $detalles[$destino] = OrdenDetalle::create([
    'orden_id' => $orden->id, 'producto_id' => $producto->id, 'estacion_id' => $estacion->id,
    'cantidad' => 1, 'precio_unitario' => 25, 'destino_entrega' => $destino, 'estado_cocina' => 'listo_para_recoger',
   ]);
   $detalles[$destino]->estadosEstacion()->create(['estacion_id' => $estacion->id, 'estado' => 'listo_para_recoger']);
  }
  $fichas = '/api/servicio/fichas';
  $base = $fichas.'/'.$orden->id;
  $llevar = '/api/servicio/detalles/'.$detalles['llevar']->id;

  $this->withToken($tokens['mesa'])->postJson($llevar.'/colaborar', ['accion' => 'llevar'])->assertOk();
  $this->withToken($tokens['llevar'])->postJson($base.'/entregar', ['destino_entrega' => 'llevar'])->assertConflict();
  $this->postJson($llevar.'/colaborar', ['accion' => 'entregar'])->assertForbidden();
  $this->postJson($llevar.'/colaborar', ['accion' => 'cancelar'])->assertOk();

  foreach ($detalles as $destino => $detalle) {
   $this->withToken($tokens[$destino])->patchJson('/api/servicio/detalles/'.$detalle->id.'/confirmar')->assertOk();
  }
  $this->withToken($tokens['mesa'])->postJson($base.'/entregar', ['destino_entrega' => 'llevar'])->assertForbidden();
  $this->postJson($base.'/entregar', ['destino_entrega' => 'mesa'])->assertUnprocessable();
  $this->patchJson($base.'/cubiertos', ['cubiertos_entregados' => true])->assertOk();
  $this->postJson($base.'/entregar', ['destino_entrega' => 'mesa'])->assertOk();
  $this->assertSame('listo', $orden->fresh()->estado);

  $this->withToken($tokens['llevar'])->getJson($fichas)->assertOk()
   ->assertJsonCount(1, 'mis_fichas')->assertJsonPath('mis_fichas.0.sufijo_ficha', 'B');
  $this->postJson($base.'/entregar', ['destino_entrega' => 'llevar'])->assertOk();
  $this->assertSame('entregado', $orden->fresh()->estado);
  $this->assertSame(1, $this->total($this->a));
  $this->assertSame(1, $this->total($this->b));
 }

 public function test_ayuda_suma_al_entregar_y_la_revision_positiva_no_duplica(): void
 {
  $orden=$this->order(['estado'=>'preparando']);
  $producto=Producto::create(['nombre'=>'Agua','categoria_id'=>Categoria::create(['nombre'=>'Bebidas'])->id,'precio'=>5]);
  $detalle=OrdenDetalle::create(['orden_id'=>$orden->id,'producto_id'=>$producto->id,'cantidad'=>1,'precio_unitario'=>5,'destino_entrega'=>'mesa','estado_cocina'=>'servido']);
  $colaboracion=app(\App\Services\ServicioColaboracionService::class);
  $colaboracion->registrar($detalle,$this->b->id,'llevar');
  $url='/api/servicio/fichas/'.$orden->id.'/ayuda';
  $payload=['destino_entrega'=>'mesa','ayudante_id'=>$this->b->id,'confirmada'=>true];
  $this->withToken(JWTAuth::fromUser($this->a))->postJson($url,$payload)->assertForbidden();
  $colaboracion->registrar($detalle,$this->b->id,'entregar');
  $orden->load(['detalles.producto','detalles.historialCambios.user','historialCambios']);
  $this->assertCount(1,app(\App\Services\ServicioAyudasService::class)->notificaciones($this->a->id));
  $this->assertEquals(0.5,app(ServicioLogrosService::class)->resumen($this->b->id,now()->toDateString())['puntos']);
  $this->withToken(JWTAuth::fromUser($this->b))->postJson($url,$payload)->assertUnprocessable();
  $this->withToken(JWTAuth::fromUser($this->a))->postJson($url,$payload)->assertOk();
  $this->postJson($url,$payload)->assertOk();
  $resumen=app(ServicioLogrosService::class)->resumen($this->b->id,now()->toDateString());
  $this->assertSame(1,$resumen['fichas_ayudadas']);
  $this->assertSame(0,$resumen['fichas_cerradas']);
  $this->assertEquals(0.5,$resumen['puntos']);
  $this->assertSame(1,HistorialCambioOrden::where('datos_nuevo->origen','servicio_ayuda')->count());
  $this->assertEquals(5,$detalle->fresh()->precio_unitario);
  $this->assertSame('servido',$detalle->fresh()->estado_cocina);
  $this->assertSame('preparando',$orden->fresh()->estado);
  $this->assertDatabaseCount('pagos_ordenes',0);
 }

 public function test_ayuda_rechazada_o_reabierta_no_suma_y_no_acepta_autoconfirmacion(): void
 {
  $orden=$this->order(['estado'=>'preparando']);
  $producto=Producto::create(['nombre'=>'Agua','categoria_id'=>Categoria::create(['nombre'=>'Bebidas'])->id,'precio'=>5]);
  $detalle=OrdenDetalle::create(['orden_id'=>$orden->id,'producto_id'=>$producto->id,'cantidad'=>1,'precio_unitario'=>5,'destino_entrega'=>'mesa','estado_cocina'=>'servido']);
  $colaboracion=app(\App\Services\ServicioColaboracionService::class);
  $colaboracion->registrar($detalle,$this->b->id,'entregar');
  $url='/api/servicio/fichas/'.$orden->id.'/ayuda';
  $this->withToken(JWTAuth::fromUser($this->a));
  $payload=['destino_entrega'=>'mesa','ayudante_id'=>$this->b->id,'confirmada'=>true];
  $this->postJson($url,array_merge($payload,['ayudante_id'=>$this->a->id]))->assertUnprocessable();
  $colaboracion->registrar($detalle,$this->b->id,'reabrir');
  $this->postJson($url,$payload)->assertUnprocessable();
  $colaboracion->registrar($detalle,$this->b->id,'entregar');
  $this->postJson($url,array_merge($payload,['confirmada'=>false]))->assertOk();
  $this->postJson($url,$payload)->assertConflict();
  $this->assertEquals(0,app(ServicioLogrosService::class)->resumen($this->b->id,now()->toDateString())['puntos']);
 }

 public function test_cierre_y_ayuda_en_la_misma_ficha_no_acumulan_doble_premio(): void
 {
  $orden=$this->order();
  $this->close($orden,$this->b);
  HistorialCambioOrden::create(['orden_id'=>$orden->id,'user_id'=>$this->a->id,'tipo_cambio'=>'estado_cambiado','datos_nuevo'=>['origen'=>'servicio_ayuda','accion'=>'confirmar','destino_entrega'=>'mesa','ayudante_id'=>$this->b->id]]);
  $resumen=app(ServicioLogrosService::class)->resumen($this->b->id,now()->toDateString());
  $this->assertSame(1,$resumen['fichas_cerradas']);
  $this->assertSame(0,$resumen['fichas_ayudadas']);
  $this->assertEquals(1,$resumen['puntos']);
 }

 public function test_varios_productos_suman_una_ayuda_y_separa_destinos_y_dias(): void
 {
  $orden=$this->order(['estado'=>'preparando']);
  $producto=Producto::create(['nombre'=>'Agua','categoria_id'=>Categoria::create(['nombre'=>'Bebidas'])->id,'precio'=>5]);
  $colaboracion=app(\App\Services\ServicioColaboracionService::class);
  foreach (['mesa','mesa','llevar'] as $destino) {
   $detalle=OrdenDetalle::create(['orden_id'=>$orden->id,'producto_id'=>$producto->id,'cantidad'=>1,'precio_unitario'=>5,'destino_entrega'=>$destino,'estado_cocina'=>'servido']);
   OrdenServicioAsignacion::firstOrCreate(['orden_id'=>$orden->id,'destino_entrega'=>$destino],['mesero_id'=>$this->a->id,'tomada_en'=>now()]);
   $colaboracion->registrar($detalle,$this->b->id,'entregar');
  }
  $orden->load(['detalles.producto','detalles.historialCambios.user','historialCambios']);
  $service=app(\App\Services\ServicioAyudasService::class);
  $pendientes=collect($service->notificaciones($this->a->id))->where('destino_entrega','mesa')->values()->all();
  $this->assertCount(1,$pendientes);
  $this->assertCount(1,$pendientes[0]['productos']);
  $this->assertCount(1,collect($service->notificaciones($this->a->id))->where('destino_entrega','llevar'));
  $this->assertEquals(1,app(ServicioLogrosService::class)->resumen($this->b->id,now()->toDateString())['puntos']);
  $this->withToken(JWTAuth::fromUser($this->a))->getJson('/api/servicio/fichas')
   ->assertOk()->assertJsonCount(2,'ayudas_pendientes');
  foreach (['mesa','llevar'] as $destino) {
   $this->postJson('/api/servicio/fichas/'.$orden->id.'/ayuda',['destino_entrega'=>$destino,'ayudante_id'=>$this->b->id,'confirmada'=>true])->assertOk();
  }
  $this->getJson('/api/servicio/fichas')->assertOk()->assertJsonCount(0,'ayudas_pendientes');
  $resumen=app(ServicioLogrosService::class)->resumen($this->b->id,now()->toDateString());
  $this->assertSame(2,$resumen['fichas_ayudadas']);
  $this->assertEquals(1,$resumen['puntos']);
  $this->assertSame(0,app(ServicioLogrosService::class)->resumen($this->b->id,now()->subDay()->toDateString())['fichas_ayudadas']);
  $orden->update(['estado'=>'cancelado']);
  app(ServicioLogrosService::class)->invalidar($this->b->id);
  $this->assertSame(0,app(ServicioLogrosService::class)->resumen($this->b->id,now()->toDateString())['fichas_ayudadas']);
 }

 public function test_revision_otro_dia_oculta_aviso_y_retira_solo_medio_punto_del_dia_original(): void
 {
  $orden=$this->order(['estado'=>'preparando']);
  $producto=Producto::create(['nombre'=>'Agua','categoria_id'=>Categoria::create(['nombre'=>'Bebidas'])->id,'precio'=>5]);
  $detalle=OrdenDetalle::create(['orden_id'=>$orden->id,'producto_id'=>$producto->id,'cantidad'=>1,'precio_unitario'=>5,'destino_entrega'=>'mesa','estado_cocina'=>'servido']);
  app(\App\Services\ServicioColaboracionService::class)->registrar($detalle,$this->b->id,'entregar');
  $original=now()->toDateString();
  $logros=app(ServicioLogrosService::class);
  $this->assertEquals(0.5,$logros->resumen($this->b->id,$original)['puntos']);
  $this->travel(1)->days();
  $this->withToken(JWTAuth::fromUser($this->a))->getJson('/api/servicio/fichas')
   ->assertOk()->assertJsonCount(0,'ayudas_pendientes');
  $url='/api/servicio/fichas/'.$orden->id.'/ayuda';
  $payload=['destino_entrega'=>'mesa','ayudante_id'=>$this->b->id,'confirmada'=>false];
  $this->postJson($url,$payload)->assertOk();
  $this->postJson($url,$payload)->assertOk();
  $this->assertEquals(0,$logros->resumen($this->b->id,$original)['puntos']);
  $this->assertEquals(0,$logros->resumen($this->b->id,now()->toDateString())['puntos']);
  $this->getJson('/api/servicio/fichas')->assertOk()->assertJsonCount(0,'ayudas_pendientes');
 }

 public function test_aceptar_otro_dia_solo_limpia_aviso_y_no_cambia_los_puntos(): void
 {
  $orden=$this->order(['estado'=>'preparando']);
  $producto=Producto::create(['nombre'=>'Agua','categoria_id'=>Categoria::create(['nombre'=>'Bebidas'])->id,'precio'=>5]);
  $detalle=OrdenDetalle::create(['orden_id'=>$orden->id,'producto_id'=>$producto->id,'cantidad'=>1,'precio_unitario'=>5,'estado_cocina'=>'servido']);
  app(\App\Services\ServicioColaboracionService::class)->registrar($detalle,$this->b->id,'entregar');
  $original=now()->toDateString();
  $this->assertEquals(0.5,app(ServicioLogrosService::class)->resumen($this->b->id,$original)['puntos']);
  $this->travel(1)->days();
  $url='/api/servicio/fichas/'.$orden->id.'/ayuda';
  $payload=['destino_entrega'=>'mesa','ayudante_id'=>$this->b->id,'confirmada'=>true];
  $this->withToken(JWTAuth::fromUser($this->a))->postJson($url,$payload)->assertOk();
  $this->postJson($url,$payload)->assertOk();
  $this->assertEquals(0.5,app(ServicioLogrosService::class)->resumen($this->b->id,$original)['puntos']);
  $this->assertEquals(0,app(ServicioLogrosService::class)->resumen($this->b->id,now()->toDateString())['puntos']);
  $this->assertCount(0,app(\App\Services\ServicioAyudasService::class)->notificaciones($this->a->id));
 }

 public function test_recupera_una_ayuda_anterior_sin_duplicar_y_conserva_su_fecha(): void
 {
  $orden=$this->order(['estado'=>'preparando']);
  $producto=Producto::create(['nombre'=>'Agua','categoria_id'=>Categoria::create(['nombre'=>'Bebidas'])->id,'precio'=>5]);
  $detalle=OrdenDetalle::create(['orden_id'=>$orden->id,'producto_id'=>$producto->id,'cantidad'=>1,'precio_unitario'=>5,'destino_entrega'=>'mesa','estado_cocina'=>'servido']);
  HistorialCambioOrden::create(['orden_id'=>$orden->id,'orden_detalle_id'=>$detalle->id,'producto_id'=>$producto->id,'user_id'=>$this->b->id,'tipo_cambio'=>'estado_cambiado','datos_nuevo'=>['origen'=>'colaboracion_servicio','accion'=>'entregar','responsable_id'=>$this->a->id]]);
  $original=now()->toDateString();
  $this->travel(1)->days();
  $this->withToken(JWTAuth::fromUser($this->a))->getJson('/api/servicio/fichas?fecha='.$original)
   ->assertOk()->assertJsonCount(0,'ayudas_pendientes');
  $this->getJson('/api/servicio/fichas?fecha='.$original)->assertOk()->assertJsonCount(0,'ayudas_pendientes');
  $this->assertSame(1,HistorialCambioOrden::where('datos_nuevo->origen','servicio_ayuda_automatica')->count());
  $this->assertEquals(0.5,app(ServicioLogrosService::class)->resumen($this->b->id,$original)['puntos']);
  $tercero=User::factory()->create(['role_id'=>$this->a->role_id]);
  $this->withToken(JWTAuth::fromUser($tercero))->postJson('/api/servicio/fichas/'.$orden->id.'/ayuda',['destino_entrega'=>'mesa','ayudante_id'=>$this->b->id,'confirmada'=>false])->assertForbidden();
 }

 public function test_checks_de_ayuda_validan_estado_y_suman_sin_cerrar_ficha_del_companero(): void
 {
  $estacion=EstacionTrabajo::firstOrCreate(['codigo'=>'COCINA'],['nombre'=>'Cocina','activa'=>true,'orden'=>1]);
  $producto=Producto::create(['nombre'=>'Pescado','categoria_id'=>Categoria::create(['nombre'=>'Pescados'])->id,'estacion_id'=>$estacion->id,'precio'=>50,'maneja_stock'=>true,'stock'=>10]);
  $orden=$this->order(['estado'=>'preparando']);
  $detalle=OrdenDetalle::create(['orden_id'=>$orden->id,'producto_id'=>$producto->id,'estacion_id'=>$estacion->id,'cantidad'=>1,'precio_unitario'=>50,'destino_entrega'=>'mesa','estado_cocina'=>'pendiente']);
  $detalle->estadosEstacion()->create(['estacion_id'=>$estacion->id,'estado'=>'pendiente']);
  $url='/api/servicio/detalles/'.$detalle->id.'/confirmar';

  $this->withToken(JWTAuth::fromUser($this->a))->patchJson($url,['como_ayuda'=>true])->assertConflict();

  app(\App\Services\ServicioColaboracionService::class)->registrar($detalle,$this->a->id,'llevar');
  $this->withToken(JWTAuth::fromUser($this->b))->patchJson($url,['como_ayuda'=>true])->assertConflict();
  app(\App\Services\ServicioColaboracionService::class)->registrar($detalle,$this->a->id,'cancelar');
  $this->patchJson($url,['como_ayuda'=>true])->assertOk();
  $this->patchJson($url,['como_ayuda'=>true])->assertOk();
  $resumen=app(ServicioLogrosService::class)->resumen($this->b->id,now()->toDateString());
  $this->assertEquals(0.5,$resumen['puntos']);
  $this->assertSame(1,$resumen['fichas_ayudadas']);
  $this->assertSame(0,$resumen['fichas_cerradas']);
  $this->assertSame($this->a->id,$orden->fresh()->mesero_id);
  $this->assertSame('preparando',$orden->fresh()->estado);
  $this->assertEquals(10,$producto->fresh()->stock);
  $this->assertDatabaseCount('pagos_ordenes',0);
 }

 public function test_historial_desde_inicio_solo_revela_metas_alcanzadas_y_conserva_conteos(): void
 {
  foreach (['2026-11-17'=>5,'2026-11-18'=>6] as $fecha=>$cantidad) {
   for ($i=0;$i<$cantidad;$i++) $this->close($this->order(),$this->a,'mesa',$fecha.' 12:00:00');
  }
  $this->travelTo(now()->setDate(2026,11,20)->setTime(12,0));
  $service=app(ServicioLogrosService::class);
  $antes=$service->resumen($this->a->id,'2026-11-17');
  $this->assertSame(5,$antes['fichas_cerradas']);$this->assertSame([],$antes['metas']);
  $historial=$service->resumen($this->a->id,'2026-11-18');
  $this->assertSame(6,$historial['fichas_cerradas']);$this->assertTrue($historial['es_historial']);
  $this->assertSame('2026-11-18',$historial['habilitado_desde']);
  $this->assertSame([5],array_column($historial['metas'],'cantidad'));
  $this->assertSame(range(5,60,5),array_column($service->resumen($this->a->id,'2026-11-20')['metas'],'cantidad'));
  $this->assertSame([],$service->resumen($this->a->id,'2026-11-21')['metas']);
  $this->withToken(JWTAuth::fromUser($this->a))->getJson('/api/servicio/fichas?fecha=2026-11-18')
   ->assertOk()->assertJsonCount(1,'logros.metas')->assertJsonPath('logros.metas.0.nombre','Brújula de Jack Sparrow');
 }

 public function test_notificaciones_solo_hoy_incluso_al_filtrar_un_dia_pasado(): void
 {
  $producto=Producto::create(['nombre'=>'Agua','categoria_id'=>Categoria::create(['nombre'=>'Bebidas'])->id,'precio'=>5]);
  foreach (['2026-11-17 23:59:59','2026-11-18 00:00:00','2026-11-18 23:59:59','2026-11-19 00:00:00'] as $fecha) {
   $orden=$this->order(['estado'=>'preparando']);
   $detalle=OrdenDetalle::create(['orden_id'=>$orden->id,'producto_id'=>$producto->id,'cantidad'=>1,'precio_unitario'=>5,'destino_entrega'=>'mesa','estado_cocina'=>'servido']);
   app(\App\Services\ServicioColaboracionService::class)->registrar($detalle,$this->b->id,'entregar');
   HistorialCambioOrden::where('orden_id',$orden->id)->where('datos_nuevo->origen','servicio_ayuda_automatica')->update(['created_at'=>$fecha]);
  }
  $avisos=app(\App\Services\ServicioAyudasService::class)->notificaciones($this->a->id);
  $this->assertCount(2,$avisos);$this->assertSame(['2026-11-18'],array_values(array_unique(array_column($avisos,'fecha'))));
  $this->withToken(JWTAuth::fromUser($this->a))->getJson('/api/servicio/fichas?fecha=2026-11-17')
   ->assertOk()->assertJsonCount(2,'ayudas_pendientes')->assertJsonPath('ayudas_pendientes.0.fecha','2026-11-18');
 }

 public function test_no_reconstruye_ayuda_propia_tras_reasignacion_y_excluye_credito_falso(): void {
  $o=$this->order(['estado'=>'preparando','mesero_id'=>$this->b->id]);
  $p=Producto::create(['nombre'=>'Limonada','categoria_id'=>Categoria::create(['nombre'=>'Bebidas'])->id,'precio'=>5]);
  $d=OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$p->id,'cantidad'=>1,'precio_unitario'=>5,'estado_cocina'=>'servido','destino_entrega'=>'mesa']);
  HistorialCambioOrden::create(['orden_id'=>$o->id,'user_id'=>$this->b->id,'tipo_cambio'=>'estado_cambiado','datos_nuevo'=>['accion'=>'asignacion_automatica','mesero_id'=>$this->b->id,'destino_entrega'=>'mesa']]);
  app(\App\Services\ServicioColaboracionService::class)->registrar($d,$this->b->id,'entregar');
  $this->travel(1)->minutes();
  $o->update(['mesero_id'=>$this->a->id]);
  HistorialCambioOrden::create(['orden_id'=>$o->id,'user_id'=>$this->a->id,'tipo_cambio'=>'estado_cambiado','datos_nuevo'=>['accion'=>'asignacion_automatica','mesero_id'=>$this->a->id,'destino_entrega'=>'mesa']]);
  $o->load(['detalles.historialCambios','historialCambios','asignacionesServicio']);
  $s=app(\App\Services\ServicioAyudasService::class);$s->recuperarAnteriores($o);
  $this->assertSame(0,HistorialCambioOrden::where('datos_nuevo->origen','servicio_ayuda_automatica')->count());
  $entrega=$d->historialCambios()->where('datos_nuevo->accion','entregar')->first();
  $falsa=HistorialCambioOrden::create(['orden_id'=>$o->id,'user_id'=>$this->b->id,'tipo_cambio'=>'estado_cambiado','datos_nuevo'=>['origen'=>'servicio_ayuda_automatica','responsable_id'=>$this->a->id,'destino_entrega'=>'mesa','productos'=>['Limonada']]]);
  $falsa->forceFill(['created_at'=>$entrega->created_at])->save();
  $this->assertCount(0,$s->notificaciones($this->a->id));
  $this->assertSame(0,$s->creditos()->count());
 }
 public function test_preparado_en_parrilla_no_equivale_a_entregado_por_mesero(): void {
  $o=$this->order(['estado'=>'listo']);
  $p=Producto::create(['nombre'=>'Pescado','categoria_id'=>Categoria::create(['nombre'=>'Pescados'])->id,'precio'=>50]);
  $d=OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$p->id,'cantidad'=>1,'precio_unitario'=>50,'estado_cocina'=>'servido']);
  $s=app(\App\Services\ServicioColaboracionService::class);
  $this->assertFalse($s->estado($d)['servido']);
  $s->registrar($d,$this->b->id,'entregar');
  $this->assertTrue($s->estado($d)['servido']);
 }

 public function test_entrega_de_subcategoria_es_atomica_y_publica_un_solo_evento(): void
 {
  $parrilla = EstacionTrabajo::create(['codigo' => 'PARRILLA', 'nombre' => 'Parrilla', 'activa' => true]);
  $cocina = EstacionTrabajo::create(['codigo' => 'COCINA', 'nombre' => 'Cocina', 'activa' => true]);
  $categoria = Categoria::create(['nombre' => 'Pescados']);
  $pescado = Producto::create(['nombre' => 'Pescado', 'categoria_id' => $categoria->id, 'estacion_id' => $parrilla->id, 'precio' => 50]);
  $pollo = Producto::create(['nombre' => 'Pollo', 'categoria_id' => Categoria::create(['nombre' => 'Pollos'])->id, 'estacion_id' => $parrilla->id, 'precio' => 35]);
  $orden = $this->order(['estado' => 'preparando']);
  $orden->asignacionesServicio()->create(['destino_entrega' => 'mesa', 'mesero_id' => $this->a->id]);
  $orden->asignacionesServicio()->create(['destino_entrega' => 'llevar', 'mesero_id' => $this->b->id]);
  $crear = fn (Producto $producto, string $destino, string $estado) => OrdenDetalle::create([
   'orden_id' => $orden->id, 'producto_id' => $producto->id, 'estacion_id' => $parrilla->id,
   'cantidad' => 1, 'precio_unitario' => $producto->precio, 'estado_cocina' => $estado, 'destino_entrega' => $destino,
  ]);
  $primero = $crear($pescado, 'mesa', 'listo_para_recoger');
  $segundo = $crear($pescado, 'mesa', 'pendiente');
  $guarnicion = \App\Models\Modificador::create(['nombre' => 'Guarnición', 'tipo' => 'unico', 'activo' => true, 'estacion_id' => $cocina->id]);
  $yuca = \App\Models\ModificadorOpcion::create(['modificador_id' => $guarnicion->id, 'nombre' => 'Yuca', 'precio_extra' => 0, 'activo' => true]);
  $segundo->opciones()->create(['modificador_opcion_id' => $yuca->id, 'precio_extra' => 0]);
  $externos = [$crear($pescado, 'llevar', 'listo_para_recoger'), $crear($pollo, 'mesa', 'listo_para_recoger')];
  foreach ([$primero, $segundo, ...$externos] as $detalle) {
   $detalle->estadosEstacion()->firstOrCreate(['estacion_id' => $parrilla->id], ['estado' => $detalle->estado_cocina]);
  }
  $ruta = '/api/servicio/fichas/'.$orden->id.'/entregar-categoria';
  $datos = ['destino_entrega' => 'mesa', 'categoria_id' => $categoria->id, 'version' => (int) $orden->fresh()->version,
   'detalle_ids' => [$primero->id, $segundo->id]];
  $this->withToken(JWTAuth::fromUser($this->b))->postJson($ruta, $datos)->assertForbidden();
  $colaboracion = app(\App\Services\ServicioColaboracionService::class);
  $colaboracion->registrar($segundo, $this->b->id, 'llevar');
  $this->withToken(JWTAuth::fromUser($this->a))->postJson($ruta, $datos)->assertConflict();
  $this->assertFalse($colaboracion->estado($primero->fresh())['servido']);

  $colaboracion->registrar($segundo, $this->b->id, 'cancelar');
  $this->postJson($ruta, $datos)->assertOk()->assertJsonPath('detalle_ids', $datos['detalle_ids']);
  Event::assertDispatchedTimes(\App\Events\OrdenCocinaActualizadaEvent::class, 1);
  Event::assertNotDispatched(\App\Events\ServicioFichaActualizadaEvent::class);
  foreach ([$primero, $segundo] as $detalle) {
   $this->assertSame($this->a->id, $colaboracion->estado($detalle->fresh())['entregado_por_id']);
   $this->assertSame('servido', $detalle->estadosEstacion()->firstOrFail()->estado);
  }
  $this->assertSame('servido', $segundo->estadosEstacion()->where('estacion_id', $cocina->id)->firstOrFail()->estado);
  foreach ($externos as $detalle) $this->assertFalse($colaboracion->estado($detalle->fresh())['servido']);
  $this->assertSame('preparando', $orden->fresh()->estado);
  $this->assertSame(0, $this->total($this->a));
  $this->patchJson('/api/servicio/detalles/'.$primero->id.'/desconfirmar')->assertOk();
  $this->assertSame('listo_para_recoger', $primero->estadosEstacion()->firstOrFail()->estado);
  $this->patchJson('/api/servicio/detalles/'.$segundo->id.'/desconfirmar')->assertOk();
  $this->assertSame(['pendiente', 'pendiente'], $segundo->estadosEstacion()->orderBy('estacion_id')->pluck('estado')->all());
 }

 public function test_entrega_por_categoria_marca_los_pescados_que_quedan_despues_de_un_check_individual(): void
 {
  $parrilla = EstacionTrabajo::create(['codigo' => 'PARRILLA', 'nombre' => 'Parrilla', 'activa' => true]);
  $categoria = Categoria::create(['nombre' => 'Pescados']);
  $pescado = Producto::create(['nombre' => 'Pescado', 'categoria_id' => $categoria->id, 'estacion_id' => $parrilla->id, 'precio' => 50]);
  $orden = $this->order(['estado' => 'preparando']);
  $detalles = collect(range(1, 3))->map(fn (int $cantidad) => $orden->detalles()->create([
   'producto_id' => $pescado->id, 'estacion_id' => $parrilla->id, 'cantidad' => $cantidad,
   'precio_unitario' => 50, 'estado_cocina' => 'pendiente', 'destino_entrega' => 'mesa',
  ]));
  [$primero, $segundo, $tercero] = $detalles;
  $this->withToken(JWTAuth::fromUser($this->a))
   ->patchJson('/api/servicio/detalles/'.$primero->id.'/confirmar')->assertOk();

  $ruta = '/api/servicio/fichas/'.$orden->id.'/entregar-categoria';
  $datos = ['destino_entrega' => 'mesa', 'categoria_id' => $categoria->id, 'version' => (int) $orden->fresh()->version];
  $this->postJson($ruta, [...$datos, 'detalle_ids' => [$primero->id, $segundo->id]])->assertConflict();
  $this->assertSame('pendiente', $segundo->fresh()->estado_cocina);

  $this->postJson($ruta, [...$datos, 'detalle_ids' => [$tercero->id, $segundo->id]])
   ->assertOk()->assertJsonPath('detalle_ids', [$segundo->id, $tercero->id]);
  foreach ($detalles as $detalle) {
   $this->assertSame('servido', $detalle->fresh()->estado_cocina);
   $this->assertSame(1, $detalle->historialCambios()->where('datos_nuevo->accion', 'entregar')->count());
  }
  $this->assertSame('preparando', $orden->fresh()->estado);
 }

 public function test_aviso_de_edicion_conserva_el_antes_y_despues_del_destino_correcto(): void
 {
  $orden = $this->order(['estado' => 'preparando']);
  $cocina = EstacionTrabajo::create(['codigo' => 'COCINA', 'nombre' => 'Cocina', 'activa' => true]);
  $parrilla = EstacionTrabajo::create(['codigo' => 'PARRILLA', 'nombre' => 'Parrilla', 'activa' => true]);
  $producto = Producto::create(['nombre' => 'Pescado', 'categoria_id' => Categoria::create(['nombre' => 'Pescados'])->id, 'precio' => 50]);
  foreach (['mesa', 'llevar'] as $destino) {
   OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $producto->id, 'cantidad' => 1,
    'estacion_id' => $parrilla->id, 'precio_unitario' => 50, 'estado_cocina' => 'pendiente', 'destino_entrega' => $destino]);
  }
  $cambio = HistorialCambioOrden::create([
   'orden_id' => $orden->id, 'user_id' => $this->b->id, 'tipo_cambio' => 'detalle_modificado',
   'datos_anterior' => ['destino_entrega' => 'llevar', 'estaciones_ids' => [$parrilla->id], 'producto_nombre' => 'Pescado', 'cantidad' => 1, 'modificadores' => ['Arroz']],
   'datos_nuevo' => ['destino_entrega' => 'llevar', 'estaciones_ids' => [$parrilla->id], 'producto_nombre' => 'Pescado', 'cantidad' => 2, 'modificadores' => ['Yuca']],
  ]);
  $tablero = $this->withToken(JWTAuth::fromUser($this->a))->getJson('/api/servicio/fichas')->assertOk()->json();
  $fichas = collect($tablero['todas_fichas'])->keyBy('destino_entrega');
  $this->assertSame([], $fichas['mesa']['cambios']);
  $this->assertSame($cambio->id, $fichas['llevar']['cambios'][0]['id']);
  $this->assertSame(1, $fichas['llevar']['cambios'][0]['antes']['cantidad']);
  $this->assertSame(['Arroz'], $fichas['llevar']['cambios'][0]['antes']['opciones']);
  $this->assertSame(2, $fichas['llevar']['cambios'][0]['despues']['cantidad']);
  $this->assertSame(['Yuca'], $fichas['llevar']['cambios'][0]['despues']['opciones']);
  $orden->load('historialCambios');
  $avisos = app(\App\Services\ServicioCambiosFichaService::class);
  $this->assertSame([], $avisos->paraDestino($orden, 'llevar', null, $cocina->id));
  $this->assertSame($fichas['llevar']['cambios'], $avisos->paraDestino($orden, 'llevar', null, $parrilla->id));
  $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
  $kds = $this->withToken(JWTAuth::fromUser($admin))->getJson('/api/kds/pedidos?estacion=PARRILLA')->assertOk()->json('ordenes');
  $fichasKds = collect($kds)->keyBy('destino_entrega');
  $this->assertSame([], $fichasKds['mesa']['cambios']);
  $this->assertSame($fichas['llevar']['cambios'], $fichasKds['llevar']['cambios']);
 }

 public function test_servicio_recibe_el_estado_de_cada_estacion_en_el_tablero_y_por_reverb(): void
 {
  $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
  $cocina = EstacionTrabajo::create(['codigo' => 'COCINA', 'nombre' => 'Cocina', 'activa' => true]);
  $parrilla = EstacionTrabajo::create(['codigo' => 'PARRILLA', 'nombre' => 'Parrilla', 'activa' => true]);
  $producto = Producto::create([
   'nombre' => 'Pescado', 'categoria_id' => Categoria::create(['nombre' => 'Pescados'])->id,
   'estacion_id' => $parrilla->id, 'precio' => 50, 'activo' => true,
  ]);
  $modificador = \App\Models\Modificador::create(['nombre' => 'Guarnición', 'tipo' => 'unico', 'activo' => true, 'estacion_id' => $cocina->id]);
  $opcion = \App\Models\ModificadorOpcion::create(['modificador_id' => $modificador->id, 'nombre' => 'Arroz', 'precio_extra' => 0, 'activo' => true]);
  $orden = $this->order(['estado' => 'preparando']);
  $detalle = OrdenDetalle::create([
   'orden_id' => $orden->id, 'producto_id' => $producto->id, 'estacion_id' => $parrilla->id,
   'cantidad' => 1, 'precio_unitario' => 50, 'estado_cocina' => 'pendiente', 'destino_entrega' => 'mesa',
  ]);
  $detalle->opciones()->create(['modificador_opcion_id' => $opcion->id, 'precio_extra' => 0]);

  $this->withToken(JWTAuth::fromUser($admin))->patchJson('/api/kds/detalles/'.$detalle->id, [
   'estacion_id' => $parrilla->id, 'estado_cocina' => 'servido',
  ])->assertOk();
  Event::assertDispatched(\App\Events\OrdenCocinaActualizadaEvent::class, fn ($evento) =>
   $evento->ordenId === $orden->id && $evento->detalles[0]['listo'] === false
    && $evento->detalles[0]['preparacion'] === ['cocina' => false, 'parrilla' => true]);
  $this->withToken(JWTAuth::fromUser($this->a))->getJson('/api/servicio/fichas')->assertOk()
   ->assertJsonPath('mis_fichas.0.detalles.0.preparacion', ['cocina' => false, 'parrilla' => true])
   ->assertJsonPath('mis_fichas.0.detalles.0.servido', false);

  $this->withToken(JWTAuth::fromUser($admin))->patchJson('/api/kds/detalles', [
   'ids' => [$detalle->id], 'estacion_id' => $cocina->id, 'estado_cocina' => 'servido',
  ])->assertOk();
  Event::assertDispatched(\App\Events\OrdenCocinaActualizadaEvent::class, fn ($evento) =>
   $evento->ordenId === $orden->id && $evento->detalles[0]['listo'] === true
    && $evento->detalles[0]['preparacion'] === ['cocina' => true, 'parrilla' => true]);
  $this->withToken(JWTAuth::fromUser($this->a))->getJson('/api/servicio/fichas')->assertOk()
   ->assertJsonPath('mis_fichas.0.detalles.0.preparacion', ['cocina' => true, 'parrilla' => true])
   ->assertJsonPath('mis_fichas.0.detalles.0.listo', true)
   ->assertJsonPath('mis_fichas.0.detalles.0.servido', false)
   ->assertJsonPath('logros.puntos', 0);
 }
 public function test_check_ayuda_sincroniza_cocina_y_parrilla_y_desmarcar_restaura_ambas(): void {
  $c=EstacionTrabajo::create(['codigo'=>'COCINA','nombre'=>'Cocina','activa'=>true]);$p=EstacionTrabajo::create(['codigo'=>'PARRILLA','nombre'=>'Parrilla','activa'=>true]);
  $producto=Producto::create(['nombre'=>'Pescado','categoria_id'=>Categoria::create(['nombre'=>'Pescados'])->id,'estacion_id'=>$p->id,'precio'=>50,'activo'=>true,'maneja_stock'=>false]);
  $m=\App\Models\Modificador::create(['nombre'=>'Guarnición','tipo'=>'unico','activo'=>true,'requerido'=>false,'estacion_id'=>$c->id]);
  $op=\App\Models\ModificadorOpcion::create(['modificador_id'=>$m->id,'nombre'=>'Arroz','precio_extra'=>0,'activo'=>true,'maneja_stock'=>false]);$producto->opciones()->attach($op->id);
  $o=$this->order(['estado'=>'preparando']);$d=OrdenDetalle::create(['orden_id'=>$o->id,'producto_id'=>$producto->id,'estacion_id'=>$p->id,'cantidad'=>1,'precio_unitario'=>50,'estado_cocina'=>'pendiente','destino_entrega'=>'mesa']);
  $d->opciones()->create(['modificador_opcion_id'=>$op->id,'precio_extra'=>0]);
  foreach([$c,$p] as $e)$d->estadosEstacion()->create(['estacion_id'=>$e->id,'estado'=>'pendiente']);
  $this->withToken(JWTAuth::fromUser($this->b))->patchJson('/api/servicio/detalles/'.$d->id.'/confirmar',['como_ayuda'=>true])->assertOk();
  $this->assertCount(2,$d->estadosEstacion()->get());$this->assertSame(2,$d->estadosEstacion()->where('estado','servido')->count());
  $this->assertSame('servido',$d->fresh()->estado_cocina);$this->assertNotSame('entregado',$o->fresh()->estado);
  $this->patchJson('/api/servicio/detalles/'.$d->id.'/desconfirmar')->assertOk();
  $this->assertSame(2,$d->estadosEstacion()->where('estado','pendiente')->count());$this->assertSame('pendiente',$d->fresh()->estado_cocina);
 }

 public function test_rotacion_conserva_historial_y_nuevas_metas_desde_el_26(): void {
  $this->travelTo(now()->setDate(2026,11,26)->setTime(12,0));
  foreach(['2026-11-25','2026-11-26'] as $fecha)for($i=0;$i<5;$i++)$this->close($this->order(),$this->a,'mesa',$fecha.' 12:00:00');
  $service=app(ServicioLogrosService::class);$old=$service->resumen($this->a->id,'2026-11-25');$current=$service->resumen($this->a->id,'2026-11-26');
  $this->assertSame(5,$old['fichas_cerradas']);$this->assertSame(5,$current['fichas_cerradas']);
  $this->assertCount(1,$old['metas']);$this->assertSame('Brújula de Jack Sparrow',$old['metas'][0]['nombre']);
  $this->assertSame('Guantelete del Infinito',$current['metas'][0]['nombre']);$this->assertSame('TemPad de Aquel que Permanece',$current['metas'][1]['nombre']);
  $this->assertSame(range(5,45,5),array_column($current['metas'],'cantidad'));$this->assertSame('Estación Espacial Internacional',$current['metas'][7]['nombre']);$this->assertSame('Voyager 1',$current['metas'][8]['nombre']);
  $this->travelTo(now()->addDay());$history=$service->resumen($this->a->id,'2026-11-26');$this->assertCount(1,$history['metas']);$this->assertSame('Guantelete del Infinito',$history['metas'][0]['nombre']);
 }

 public function test_rotacion_de_cine_aplica_desde_su_fecha_y_preserva_la_edicion_anterior(): void
 {
  $inicio = now()->setDate(2026, 12, 3)->startOfDay();
  $anterior = $inicio->copy()->subDay()->toDateString();
  $actual = $inicio->toDateString();
  $this->travelTo($inicio);

  foreach ([$anterior, $actual] as $fecha) {
   for ($i = 0; $i < 5; $i++) {
    $this->close($this->order(), $this->a, 'mesa', $fecha.' 00:00:00');
   }
  }

  $service = app(ServicioLogrosService::class);
  $historial = $service->resumen($this->a->id, $anterior);
  $cine = $service->resumen($this->a->id, $actual);
  $this->assertSame(['Guantelete del Infinito'], array_column($historial['metas'], 'nombre'));
  $this->assertSame(range(5, 45, 5), array_column($cine['metas'], 'cantidad'));
  $this->assertSame(5.0, $cine['puntos']);
  $this->assertSame(
   ['Wilson', 'El boleto dorado', 'La bicicleta voladora', 'La capa de invisibilidad',
    'El neuralizador', 'La mochila de protones', 'El tablero de Jumanji',
    'El control remoto universal', 'La lámpara del Genio'],
   array_column($cine['metas'], 'nombre')
  );

  $this->travelTo($inicio->addDay());
  $this->assertSame(['Wilson'], array_column($service->resumen($this->a->id, $actual)['metas'], 'nombre'));
 }

 public function test_rotacion_semanal_reemplaza_solo_las_primeras_cinco_metas(): void
 {
  $inicio = now()->setDate(2026, 12, 10)->startOfDay();
  $this->travelTo($inicio);
  $ayer = $inicio->copy()->subDay()->toDateString();
  $hoy = $inicio->toDateString();
  for ($i = 0; $i < 25; $i++) {
   $this->close($this->order(), $this->a, 'mesa', $ayer.' 23:59:59');
  }

  $service = app(ServicioLogrosService::class);
  $historial = $service->resumen($this->a->id, $ayer);
  $actual = $service->resumen($this->a->id, $hoy);
  $this->assertSame(25.0, $historial['puntos']);
  $this->assertSame('El neuralizador', $historial['metas'][4]['nombre']);
  $this->assertSame(0.0, $actual['puntos']);
  $this->assertSame(range(5, 45, 5), array_column($actual['metas'], 'cantidad'));
  $this->assertSame([
   'El látigo de Indiana Jones', 'El paraguas volador de Mary Poppins', 'El Sombrero Seleccionador',
   'La kryptonita de Superman', 'La Máscara',
  ], array_column(array_slice($actual['metas'], 0, 5), 'nombre'));
  $this->assertSame(array_slice(ServicioLogrosService::METAS_CINE, 5), array_slice($actual['metas'], 5));
 }
 public function test_rotacion_del_17_de_diciembre_cambia_las_nueve_metas_y_conserva_el_historial(): void
 {
  $inicio = now()->setDate(2026, 12, 17)->startOfDay();
  for ($i = 0; $i < 45; $i++) {
   $this->close($this->order(), $this->a, 'mesa', $inicio->copy()->subSecond()->toDateTimeString());
  }
  $this->travelTo($inicio);
  $service = app(ServicioLogrosService::class);
  $anterior = $service->resumen($this->a->id, '2026-12-16');
  $actual = $service->resumen($this->a->id, '2026-12-17');
  $this->assertSame(45.0, $anterior['puntos']);
  $this->assertSame(0.0, $actual['puntos']);
  $this->assertSame('La Máscara', $anterior['metas'][4]['nombre']);
  $this->assertSame('La lámpara del Genio', $anterior['metas'][8]['nombre']);
  $this->assertSame(range(5, 45, 5), array_column($actual['metas'], 'cantidad'));
  $this->assertSame([
   'Los guantes de Rocky',
   'El ámbar del dinosaurio',
   'El escudo del Capitán América',
   'El tridente de Aquaman',
   'La Daga del Tiempo',
   'TARS',
   'La Varita de Saúco',
   'El anillo de portales',
   'La Estrella de la Muerte',
  ], array_column($actual['metas'], 'nombre'));
  $this->assertSame(array_column($actual['metas'], 'nombre'), array_column($actual['metas'], 'material'));
 }
 public function test_rotacion_del_24_preserva_los_logros_anteriores_y_los_puntos(): void
 {
  $inicio = now()->setDate(2026, 12, 24)->startOfDay();
  for ($i = 0; $i < 5; $i++) {
   $this->close($this->order(), $this->a, 'mesa', $inicio->copy()->subSecond()->toDateTimeString());
  }
  $this->travelTo($inicio);
  $service = app(ServicioLogrosService::class);
  $anterior = $service->resumen($this->a->id, '2026-12-23');
  $actual = $service->resumen($this->a->id, '2026-12-24');
  $this->assertSame(5.0, $anterior['puntos']);
  $this->assertSame('Los guantes de Rocky', $anterior['metas'][0]['nombre']);
  $this->assertSame(0.0, $actual['puntos']);
  $this->assertSame(range(5, 45, 5), array_column($actual['metas'], 'cantidad'));
  $this->assertSame([
   'La casa voladora de Up',
   'La máquina de escribir de El resplandor',
   'El Corazón del Océano',
   'El huevo de Alien',
   'El casco de Iron Man',
   'La máscara del Depredador',
   'El casco de Darth Vader',
   'El endoesqueleto T-800',
   'El monolito de 2001',
  ], array_column($actual['metas'], 'nombre'));
  $this->assertSame(array_column($actual['metas'], 'nombre'), array_column($actual['metas'], 'material'));
  $this->assertSame($actual['metas'], ServicioLogrosService::metasParaFecha('2026-12-25'));
 }


 public function test_rotacion_del_31_preserva_el_historial_y_el_escalonado(): void
 {
  $anterior = ServicioLogrosService::metasParaFecha('2026-12-30');
  $actual = ServicioLogrosService::metasParaFecha('2026-12-31');
  $this->assertSame('La casa voladora de Up', $anterior[0]['nombre']);
  $this->assertSame('El monolito de 2001', $anterior[8]['nombre']);
  $this->assertSame(range(5, 45, 5), array_column($actual, 'cantidad'));
  $this->assertSame([
   'El teléfono satelital del Espinosaurio',
   'La peonza de El origen',
   'Jar Jar Binks',
   'La máquina FLDSMDFR',
   'Isidorito Cañones',
   'La pistola del Depredador',
   'El brazo de Cobra',
   'El disco de identidad de Tron',
   'La mano del Terminator',
  ], array_column($actual, 'nombre'));
  $this->assertSame(array_column($actual, 'nombre'), array_column($actual, 'material'));
  $this->assertSame($actual, ServicioLogrosService::metasParaFecha('2027-01-01'));
 }

}
