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

    public function test_eliminacion_directa_y_confirmada_conserva_las_fichas_de_todas_las_fechas(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $pedido = $this->pedido($mesero);
        $ayer = $this->pedido($mesero, ['fecha_orden' => today()->subDay()->toDateString()]);
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/sincronizar';
        $nueva = ['id' => (string) Str::uuid(), 'tipo' => 'ubicacion', 'nombre' => 'Centro'];
        $centro = $this->postJson($url, $nueva)->assertOk()->json('ubicacion.id');
        $vacia = $this->postJson($url, [...$nueva, 'id' => (string) Str::uuid(), 'nombre' => 'Norte'])
            ->assertOk()->json('ubicacion.id');
        $eliminar = ['id' => (string) Str::uuid(), 'tipo' => 'eliminar_ubicacion', 'ubicacion_id' => $vacia, 'confirmado' => false];
        $this->postJson($url, $eliminar)->assertOk();
        $this->assertDatabaseMissing('servicio_delivery_ubicaciones', ['id' => $vacia]);

        $this->patchJson("/api/servicio/delivery/tarjetas/$ayer", ['ubicacion_id' => $centro])->assertNoContent();
        $this->getJson('/api/servicio/delivery?fecha='.today()->toDateString())->assertOk()
            ->assertJsonPath('ubicaciones.0.tarjetas_fuera_fecha', 1);
        $borrarCentro = [...$eliminar, 'id' => (string) Str::uuid(), 'ubicacion_id' => $centro];
        $this->postJson($url, $borrarCentro)->assertConflict()->assertJsonPath('requiere_confirmacion', true);
        $this->assertDatabaseHas('servicio_delivery_tarjetas', ['orden_id' => $ayer, 'ubicacion_id' => $centro]);

        $this->patchJson("/api/servicio/delivery/tarjetas/$pedido", ['ubicacion_id' => $centro, 'platos_devueltos' => true])
            ->assertNoContent();
        $this->ingresar($otro);
        $this->postJson($url, [...$borrarCentro, 'confirmado' => true])->assertNotFound();
        $this->ingresar($mesero);
        $confirmado = [...$borrarCentro, 'id' => (string) Str::uuid(), 'confirmado' => true];
        $this->postJson($url, $confirmado)->assertOk();
        $this->postJson($url, $confirmado)->assertOk();
        $this->assertDatabaseMissing('servicio_delivery_ubicaciones', ['id' => $centro]);
        $this->assertDatabaseHas('servicio_delivery_tarjetas', ['orden_id' => $pedido,
            'ubicacion_id' => null, 'posicion' => null, 'platos_devueltos' => true]);
        $this->assertDatabaseHas('servicio_delivery_tarjetas', ['orden_id' => $ayer, 'ubicacion_id' => null]);
    }

    public function test_mueve_un_grupo_en_orden_sin_separarlo_ni_aplicar_parcialmente(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $primero = $this->pedido($mesero);
        $segundo = $this->pedido($mesero);
        $ancla = $this->pedido($mesero);
        $ajeno = $this->pedido($otro);
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/sincronizar';
        $centro = $this->postJson($url, ['id' => (string) Str::uuid(), 'tipo' => 'ubicacion', 'nombre' => 'Centro'])
            ->assertOk()->json('ubicacion.id');
        $this->patchJson("/api/servicio/delivery/tarjetas/$ancla", ['ubicacion_id' => $centro])->assertNoContent();
        $grupo = ['id' => (string) Str::uuid(), 'tipo' => 'ordenar_grupo', 'ordenes' => [$segundo, $ajeno],
            'ubicacion_id' => $centro, 'antes_de' => $ancla, 'fecha' => today()->toDateString()];
        $this->postJson($url, $grupo)->assertForbidden();
        $this->assertDatabaseMissing('servicio_delivery_tarjetas', ['orden_id' => $segundo, 'ubicacion_id' => $centro]);
        $this->postJson($url, [...$grupo, 'ordenes' => [$segundo, $segundo]])->assertUnprocessable();

        $grupo['ordenes'] = [$segundo, $primero];
        $this->postJson($url, $grupo)->assertOk();
        $this->postJson($url, $grupo)->assertOk();
        $pedidos = $this->getJson('/api/servicio/delivery?fecha='.$grupo['fecha'])->assertOk()->json('pedidos');
        $this->assertSame([$segundo, $primero, $ancla], array_column($pedidos, 'id'));
        $this->assertSame([$centro, $centro, $centro], array_column($pedidos, 'ubicacion_id'));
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
        $this->postJson($url, [...$efectivo, 'metodo_pago' => 'qr'])->assertUnprocessable();
        $qr = $this->postJson('/api/servicio/delivery/cobros-sin-conexion', [
            ...$efectivo, 'id' => (string) Str::uuid(), 'orden_id' => $pedido, 'metodo_pago' => 'qr',
        ])->assertOk()->json('cobro');
        $this->ingresar($cajero);
        $this->postJson('/api/cajas/delivery-qr/'.$qr['id'].'/resolver', ['accion' => 'verificar'])
            ->assertOk()->assertJsonPath('saldo_pendiente', 30);
        $this->ingresar($mesero);
        $this->getJson('/api/servicio/delivery?fecha='.today()->toDateString())->assertJsonPath('pedidos.0.pago', 'parcial');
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

    public function test_cobro_dividido_de_mesero_solo_admite_efectivo_y_respeta_al_titular(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $cajero = $this->usuario('Cajero');
        $pedido = $this->pedido($mesero);
        Caja::create(['user_id' => $cajero->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 50]);
        DB::table('servicio_delivery_configuracion')->insert(['id' => 1, 'caja_responsable_id' => $cajero->id]);
        $url = "/api/servicio/delivery/tarjetas/$pedido/cobro-dividido";
        $partes = [
            ['metodo_pago' => 'efectivo', 'monto_aplicado' => 15, 'monto_recibido' => 15],
            ['metodo_pago' => 'efectivo', 'monto_aplicado' => 35, 'monto_recibido' => 35],
        ];
        $datos = ['saldo_esperado' => 50, 'pagos' => $partes];
        $this->ingresar($otro);
        $this->postJson($url, $datos)->assertForbidden();
        $this->ingresar($mesero);
        $this->postJson($url, [...$datos, 'pagos' => [$partes[0], [...$partes[1], 'metodo_pago' => 'qr']]])
            ->assertUnprocessable();
        $this->postJson($url, $datos)->assertCreated()->assertJsonPath('saldo_pendiente', 0);
        $this->postJson($url, $datos)->assertConflict();
        $this->assertDatabaseCount('pagos_ordenes', 2);
    }

    public function test_efectivo_offline_concilia_una_vez_con_la_caja_abierta_y_conserva_el_cambio(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $cajero = $this->usuario('Cajero');
        $pedido = $this->pedido($mesero);
        $caja = Caja::create(['user_id' => $cajero->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 50]);
        DB::table('servicio_delivery_configuracion')->insert(['id' => 1, 'caja_responsable_id' => $cajero->id]);
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/cobros-sin-conexion';
        $cobro = ['id' => (string) Str::uuid(), 'orden_id' => $pedido, 'metodo_pago' => 'efectivo',
            'saldo_esperado' => 50, 'monto_recibido' => 60];

        $this->postJson($url, $cobro)->assertOk()->assertJsonPath('cobro.estado', 'registrado')
            ->assertJsonPath('cobro.cambio_devuelto', 10)->assertJsonPath('saldo_pendiente', 0);
        $this->postJson($url, $cobro)->assertOk()->assertJsonPath('cobro.estado', 'registrado');
        $this->postJson($url, [...$cobro, 'monto_recibido' => 70])->assertConflict();
        $this->assertDatabaseCount('pagos_ordenes', 1);
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'user_id' => $mesero->id,
            'caja_id' => $caja->id, 'monto_pagado' => 50, 'cambio_devuelto' => 10]);
    }

    public function test_qr_solo_se_verifica_desde_caja_y_se_registra_una_vez(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $cajero = $this->usuario('Cajero');
        $admin = $this->usuario('Administrador');
        $pedido = $this->pedido($mesero);
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/cobros-sin-conexion';
        $caja = '/api/cajas/delivery-qr';
        $cobro = ['id' => (string) Str::uuid(), 'orden_id' => $pedido, 'metodo_pago' => 'qr',
            'saldo_esperado' => 50, 'monto_recibido' => 20, 'referencia' => 'operación de prueba'];

        $this->postJson($url, $cobro)->assertOk()->assertJsonPath('cobro.estado', 'por_verificar');
        $this->postJson($url, $cobro)->assertOk()->assertJsonPath('cobro.estado', 'por_verificar');
        $this->getJson('/api/servicio/delivery?fecha='.today()->subDay()->toDateString())
            ->assertOk()->assertJsonPath('cobros_pendientes.0.id', $cobro['id']);
        $this->assertDatabaseCount('pagos_ordenes', 0);
        $resolver = $caja.'/'.$cobro['id'].'/resolver';
        $this->getJson($caja)->assertForbidden();
        $this->postJson($resolver, ['accion' => 'verificar'])->assertForbidden();
        $this->postJson($url.'/'.$cobro['id'].'/resolver', ['accion' => 'verificar'])->assertNotFound();

        $this->ingresar($cajero);
        $this->getJson($caja)->assertOk()->assertJsonPath('0.mesero', $mesero->name);
        $this->postJson($resolver, ['accion' => 'verificar'])->assertOk()->assertJsonPath('saldo_pendiente', 30);
        $this->postJson($resolver, ['accion' => 'verificar'])->assertOk()->assertJsonPath('cobro.estado', 'registrado');
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'user_id' => $cajero->id, 'metodo_pago' => 'qr']);

        $this->ingresar($mesero);
        $otroQr = [...$cobro, 'id' => (string) Str::uuid(), 'saldo_esperado' => 30];
        $this->postJson($url, $otroQr)->assertOk();
        $this->ingresar($admin);
        $this->postJson($caja.'/'.$otroQr['id'].'/resolver', ['accion' => 'descartar'])
            ->assertOk()->assertJsonPath('cobro.estado', 'descartado');
        $this->assertDatabaseCount('pagos_ordenes', 1);
    }

    public function test_cobros_offline_con_saldo_distinto_o_sin_caja_se_guardan_para_revision(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $cajero = $this->usuario('Cajero');
        $pedido = $this->pedido($mesero);
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/cobros-sin-conexion';
        $efectivo = ['id' => (string) Str::uuid(), 'orden_id' => $pedido, 'metodo_pago' => 'efectivo',
            'saldo_esperado' => 50, 'monto_recibido' => 80];
        $this->postJson($url, $efectivo)->assertOk()->assertJsonPath('cobro.estado', 'por_revisar')
            ->assertJsonPath('cobro.monto_recibido', 80)->assertJsonPath('cobro.cambio_devuelto', 30);
        $this->assertDatabaseCount('pagos_ordenes', 0);

        $qr = [...$efectivo, 'id' => (string) Str::uuid(), 'metodo_pago' => 'qr', 'monto_recibido' => 50];
        $this->postJson($url, $qr)->assertOk();
        $this->ingresar($cajero);
        $this->postJson('/api/pagos-ordenes', [
            'id_orden' => $pedido, 'tipo_pago' => 'pago', 'metodo_pago' => 'qr', 'monto_recibido' => 50,
        ])->assertCreated();
        $this->postJson('/api/cajas/delivery-qr/'.$qr['id'].'/resolver', ['accion' => 'verificar'])
            ->assertOk()->assertJsonPath('cobro.estado', 'por_revisar')->assertJsonPath('cobro.monto_recibido', 50);
        $this->assertDatabaseCount('pagos_ordenes', 1);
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
