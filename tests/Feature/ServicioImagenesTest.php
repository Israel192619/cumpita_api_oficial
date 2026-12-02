<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Event,Queue};
use App\Models\{Orden,OrdenDetalle,Producto,Categoria,Role,User};
use Tymon\JWTAuth\Facades\JWTAuth;

class ServicioImagenesTest extends TestCase
{
 use RefreshDatabase;
 public function test_imagen_y_producto_identifican_fichas_activas_entregadas_y_preordenes(): void
 {
  Event::fake(); Queue::fake();
  $user=User::factory()->create(['role_id'=>Role::create(['nombre'=>'Mesero'])->id]);
  $category=Categoria::create(['nombre'=>'Pescados']);
  $photo=Producto::create(['nombre'=>'Pescado','categoria_id'=>$category->id,'precio'=>50,'imagen'=>'productos/pescado.jpg']);
  $missing=Producto::create(['nombre'=>'Sin foto','categoria_id'=>$category->id,'precio'=>10]);
  foreach (['normal','entregado','preorden'] as $index=>$type) {
   $order=Orden::create(['user_id'=>$user->id,'mesero_id'=>$user->id,'numero_orden'=>$index+1,'tipo_orden'=>'dine-in','tipo_flujo'=>$type==='preorden'?'preorden':'normal','estado_preorden'=>$type==='preorden'?'programada':null,'fecha_programada'=>$type==='preorden'?now()->addHour():null,'estado'=>$type==='entregado'?'entregado':'pendiente','entregada_en'=>$type==='entregado'?now():null,'estado_pago'=>'pendiente','subtotal'=>60,'total'=>60]);
   foreach([$photo,$missing] as $product) OrdenDetalle::create(['orden_id'=>$order->id,'producto_id'=>$product->id,'cantidad'=>1,'precio_unitario'=>$product->precio,'destino_entrega'=>'mesa','estado_cocina'=>'pendiente']);
  }
  $response=$this->withToken(JWTAuth::fromUser($user))->getJson('/api/servicio/fichas')->assertOk();
  foreach(['mis_fichas','mis_entregadas','preordenes_programadas'] as $section) {
   $items=collect($response->json($section.'.0.detalles'))->keyBy('producto_id');
   $this->assertSame('/storage/productos/pescado.jpg',$items[$photo->id]['imagen_url']);
   $this->assertNull($items[$missing->id]['imagen_url']);
  }
  $this->assertDatabaseCount('ordenes',3);
 }
}
