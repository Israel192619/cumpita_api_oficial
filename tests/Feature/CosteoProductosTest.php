<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\ClienteProductoDescuento;
use App\Models\EstacionTrabajo;
use App\Models\Modificador;
use App\Models\ModificadorOpcion;
use App\Models\Orden;
use App\Models\Producto;
use App\Models\ReservaStock;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class CosteoProductosTest extends TestCase
{
    use RefreshDatabase;
    public function test_variantes_heredan_el_costo_y_el_costo_propio_es_independiente(): void
    {
        [$admin, $cajero, $cliente, $producto] = $this->escenario();
        $grupo = Modificador::create(['nombre' => 'Sabor', 'tipo' => 'unico', 'activo' => true]);
        $naranja = $grupo->opciones()->create([
            'nombre' => 'Naranja', 'precio_extra' => 0, 'activo' => true, 'maneja_stock' => true, 'stock' => 4,
        ]);
        $uva = $grupo->opciones()->create([
            'nombre' => 'Uva', 'precio_extra' => 0, 'activo' => true, 'maneja_stock' => true, 'stock' => 4,
        ]);
        $producto->update(['maneja_stock' => false, 'stock' => null]);
        $producto->opciones()->attach([$naranja->id, $uva->id]);
        $base = '/api/costos-productos/'.$producto->id;
        $opcionUrl = '/api/modificador-opciones/'.$uva->id.'/costo';
        $this->withToken(JWTAuth::fromUser($cajero))->putJson($opcionUrl, ['hereda_costo' => true])->assertForbidden();
        $this->withToken(JWTAuth::fromUser($admin))->putJson($base, ['metodo' => 'opciones', 'costo_unitario' => 2.5])
            ->assertOk()->assertJsonPath('opciones.0.costo_efectivo', '2.5000');
        $this->putJson($opcionUrl, ['hereda_costo' => false])->assertUnprocessable();
        $this->putJson($opcionUrl, ['hereda_costo' => false, 'costo_unitario' => 3])->assertOk();
        $id = (string) Str::uuid();
        $compra = ['producto_id' => $producto->id, 'opcion_id' => $naranja->id, 'cantidad' => 2, 'costo_unitario' => 4];
        $this->putJson($base.'/opciones/'.$naranja->id, ['hereda_costo' => true])->assertOk();
        $this->postJson('/api/pedidos-compra', ['id' => $id, 'estado' => 'recibido', 'lineas' => [$compra]])->assertOk();
        $this->assertSame('3.0000', $naranja->fresh()->costo_unitario);
        $ventas = [];
        foreach ([$naranja, $uva] as $opcion) {
            $ventas[] = $this->vender($cajero, $cliente, $producto, [['modificador_opcion_id' => $opcion->id, 'precio_extra' => 0]]);
        }
        $this->assertSame('2.5000', $ventas[0]->detalles()->first()->costo_unitario);
        $this->assertSame('3.0000', $ventas[1]->detalles()->first()->costo_unitario);
        $this->withToken(JWTAuth::fromUser($admin));
        $this->aplicarCambio("/api/pedidos-compra/$id", ['version' => 1, 'estado' => 'recibido', 'motivo' => 'Precio de factura',
            'lineas' => [[...$compra, 'costo_unitario' => 7]]]);
        $this->assertSame('4.0000', $naranja->fresh()->costo_unitario);
        $fecha = now()->toDateString();
        $this->getJson("/api/reportes/rentabilidad?desde=$fecha&hasta=$fecha")->assertOk()->assertJsonPath('resumen.costo', 5.5);
        $this->putJson($base, ['metodo' => 'opciones', 'costo_unitario' => 4])->assertOk();
        $this->putJson($opcionUrl, ['hereda_costo' => true])->assertOk()->assertJsonPath('hereda_costo', true);
        $ultima = $this->vender($cajero, $cliente, $producto, [['modificador_opcion_id' => $uva->id, 'precio_extra' => 0]]);
        $this->assertSame('4.0000', $ultima->detalles()->first()->costo_unitario);
        $this->assertSame('3.0000', $ventas[1]->detalles()->first()->costo_unitario);
        $sinVariante = $this->vender($cajero, $cliente, $producto);
        $this->assertSame('4.0000', $sinVariante->detalles()->first()->costo_unitario);
    }


    public function test_variante_corregida_ajusta_existencia_general_y_rentabilidad(): void
    {
        [$admin,$cajero,$cliente,$p] = $this->escenario();
        $grupo = Modificador::create(['nombre' => 'Sabor', 'tipo' => 'unico', 'activo' => true]);
        $o = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Limón', 'precio_extra' => 0, 'activo' => true, 'maneja_stock' => true, 'stock' => 4]);
        $p->opciones()->attach($o->id);
        $p->forceFill(['metodo_costo' => 'opciones'])->save();
        $o->forceFill(['costo_unitario' => 2])->save();
        $l = ['producto_id' => $p->id, 'opcion_id' => $o->id, 'cantidad' => 4, 'costo_unitario' => 4];
        $id = (string) Str::uuid();
        $base = '/api/pedidos-compra';
        $this->withToken(JWTAuth::fromUser($admin))->postJson($base, ['id' => $id, 'lineas' => [$l], 'estado' => 'recibido'])->assertOk();
        $orden = $this->vender($cajero, $cliente, $p, [['modificador_opcion_id' => $o->id, 'precio_extra' => 0]]);
        $this->withToken(JWTAuth::fromUser($admin));
        $this->aplicarCambio("$base/$id", ['version' => 1, 'estado' => 'recibido', 'motivo' => 'Factura', 'lineas' => [[...$l, 'cantidad' => 2, 'costo_unitario' => 8]]]);
        $this->assertEquals(7, $p->fresh()->stock);
        $this->assertEquals(5, $o->fresh()->stock);
        $this->assertEquals(4, $o->fresh()->costo_unitario);
        $this->assertEquals(3, $orden->detalles()->first()->costo_unitario);
        $fecha = now()->toDateString();
        $this->getJson("/api/reportes/rentabilidad?desde=$fecha&hasta=$fecha")->assertOk()->assertJsonPath('resumen.costo', 4);
        $this->travel(29)->days();
        $this->withToken(JWTAuth::fromUser($admin));
        $this->aplicarCambio("$base/$id", ['version' => 2, 'estado' => 'recibido', 'motivo' => 'Precio', 'lineas' => [$l]]);
        $this->travel(1)->days();
        $this->withToken(JWTAuth::fromUser($admin));
        $this->postJson("$base/$id/simular", ['version' => 3, 'estado' => 'recibido', 'motivo' => 'Precio', 'lineas' => [$l]])->assertConflict();
    }

    public function test_devolucion_credito_y_reembolso_a_caja_sin_duplicados(): void
    {
        [$admin,,,$p] = $this->escenario();
        $p->forceFill(['metodo_costo' => 'promedio', 'costo_unitario' => 5])->save();
        $this->withToken(JWTAuth::fromUser($admin));
        $c = Caja::create(['user_id' => $admin->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 20]);
        $base = '/api/pedidos-compra';
        $prov = $this->postJson('/api/proveedores', ['nombre' => 'Proveedor'])->assertCreated()->json('id');
        $url = $base.'/'.($id = (string) Str::uuid());
        $compra = ['id' => $id, 'proveedor_id' => $prov, 'lineas' => [['producto_id' => $p->id, 'cantidad' => 6, 'costo_unitario' => 7]]];
        $this->postJson($base, $compra + ['estado' => 'recibido'])->assertOk();
        $this->postJson($url.'/pagos', ['version' => 1, 'operacion' => (string) Str::uuid(), 'metodo' => 'externo', 'tipo' => 'pago', 'monto' => 42])->assertOk();
        $this->postJson($url.'/devoluciones', ['version' => 2, 'operacion' => (string) Str::uuid(), 'indice' => 0, 'cantidad' => 2, 'resolucion' => 'favor', 'motivo' => 'Daño'])->assertOk()->assertJsonPath('favor', 14);
        $this->assertEquals(10, $p->fresh()->stock);
        $this->assertEquals(6, $p->fresh()->costo_unitario);
        $destino = (string) Str::uuid();
        $this->postJson($base, [...$compra, 'id' => $destino])->assertOk();
        $this->getJson("$base/$destino/creditos")->assertOk()->assertJsonCount(1);
        $pago = ['version' => 1, 'operacion' => (string) Str::uuid(), 'tipo' => 'pago', 'metodo' => 'credito', 'origen' => $id, 'monto' => 10];
        for ($i = 0; $i < 2; $i++) {
            $this->postJson("$base/$destino/pagos", $pago)->assertOk()->assertJsonPath('saldo', 32);
        }
        $this->assertDatabaseCount('movimiento_cajas', 0);
        $this->postJson($url.'/pagos', ['version' => 4, 'operacion' => (string) Str::uuid(), 'metodo' => 'caja', 'caja_id' => $c->id, 'tipo' => 'reembolso', 'monto' => 4])->assertOk()->assertJsonPath('favor', 0);
        $this->assertDatabaseHas('movimiento_cajas', ['tipo' => 'INGRESO', 'monto' => 4]);
    }

    public function test_sustitucion_y_reservas_y_validacion_del_inventario_entre_simulacion_y_guardado(): void
    {
        [$admin,,,$p] = $this->escenario();
        $p->forceFill(['metodo_costo' => 'promedio', 'costo_unitario' => 5])->save();
        $otro = $p->replicate(['sku']);
        $otro->nombre = 'Otra bebida';
        $otro->save();
        $this->withToken(JWTAuth::fromUser($admin));
        $base = '/api/pedidos-compra';
        $url = $base.'/'.($id = (string) Str::uuid());
        $linea = ['producto_id' => $p->id, 'cantidad' => 6, 'costo_unitario' => 7];
        $this->postJson($base, ['id' => $id, 'lineas' => [$linea]])->assertOk();
        $this->aplicarCambio($url, ['version' => 1, 'estado' => 'pendiente', 'lineas' => [[...$linea, 'cantidad' => 3]]]);
        $this->assertEquals(6, $p->fresh()->stock);
        $this->assertEquals(5, $p->fresh()->costo_unitario);
        $this->aplicarCambio($url, ['version' => 2, 'estado' => 'recibido']);
        $datos = ['version' => 3, 'estado' => 'recibido', 'motivo' => 'Cambio', 'lineas' => [[...$linea, 'producto_id' => $otro->id]]];
        $vista = $this->postJson($url.'/simular', $datos)->assertOk();
        $p->refresh()->decrement('stock', 1);
        $this->patchJson($url, $datos + ['huella' => $vista->json('huella')])->assertConflict();
        $this->assertEquals(6, $otro->fresh()->stock);
        $res = ReservaStock::create(['producto_id' => $p->id, 'cantidad' => 6, 'usuario_id' => $admin->id, 'sesion_id' => (string) Str::uuid(), 'expira_en' => now()->addMinute()]);
        $this->postJson($url.'/simular', $datos)->assertUnprocessable();
        $res->delete();
        $this->aplicarCambio($url, $datos);
        $this->assertEquals(5, $p->fresh()->stock);
        $this->assertEquals(5, $p->fresh()->costo_unitario);
        $this->assertEquals(12, $otro->fresh()->stock);
        $this->assertEquals(6, $otro->fresh()->costo_unitario);
        $otro->refresh()->decrement('stock', 9);
        $this->postJson($url.'/simular', ['version' => 4, 'estado' => 'cancelado', 'motivo' => 'Error'])->assertUnprocessable();
    }

    private function aplicarCambio(string $url, array $datos)
    {
        $datos['operacion'] = (string) Str::uuid();
        $vista = $this->postJson($url.'/simular', $datos)->assertOk();

        return $this->patchJson($url, $datos + ['huella' => $vista->json('huella')])->assertOk();
    }

    public function test_corregir_reconstruye_venta_y_otra_entrada_sin_modificar_la_venta_original(): void
    {
        [$admin,$cajero,$cliente,$p] = $this->escenario();
        $p->forceFill(['metodo_costo' => 'promedio', 'costo_unitario' => 5])->save();
        $base = '/api/pedidos-compra';
        $l = ['producto_id' => $p->id, 'cantidad' => 6, 'costo_unitario' => 7];
        $url = $base.'/'.($id = (string) Str::uuid());
        $this->withToken(JWTAuth::fromUser($admin))->postJson($base, ['id' => $id, 'lineas' => [$l], 'estado' => 'recibido'])->assertOk();
        $venta = $this->vender($cajero, $cliente, $p);
        $this->withToken(JWTAuth::fromUser($admin))->postJson($base, ['id' => (string) Str::uuid(), 'lineas' => [[...$l, 'cantidad' => 1, 'costo_unitario' => 8]], 'estado' => 'recibido'])->assertOk();
        $d = ['estado' => 'recibido', 'motivo' => 'Error de factura', 'version' => 1, 'lineas' => [[...$l, 'costo_unitario' => 9]]];
        $this->aplicarCambio($url, $d)->assertJsonPath('version', 2);
        $this->assertEquals(12, $p->fresh()->stock);
        $this->assertEquals(7.0833, $p->fresh()->costo_unitario);
        $this->assertEquals(6, $venta->detalles()->first()->costo_unitario);
        $this->assertEquals(7, $venta->detalles()->first()->costo_revisado);
        $this->postJson($url.'/simular', $d)->assertConflict();
        $this->aplicarCambio($url, ['estado' => 'cancelado', 'motivo' => 'Duplicada', 'version' => 2]);
        $this->assertEquals(6, $p->fresh()->stock);
        $this->assertEquals(5.5, $p->fresh()->costo_unitario);
        $this->assertEquals(5, $venta->detalles()->first()->costo_revisado);
    }

    public function test_pagos_anticipos_limite_y_caja(): void
    {
        [$admin,,$cliente,$p] = $this->escenario();
        $p->forceFill(['metodo_costo' => 'promedio', 'costo_unitario' => 5])->save();
        $this->withToken(JWTAuth::fromUser($admin));
        $c = Caja::create(['user_id' => $admin->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 20]);
        $base = '/api/pedidos-compra';
        $url = $base.'/'.($id = (string) Str::uuid());
        $this->postJson($base, ['id' => $id, 'lineas' => [['producto_id' => $p->id, 'cantidad' => 6, 'costo_unitario' => 7]]])->assertOk();
        $this->getJson($base.'/cajas')->assertOk()->assertJsonCount(1);
        $d = ['version' => 1, 'operacion' => (string) Str::uuid(), 'tipo' => 'pago', 'metodo' => 'caja', 'monto' => 10, 'caja_id' => $c->id];
        $this->postJson($url.'/pagos', [...$d, 'monto' => 21])->assertUnprocessable();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($url.'/pagos', $d)->assertOk()->assertJsonPath('pago', 'parcial');
        }
        $this->assertDatabaseCount('movimiento_cajas', 1);
        $this->assertEquals(6, $p->fresh()->stock);
        $this->travel(45)->days();
        $this->withToken(JWTAuth::fromUser($admin));
        $this->aplicarCambio($url, ['estado' => 'recibido', 'version' => 2]);
        $this->travel(30)->days();
        $this->withToken(JWTAuth::fromUser($admin));
        $this->patchJson($url, ['estado' => 'cancelado', 'version' => 3, 'motivo' => 'Error'])->assertConflict();
        $this->postJson($url.'/pagos', [...$d, 'version' => 3, 'operacion' => (string) Str::uuid(), 'metodo' => 'qr', 'monto' => 32])->assertOk()->assertJsonPath('pago', 'pagado');
        $this->getJson($base.'?pago=pagado')->assertOk()->assertJsonPath('data.0.editable', false);
        $this->getJson($url.'/historial')->assertOk()->assertJsonCount(4);
        $this->assertDatabaseCount('movimiento_cajas', 1);
    }

    public function test_el_subtotal_de_factura_se_conserva_y_solo_las_recepciones_crean_habituales(): void
    {
        [$admin, , , $producto] = $this->escenario();
        $this->withToken(JWTAuth::fromUser($admin));
        $proveedorId = $this->postJson('/api/proveedores', ['nombre' => 'Proveedor habitual'])->assertCreated()->json('id');
        $this->putJson('/api/costos-productos/'.$producto->id, ['metodo' => 'promedio', 'costo_unitario' => 5])->assertOk();
        $url = '/api/proveedores/'.$proveedorId.'/productos';
        $pedido = [
            'id' => (string) Str::uuid(),
            'proveedor_id' => $proveedorId,
            'lineas' => [['producto_id' => $producto->id, 'cantidad' => 12, 'costo_unitario' => 5, 'subtotal' => 61.01]],
        ];
        $this->postJson('/api/pedidos-compra', $pedido)->assertOk()
            ->assertJsonPath('lineas.0.subtotal', 61.01)->assertJsonPath('lineas.0.costo_unitario', 5.0842);
        $this->postJson('/api/pedidos-compra', $pedido)->assertOk();
        $this->getJson($url)->assertOk()->assertExactJson([]);
        $this->patchJson('/api/pedidos-compra/'.$pedido['id'], ['estado' => 'recibido'])->assertOk();
        $this->getJson($url)->assertOk()->assertExactJson([$producto->id]);
        $this->getJson('/api/costos-productos')->assertOk()->assertJsonPath('compras.0.subtotal', 61.01);
        $this->assertSame('5.0561', $producto->fresh()->costo_unitario);
    }

    public function test_proveedor_se_puede_crear_y_vincular_a_pedidos_y_recepciones(): void
    {
        [$admin, $cajero, , $producto] = $this->escenario();
        $url = '/api/proveedores';
        $datos = ['nombre' => 'Distribuidora Sur', 'contacto' => 'María', 'telefono' => '70001234'];
        $this->withToken(JWTAuth::fromUser($cajero))->postJson($url, $datos)->assertForbidden();
        $this->withToken(JWTAuth::fromUser($admin));
        $proveedorId = $this->postJson($url, $datos)->assertCreated()->json('id');
        $this->postJson($url, $datos)->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonPath('0.contacto', 'María');

        $this->putJson('/api/costos-productos/'.$producto->id, ['metodo' => 'promedio', 'costo_unitario' => 5])->assertOk();
        $pedido = [
            'id' => (string) Str::uuid(),
            'proveedor_id' => $proveedorId,
            'referencia' => 'FAC-123',
            'lineas' => [['producto_id' => $producto->id, 'cantidad' => 2, 'costo_unitario' => 6]],
        ];
        $this->postJson('/api/pedidos-compra', $pedido)->assertOk()->assertJsonPath('proveedor_nombre', 'Distribuidora Sur');
        $this->postJson('/api/pedidos-compra', [...$pedido, 'proveedor_id' => null])->assertConflict();

        $this->putJson($url.'/'.$proveedorId, ['nombre' => 'Distribuidora Nueva'])->assertOk();
        $this->postJson('/api/pedidos-compra', $pedido)->assertOk()->assertJsonPath('proveedor_nombre', 'Distribuidora Sur');
        $this->patchJson('/api/pedidos-compra/'.$pedido['id'], ['estado' => 'recibido'])->assertOk();
        $this->assertDatabaseHas('ajustes_stock', ['proveedor_id' => $proveedorId, 'cantidad' => 2]);

        $this->postJson('/api/costos-productos/'.$producto->id.'/compras', [
            'operacion_id' => (string) Str::uuid(), 'proveedor_id' => $proveedorId, 'cantidad' => 3, 'costo_unitario' => 6,
        ])->assertOk();
        $this->assertDatabaseHas('ajustes_stock', ['proveedor_id' => $proveedorId, 'cantidad' => 3]);
    }

    public function test_pedido_pendiente_solo_actualiza_stock_y_promedio_una_vez_al_recibir(): void
    {
        [$admin, $cajero, , $producto] = $this->escenario();
        $producto->update(['stock' => 5]);
        $segundo = $producto->replicate(['sku']);
        $segundo->nombre = 'Segunda bebida';
        $segundo->save();
        $url = '/api/pedidos-compra';
        $datos = [
            'id' => (string) Str::uuid(),
            'referencia' => 'Distribuidor',
            'lineas' => [
                ['producto_id' => $producto->id, 'cantidad' => 5, 'costo_unitario' => 7],
                ['producto_id' => $segundo->id, 'cantidad' => 10, 'costo_unitario' => 3],
            ],
        ];
        $this->withToken(JWTAuth::fromUser($cajero))->postJson($url, $datos)->assertForbidden();
        $this->withToken(JWTAuth::fromUser($admin));
        foreach ([$producto, $segundo] as $item) {
            $this->putJson('/api/costos-productos/'.$item->id, ['metodo' => 'promedio', 'costo_unitario' => 5])->assertOk();
        }

        $this->postJson($url, $datos)->assertOk()->assertJsonPath('estado', 'pendiente');
        $this->postJson($url, $datos)->assertOk()->assertJsonPath('estado', 'pendiente');
        $this->getJson($url.'?estado=pendiente')->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseCount('ajustes_stock', 0);
        $this->assertSame(5, $producto->fresh()->stock);

        $rutaPedido = $url.'/'.$datos['id'];
        $segundo->update(['activo' => false]);
        $this->patchJson($rutaPedido, ['estado' => 'recibido'])->assertUnprocessable();
        $this->assertDatabaseCount('ajustes_stock', 0);
        $this->assertSame(5, $producto->fresh()->stock);

        $segundo->update(['activo' => true]);
        $this->patchJson($rutaPedido, ['estado' => 'recibido'])->assertOk()->assertJsonPath('estado', 'recibido');
        $this->patchJson($rutaPedido, ['estado' => 'recibido'])->assertOk();
        $this->patchJson($rutaPedido, ['estado' => 'cancelado'])->assertConflict();
        $this->assertSame(10, $producto->fresh()->stock);
        $this->assertSame('6.0000', $producto->fresh()->costo_unitario);
        $this->assertSame(15, $segundo->fresh()->stock);
        $this->assertSame('3.6667', $segundo->fresh()->costo_unitario);
        $this->assertDatabaseCount('ajustes_stock', 2);

        $datos['id'] = (string) Str::uuid();
        $this->postJson($url, $datos)->assertOk();
        $this->patchJson($url.'/'.$datos['id'], ['estado' => 'cancelado', 'motivo' => 'Duplicado'])->assertOk();
        $this->patchJson($url.'/'.$datos['id'], ['estado' => 'recibido'])->assertConflict();
        $this->assertDatabaseCount('ajustes_stock', 2);
    }

    public function test_calcular_aplicar_y_quitar_sin_revalorizar_inventario(): void
    {
        [$admin, $cajero, $cliente, $producto] = $this->escenario();
        $url = '/api/costos-productos/'.$producto->id;
        $this->withToken(JWTAuth::fromUser($cajero))->putJson($url.'/calculo', [])->assertForbidden();
        $version = $this->withToken(JWTAuth::fromUser($admin))->getJson($url)->assertOk()->json('version_costos');
        $datos = [
            'accion' => 'guardar', 'version' => $version,
            'calculo' => [
                'tipo' => 'bebida', 'rinde' => 10, 'merma' => 2, 'ml' => 250, 'envase' => 0.5,
                'partes' => [
                    ['nombre' => 'Azúcar', 'precio' => 40, 'compra' => 5000, 'uso' => 600, 'unidad' => 'g'],
                    ['nombre' => 'Otros', 'precio' => 35.2, 'compra' => 1, 'uso' => 1, 'unidad' => 'ud'],
                ],
            ],
        ];
        $invalido = $datos;
        $invalido['calculo']['merma'] = 10;
        $this->putJson($url.'/calculo', $invalido)->assertUnprocessable();
        $guardado = $this->putJson($url.'/calculo', $datos)->assertOk()->assertJsonPath('costo_unitario', null);
        $this->putJson($url.'/calculo', $datos)->assertConflict();
        $datos['version'] = $guardado->json('version_costos');
        $datos['accion'] = 'aplicar';
        $aplicado = $this->putJson($url.'/calculo', $datos)->assertOk()->assertJsonPath('costo_unitario', '1.7500');
        $this->putJson($url.'/calculo', ['accion' => 'quitar', 'version' => $aplicado->json('version_costos')])
            ->assertOk()->assertJsonPath('calculo', null)->assertJsonPath('costo_unitario', '1.7500');
        $promedio = $this->putJson($url, ['metodo' => 'promedio', 'costo_unitario' => 5])->assertOk();
        $datos['version'] = $promedio->json('version_costos');
        $this->putJson($url.'/calculo', $datos)->assertUnprocessable();
        $datos['accion'] = 'guardar';
        $this->putJson($url.'/calculo', $datos)->assertOk()->assertJsonPath('costo_unitario', '5.0000')
            ->assertJsonPath('metodo', 'promedio')->assertJsonPath('stock', $producto->stock);
        $this->assertDatabaseCount('ajustes_stock', 0);
    }

    public function test_compra_recalcula_solo_las_ventas_nuevas_y_el_reintento_no_duplica_stock(): void
    {
        [$admin, $cajero, $cliente, $producto] = $this->escenario();
        $url = '/api/costos-productos/'.$producto->id;
        $this->withToken(JWTAuth::fromUser($cajero))->getJson($url)->assertForbidden();
        $sinCosto = $this->vender($cajero, $cliente, $producto);
        $this->assertNull($sinCosto->detalles()->first()->costo_unitario);

        $this->withToken(JWTAuth::fromUser($admin))->putJson($url, ['metodo' => 'promedio', 'costo_unitario' => 5])->assertOk();
        $primera = $this->vender($cajero, $cliente, $producto);
        $this->assertSame('5.0000', $primera->detalles()->first()->costo_unitario);
        $compra = ['operacion_id' => (string) Str::uuid(), 'cantidad' => 6, 'costo_unitario' => 6];
        $this->withToken(JWTAuth::fromUser($admin))->postJson($url.'/compras', $compra)->assertOk()->assertJsonPath('costo_unitario', '5.6000');
        $this->postJson($url.'/compras', $compra)->assertOk()->assertJsonPath('stock', 10);
        $this->postJson($url.'/compras', [...$compra, 'cantidad' => 7])->assertConflict();
        $this->assertDatabaseCount('ajustes_stock', 1);

        $segunda = $this->vender($cajero, $cliente, $producto);
        $this->assertSame('5.6000', $segunda->detalles()->first()->costo_unitario);
        $detalle = $primera->detalles()->first();
        $this->putJson('/api/ordenes/'.$primera->id, ['expected_version' => $primera->version, 'items' => [[
            'orden_detalle_id' => $detalle->id, 'producto_id' => $producto->id, 'cantidad' => 1, 'precio_unitario' => 10, 'nota' => 'SIN HIELO',
        ]]])->assertOk();
        $this->assertSame('5.0000', $detalle->fresh()->costo_unitario);
        $fecha = now()->toDateString();
        $this->withToken(JWTAuth::fromUser($admin))->getJson("/api/reportes/rentabilidad?desde=$fecha&hasta=$fecha")
            ->assertOk()->assertJsonPath('resumen.unidades_vendidas', 3)->assertJsonPath('resumen.unidades_sin_costo', 1)
            ->assertJsonPath('resumen.total_generado', 30)->assertJsonPath('resumen.venta_con_costo', 20)
            ->assertJsonPath('resumen.costo', 10.6)->assertJsonPath('resumen.ganancia', 9.4)->assertJsonPath('resumen.margen', 47);
    }

    public function test_receta_captura_el_costo_por_porcion_y_considera_descuento_y_cancelacion(): void
    {
        [$admin, $cajero, $cliente, $producto] = $this->escenario();
        $producto->update(['precio' => 60]);
        $this->withToken(JWTAuth::fromUser($admin))->putJson('/api/costos-productos/'.$producto->id, ['metodo' => 'receta', 'receta' => [
            ['nombre' => 'Pescado', 'costo' => 300, 'porciones' => 8], ['nombre' => 'Guarnición', 'costo' => 20, 'porciones' => 8],
        ]])->assertOk()->assertJsonPath('costo_unitario', '40.0000');
        ClienteProductoDescuento::create(['cliente_id' => $cliente->id, 'producto_id' => $producto->id, 'tipo' => 'monto', 'valor' => 5, 'activo' => true]);
        $orden = $this->vender($cajero, $cliente, $producto);
        $cancelada = $this->vender($cajero, $cliente, $producto);
        $cancelada->update(['estado' => 'cancelado']);

        $this->assertSame('40.0000', $orden->detalles()->first()->costo_unitario);
        $fecha = now()->toDateString();
        $this->withToken(JWTAuth::fromUser($admin))->getJson("/api/reportes/rentabilidad?desde=$fecha&hasta=$fecha")
            ->assertOk()->assertJsonPath('resumen.unidades_vendidas', 1)->assertJsonPath('resumen.total_generado', 55)
            ->assertJsonPath('resumen.ganancia', 15)->assertJsonPath('resumen.margen', 27.27);
    }

    public function test_compra_por_sabor_aumenta_el_inventario_general_y_captura_el_costo_una_vez(): void
    {
        [$admin, $cajero, $cliente, $producto] = $this->escenario();
        $grupo = Modificador::create(['nombre' => 'Sabor', 'tipo' => 'unico', 'activo' => true]);
        $opcion = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Durazno', 'precio_extra' => 0, 'activo' => true, 'maneja_stock' => true, 'stock' => 4]);
        $producto->opciones()->attach($opcion->id);
        $url = '/api/costos-productos/'.$producto->id;
        $this->withToken(JWTAuth::fromUser($admin))->putJson($url, ['metodo' => 'opciones'])->assertOk();
        $this->putJson($url.'/opciones/'.$opcion->id, ['costo_unitario' => 5])->assertOk();
        $this->postJson($url.'/compras', ['operacion_id' => (string) Str::uuid(), 'opcion_id' => $opcion->id,
            'cantidad' => 6, 'costo_unitario' => 6])->assertOk()->assertJsonPath('stock', 12)->assertJsonPath('opciones.0.stock', 10);
        $orden = $this->vender($cajero, $cliente, $producto, [['modificador_opcion_id' => $opcion->id, 'precio_extra' => 0]]);
        $this->assertSame('5.6000', $orden->detalles()->first()->costo_unitario);
        $this->assertSame(11, $producto->fresh()->stock);
        $this->assertSame(9, $opcion->fresh()->stock);

        $otroSabor = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Manzana', 'precio_extra' => 0, 'activo' => true, 'maneja_stock' => true, 'stock' => 3]);
        $producto->opciones()->attach($otroSabor->id);
        $this->withToken(JWTAuth::fromUser($admin))->putJson($url.'/opciones/'.$otroSabor->id, ['costo_unitario' => 8])->assertOk();
        $this->postJson($url.'/compras', ['operacion_id' => (string) Str::uuid(), 'opcion_id' => $opcion->id, 'cantidad' => 1, 'costo_unitario' => 10])->assertOk();
        $detalle = $orden->detalles()->first();
        $this->withToken(JWTAuth::fromUser($cajero))->putJson('/api/ordenes/'.$orden->id, ['expected_version' => $orden->version, 'items' => [[
            'orden_detalle_id' => $detalle->id, 'producto_id' => $producto->id, 'cantidad' => 1, 'precio_unitario' => 10,
            'modificadores' => [['modificador_opcion_id' => $otroSabor->id, 'precio_extra' => 0]],
        ]]])->assertOk();
        $this->assertSame('8.0000', $detalle->fresh()->costo_unitario);
        $this->assertSame('6.0000', $opcion->fresh()->costo_unitario);
        $this->assertSame(11, $opcion->fresh()->stock);
        $this->assertSame(2, $otroSabor->fresh()->stock);
        $this->assertSame(12, $producto->fresh()->stock);
    }

    private function escenario(): array
    {
        Event::fake();
        $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
        $cajero = User::factory()->create(['role_id' => Role::create(['nombre' => 'Cajero'])->id]);
        $cliente = Cliente::create(['nombre' => 'Cliente de prueba']);
        $categoria = Categoria::create(['nombre' => 'Pruebas']);
        $estacion = EstacionTrabajo::create(['nombre' => 'Cocina', 'codigo' => 'COCINA', 'activa' => true, 'orden' => 1]);
        $producto = Producto::create(['categoria_id' => $categoria->id, 'estacion_id' => $estacion->id,
            'nombre' => 'Producto de prueba', 'precio' => 10, 'activo' => true, 'maneja_stock' => true, 'stock' => 6]);

        return [$admin, $cajero, $cliente, $producto];
    }

    private function vender(User $cajero, Cliente $cliente, Producto $producto, array $opciones = []): Orden
    {
        $respuesta = $this->withToken(JWTAuth::fromUser($cajero))->postJson('/api/ordenes', [
            'cliente_id' => $cliente->id, 'tipo_orden' => 'dine-in', 'subtotal' => (float) $producto->precio,
            'total' => (float) $producto->precio, 'items' => [['producto_id' => $producto->id,
                'cantidad' => 1, 'precio_unitario' => (float) $producto->precio, 'modificadores' => $opciones]],
        ])->assertCreated()->assertJsonMissingPath('orden.detalles.0.costo_unitario');

        return Orden::findOrFail($respuesta->json('orden.id'));
    }
}
