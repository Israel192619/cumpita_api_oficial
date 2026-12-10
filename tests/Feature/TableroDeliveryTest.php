<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\HistorialCambioOrden;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class TableroDeliveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_tablero_es_privado_e_incluye_entregas_y_ubicaciones_persistentes(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $noSeleccionado = $this->usuario('Mesero');
        $pedido = $this->pedido($mesero, ['estado' => 'entregado']);
        $ajeno = $this->pedido($otro);
        $mixto = $this->pedido($otro);
        $producto = DB::table('orden_detalles')->where('orden_id', $mixto)->value('producto_id');
        DB::table('orden_detalles')->insert(['orden_id' => $mixto, 'producto_id' => $producto, 'destino_entrega' => 'mesa']);
        DB::table('orden_servicio_asignaciones')->insert(['orden_id' => $mixto, 'destino_entrega' => 'delivery', 'mesero_id' => $mesero->id]);
        $this->pedido($mesero, ['estado' => 'cancelado']);

        $url = '/api/servicio/delivery?fecha='.today()->toDateString();
        $this->getJson($url)->assertUnauthorized();
        $this->ingresar($noSeleccionado);
        $this->getJson($url)->assertForbidden();
        $this->ingresar($mesero);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'pedidos')->assertJsonPath('pedidos.0.cliente', 'Cliente de prueba')
            ->assertJsonFragment(['id' => $mixto])->assertJsonMissing(['id' => $ajeno]);
        $this->postJson('/api/servicio/delivery/ubicaciones', ['nombre' => 'Centro'])->assertCreated();
        $centro = DB::table('servicio_delivery_ubicaciones')->where('mesero_id', $mesero->id)->value('id');
        $this->patchJson("/api/servicio/delivery/tarjetas/$pedido", ['ubicacion_id' => $centro])->assertNoContent();
        $this->patchJson("/api/servicio/delivery/tarjetas/$pedido", ['platos_devueltos' => true])->assertNoContent();
        $this->getJson($url)->assertJsonPath('pedidos.0.ubicacion_id', $centro)->assertJsonPath('pedidos.0.platos_devueltos', true);
        $this->patchJson("/api/servicio/delivery/tarjetas/$pedido", ['ubicacion_id' => null])->assertNoContent();
        $this->getJson($url)->assertJsonPath('pedidos.0.ubicacion_id', null)->assertJsonPath('pedidos.0.platos_devueltos', true);
        $this->patchJson("/api/servicio/delivery/tarjetas/$ajeno", ['platos_devueltos' => true])->assertForbidden();
        $this->ingresar($otro);
        $this->patchJson("/api/servicio/delivery/tarjetas/$ajeno", ['ubicacion_id' => $centro])->assertUnprocessable();
        $this->getJson("/api/servicio/delivery/tarjetas/$mixto/cobro")->assertForbidden();
    }

    public function test_productos_agrupa_cantidades_y_excluye_otro_destino_del_mismo_pedido(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $pedido = $this->pedido($otro);
        $detalle = DB::table('orden_detalles')->where('orden_id', $pedido)->first();
        DB::table('orden_detalles')->insert([
            ['orden_id' => $pedido, 'producto_id' => $detalle->producto_id, 'destino_entrega' => 'delivery', 'cantidad' => 2],
            ['orden_id' => $pedido, 'producto_id' => $detalle->producto_id, 'destino_entrega' => 'mesa', 'cantidad' => 4],
        ]);
        DB::table('orden_servicio_asignaciones')->insert(['orden_id' => $pedido, 'destino_entrega' => 'delivery', 'mesero_id' => $mesero->id]);
        HistorialCambioOrden::create([
            'orden_id' => $pedido, 'orden_detalle_id' => $detalle->id, 'user_id' => $mesero->id,
            'tipo_cambio' => 'estado_cambiado', 'datos_nuevo' => ['origen' => 'colaboracion_servicio', 'accion' => 'entregar'],
        ]);

        $url = "/api/servicio/delivery/tarjetas/$pedido/productos";
        $this->getJson($url)->assertUnauthorized();
        $this->ingresar($otro);
        $this->getJson($url)->assertForbidden();
        $this->ingresar($mesero);
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
            'cantidad' => 3, 'entregadas' => 1,
            'productos' => [['id' => $detalle->producto_id, 'nombre' => 'Almuerzo', 'cantidad' => 3, 'entregadas' => 1]],
        ]);
    }

    public function test_sincronizar_es_idempotente_y_un_reintento_no_revierte_cambios_posteriores(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $pedido = $this->pedido($mesero);
        $url = '/api/servicio/delivery/sincronizar';
        $this->ingresar($mesero);
        $ubicacion = ['id' => (string) Str::uuid(), 'tipo' => 'ubicacion', 'nombre' => 'Centro'];
        $centro = $this->postJson($url, $ubicacion)->assertOk()->json('ubicacion.id');
        $this->postJson($url, $ubicacion)->assertOk()->assertJsonPath('ubicacion.id', $centro);
        $this->postJson($url, [...$ubicacion, 'id' => (string) Str::uuid()])->assertOk()->assertJsonPath('ubicacion.id', $centro);
        $this->postJson($url, ['id' => (string) Str::uuid(), 'tipo' => 'mover', 'orden_id' => $pedido, 'ubicacion_id' => $centro])->assertOk();
        $comentario = ['id' => (string) Str::uuid(), 'tipo' => 'comentario', 'orden_id' => $pedido, 'texto' => 'Recoger dos platos.'];
        $this->postJson($url, $comentario)->assertOk();
        $this->postJson($url, $comentario)->assertOk();
        $this->postJson($url, [...$comentario, 'texto' => 'Otro comentario'])->assertConflict();
        $platos = ['id' => (string) Str::uuid(), 'tipo' => 'platos', 'orden_id' => $pedido, 'platos_devueltos' => true];
        $this->postJson($url, $platos)->assertOk();
        $this->postJson($url, [...$platos, 'id' => (string) Str::uuid(), 'platos_devueltos' => false])->assertOk();
        $this->postJson($url, $platos)->assertOk();

        $this->getJson('/api/servicio/delivery?fecha='.today()->toDateString())->assertOk()
            ->assertJsonPath('pedidos.0.platos_devueltos', false)->assertJsonPath('pedidos.0.ubicacion_id', $centro)
            ->assertJsonPath('pedidos.0.comentarios.0.texto', $comentario['texto'])
            ->assertJsonPath('pedidos.0.resumen_productos.cantidad', 1);
        $this->assertDatabaseCount('servicio_delivery_comentarios', 1);
        $this->assertDatabaseCount('servicio_delivery_ubicaciones', 1);
        $this->ingresar($otro);
        $this->postJson($url, $comentario)->assertForbidden();
    }

    public function test_ordena_tarjetas_dentro_de_una_ubicacion_y_conserva_el_orden_al_reintentar(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $primero = $this->pedido($mesero);
        $segundo = $this->pedido($mesero);
        $tercero = $this->pedido($mesero);
        $fecha = today()->toDateString();
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/sincronizar';
        $tablero = '/api/servicio/delivery?fecha='.$fecha;
        $centro = $this->postJson($url, ['id' => (string) Str::uuid(), 'tipo' => 'ubicacion', 'nombre' => 'Centro'])
            ->assertOk()->json('ubicacion.id');
        $this->patchJson("/api/servicio/delivery/tarjetas/$primero", ['ubicacion_id' => $centro])->assertNoContent();
        $this->patchJson("/api/servicio/delivery/tarjetas/$segundo", ['ubicacion_id' => $centro])->assertNoContent();
        $this->patchJson("/api/servicio/delivery/tarjetas/$tercero", ['platos_devueltos' => true])->assertNoContent();

        $mover = ['id' => (string) Str::uuid(), 'tipo' => 'ordenar', 'orden_id' => $tercero,
            'ubicacion_id' => $centro, 'antes_de' => $segundo, 'fecha' => $fecha];
        $this->postJson($url, $mover)->assertOk();
        $orden = fn () => array_column($this->getJson($tablero)->assertOk()->json('pedidos'), 'id');
        $this->assertSame([$primero, $tercero, $segundo], $orden());

        $this->postJson($url, [...$mover, 'id' => (string) Str::uuid(), 'antes_de' => $primero])->assertOk();
        $this->postJson($url, $mover)->assertOk();
        $this->assertSame([$tercero, $primero, $segundo], $orden());
        $this->assertDatabaseHas('servicio_delivery_tarjetas', ['orden_id' => $tercero,
            'ubicacion_id' => $centro, 'platos_devueltos' => true]);
    }

    public function test_renombrar_mantiene_la_ubicacion_y_respeta_su_propietario(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $pedido = $this->pedido($mesero);
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/sincronizar';
        $ubicacion = ['id' => (string) Str::uuid(), 'tipo' => 'ubicacion', 'nombre' => 'Centro'];
        $centro = $this->postJson($url, $ubicacion)->assertOk()->json('ubicacion.id');
        $this->postJson($url, [...$ubicacion, 'id' => (string) Str::uuid(), 'nombre' => 'Norte'])->assertOk();
        $this->patchJson("/api/servicio/delivery/tarjetas/$pedido", ['ubicacion_id' => $centro])->assertNoContent();

        $renombrar = ['id' => (string) Str::uuid(), 'tipo' => 'renombrar', 'ubicacion_id' => $centro, 'nombre' => 'Centro histórico'];
        $this->postJson($url, [...$renombrar, 'nombre' => 'Norte'])->assertUnprocessable();
        $this->postJson($url, $renombrar)->assertOk();
        $this->postJson($url, $renombrar)->assertOk();
        $this->assertDatabaseHas('servicio_delivery_ubicaciones', ['id' => $centro, 'nombre' => 'Centro histórico']);
        $this->assertDatabaseHas('servicio_delivery_tarjetas', ['orden_id' => $pedido, 'ubicacion_id' => $centro]);

        $this->ingresar($otro);
        $this->postJson($url, $renombrar)->assertNotFound();
    }

    public function test_cobro_registra_parcial_y_efectivo_en_la_caja_configurada_sin_duplicar(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $admin = $this->usuario('Administrador');
        $cajero = $this->usuario('Cajero');
        $pedido = $this->pedido($mesero);

        $this->ingresar($mesero);
        $url = "/api/servicio/delivery/tarjetas/$pedido/cobro";
        $efectivo = ['saldo_esperado' => 50, 'metodo_pago' => 'efectivo', 'monto_recibido' => 20];
        $this->getJson($url)->assertOk()->assertJsonPath('efectivo_habilitado', false);
        $this->postJson($url, $efectivo)->assertUnprocessable();
        $this->postJson($url, [...$efectivo, 'metodo_pago' => 'qr', 'monto_recibido' => 51])->assertUnprocessable();
        $this->postJson($url, [...$efectivo, 'metodo_pago' => 'qr', 'tipo_pago' => 'devolucion'])->assertUnprocessable();
        $this->postJson($url, [...$efectivo, 'metodo_pago' => 'qr'])->assertCreated()->assertJsonPath('saldo_pendiente', 30);
        $this->getJson('/api/servicio/delivery?fecha='.today()->toDateString())->assertJsonPath('pedidos.0.pago', 'parcial');
        $this->postJson($url, [...$efectivo, 'metodo_pago' => 'qr'])->assertConflict();
        $this->postJson('/api/pagos-ordenes', ['id_orden' => $pedido, 'tipo_pago' => 'pago', ...$efectivo])->assertForbidden();

        $this->ingresar($admin);
        $this->putJson('/api/configuracion', ['servicio' => ['caja_delivery_responsable_id' => $mesero->id]])->assertUnprocessable();
        $this->putJson('/api/configuracion', ['servicio' => ['caja_delivery_responsable_id' => $cajero->id]])
            ->assertOk()->assertJsonPath('servicio.caja_delivery_responsable_id', $cajero->id);
        $caja = Caja::create(['user_id' => $cajero->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 50]);
        $this->ingresar($mesero);
        $this->getJson($url)->assertOk()->assertJsonPath('efectivo_habilitado', true)->assertJsonPath('productos.0.producto', 'Almuerzo');
        $this->postJson($url, ['saldo_esperado' => 30, 'metodo_pago' => 'efectivo', 'monto_recibido' => 40])
            ->assertCreated()->assertJsonPath('cambio_devuelto', 10)->assertJsonPath('saldo_pendiente', 0);
        $this->getJson('/api/servicio/delivery?fecha='.today()->toDateString())->assertJsonPath('pedidos.0.pago', 'pagado');
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'user_id' => $mesero->id, 'caja_id' => $caja->id, 'monto_pagado' => 30]);
        $this->assertDatabaseCount('pagos_ordenes', 2);
        $mesero->update(['asignacion_delivery_automatica' => false]);
        $this->getJson($url)->assertForbidden();
    }

    public function test_cobro_dividido_respeta_titular_de_delivery_y_registra_una_sola_operacion(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $pedido = $this->pedido($mesero);
        $url = "/api/servicio/delivery/tarjetas/$pedido/cobro-dividido";
        $datos = ['saldo_esperado' => 50, 'pagos' => [
            ['metodo_pago' => 'qr', 'monto_aplicado' => 15],
            ['metodo_pago' => 'qr', 'monto_aplicado' => 35],
        ]];
        $this->ingresar($otro);
        $this->postJson($url, $datos)->assertForbidden();
        $this->ingresar($mesero);
        $this->postJson($url, $datos)->assertCreated()->assertJsonPath('saldo_pendiente', 0);
        $this->postJson($url, $datos)->assertConflict();
        $this->assertDatabaseCount('pagos_ordenes', 2);
    }

    private function usuario(string $rol, bool $seleccionado = false): User
    {
        return User::factory()->create([
            'role_id' => Role::firstOrCreate(['nombre' => $rol])->id,
            'asignacion_delivery_automatica' => $seleccionado,
        ]);
    }

    private function ingresar(User $usuario): void
    {
        $this->withToken(JWTAuth::fromUser($usuario));
    }

    private function pedido(User $mesero, array $datos = []): int
    {
        $cliente = Cliente::create(['nombre' => 'Cliente de prueba', 'direccion' => 'Calle de prueba']);
        $producto = Producto::create([
            'categoria_id' => Categoria::firstOrCreate(['nombre' => 'Almuerzos'])->id,
            'nombre' => 'Almuerzo', 'precio' => 50, 'activo' => true,
        ]);
        $id = DB::table('ordenes')->insertGetId([
            'numero_orden' => DB::table('ordenes')->count() + 1, 'total' => 50, 'cliente_id' => $cliente->id,
            'user_id' => $mesero->id, 'mesero_id' => $mesero->id, 'tipo_orden' => 'delivery', 'created_at' => now(), ...$datos,
        ]);
        DB::table('orden_detalles')->insert([
            'orden_id' => $id, 'producto_id' => $producto->id, 'precio_unitario' => 50, 'destino_entrega' => 'delivery',
        ]);

        return $id;
    }
}
