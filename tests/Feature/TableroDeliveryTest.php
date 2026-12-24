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

    public function test_tablero_es_compartido_solo_entre_meseros_habilitados(): void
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
        $this->getJson($url)->assertOk()->assertJsonCount(3, 'pedidos')->assertJsonPath('pedidos.0.cliente', 'Cliente de prueba')
            ->assertJsonFragment(['id' => $mixto])->assertJsonFragment(['id' => $ajeno]);
        $this->postJson('/api/servicio/delivery/ubicaciones', ['nombre' => 'Centro'])->assertCreated();
        $centro = DB::table('servicio_delivery_ubicaciones')->where('mesero_id', $mesero->id)->value('id');
        $this->patchJson("/api/servicio/delivery/tarjetas/$pedido", ['ubicacion_id' => $centro])->assertNoContent();
        $this->patchJson("/api/servicio/delivery/tarjetas/$pedido", ['platos_devueltos' => true])->assertNoContent();
        $this->getJson($url)->assertJsonPath('pedidos.0.ubicacion_id', $centro)->assertJsonPath('pedidos.0.platos_devueltos', true);
        $this->patchJson("/api/servicio/delivery/tarjetas/$pedido", ['ubicacion_id' => null])->assertNoContent();
        $this->getJson($url)->assertJsonPath('pedidos.0.ubicacion_id', null)->assertJsonPath('pedidos.0.platos_devueltos', true);
        $this->ingresar($otro);
        $this->patchJson("/api/servicio/delivery/tarjetas/$ajeno", ['ubicacion_id' => $centro, 'platos_devueltos' => true])->assertNoContent();
        $this->getJson("/api/servicio/delivery/tarjetas/$mixto/cobro")->assertOk();
        $this->ingresar($mesero);
        $this->getJson($url)->assertJsonPath('pedidos.1.ubicacion_id', $centro)
            ->assertJsonPath('pedidos.1.platos_devueltos', true);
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
        $this->getJson($url)->assertOk();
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
        $this->postJson($url, $comentario)->assertConflict();
        $this->postJson($url, [...$comentario, 'id' => (string) Str::uuid()])->assertOk();
        $this->assertDatabaseHas('servicio_delivery_comentarios', ['mesero_id' => $otro->id, 'orden_id' => $pedido]);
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

    public function test_renombrar_por_otro_mesero_mantiene_la_ubicacion(): void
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
        $this->getJson('/api/servicio/delivery?fecha='.today()->toDateString())->assertJsonPath('ubicaciones.0.nombre', 'Centro histórico');
        $this->assertDatabaseHas('servicio_delivery_tarjetas', ['orden_id' => $pedido, 'ubicacion_id' => $centro]);

        $this->ingresar($otro);
        $this->postJson($url, [...$renombrar, 'id' => (string) Str::uuid(), 'nombre' => 'Centro compartido'])->assertOk();
    }

    public function test_archivar_conserva_el_nombre_y_las_fichas_de_otras_fechas(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $fecha = today()->toDateString();
        $fechaAyer = today()->subDay()->toDateString();
        $pedido = $this->pedido($mesero);
        $ayer = $this->pedido($mesero, ['fecha_orden' => $fechaAyer]);
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/sincronizar';
        $nueva = ['id' => (string) Str::uuid(), 'tipo' => 'ubicacion', 'nombre' => 'Centro', 'fecha' => $fechaAyer];
        $centro = $this->postJson($url, $nueva)->assertOk()->json('ubicacion.id');
        $vacia = $this->postJson($url, [...$nueva, 'id' => (string) Str::uuid(), 'nombre' => 'Norte'])->assertOk()->json('ubicacion.id');
        $archivar = ['id' => (string) Str::uuid(), 'tipo' => 'eliminar_ubicacion', 'ubicacion_id' => $vacia,
            'confirmado' => false, 'fecha' => $fecha];
        $this->postJson($url, $archivar)->assertOk();

        $this->patchJson("/api/servicio/delivery/tarjetas/$ayer", ['ubicacion_id' => $centro])->assertNoContent();
        $this->postJson($url, ['id' => (string) Str::uuid(), 'tipo' => 'renombrar', 'ubicacion_id' => $centro,
            'nombre' => 'Centro nuevo', 'fecha' => $fecha])->assertOk();
        $this->getJson('/api/servicio/delivery?fecha='.$fechaAyer)->assertOk()
            ->assertJsonPath('ubicaciones.0.nombre', 'Centro')->assertJsonPath('pedidos.0.ubicacion_id', $centro);
        $this->getJson('/api/servicio/delivery?fecha='.$fecha)->assertOk()->assertJsonPath('ubicaciones.0.nombre', 'Centro nuevo');
        $this->patchJson("/api/servicio/delivery/tarjetas/$pedido", ['ubicacion_id' => $centro, 'platos_devueltos' => true])
            ->assertNoContent();

        $borrarCentro = [...$archivar, 'id' => (string) Str::uuid(), 'ubicacion_id' => $centro];
        $this->postJson($url, $borrarCentro)->assertConflict()->assertJsonPath('requiere_confirmacion', true);
        $this->ingresar($otro);
        $this->postJson($url, [...$borrarCentro, 'confirmado' => true])->assertOk();
        $this->ingresar($mesero);
        $confirmado = [...$borrarCentro, 'confirmado' => true];
        $this->postJson($url, $confirmado)->assertOk();
        $this->postJson($url, $confirmado)->assertOk();
        $this->getJson('/api/servicio/delivery?fecha='.$fechaAyer)->assertJsonPath('pedidos.0.ubicacion_id', $centro);
        $this->getJson('/api/servicio/delivery?fecha='.$fecha)->assertJsonCount(0, 'ubicaciones')
            ->assertJsonPath('pedidos.0.ultima_ubicacion.nombre', 'Centro nuevo')
            ->assertJsonPath('pedidos.0.ultima_ubicacion.archivada', true);
        $this->assertDatabaseHas('servicio_delivery_tarjetas', ['orden_id' => $pedido,
            'ubicacion_id' => null, 'posicion' => null, 'platos_devueltos' => true]);

        $this->postJson($url, ['id' => (string) Str::uuid(), 'tipo' => 'restaurar_ubicacion',
            'ubicacion_id' => $centro, 'fecha' => $fecha])->assertOk();
        $this->postJson($url, ['id' => (string) Str::uuid(), 'tipo' => 'ultima_vez',
            'ordenes' => [$pedido], 'fecha' => $fecha])->assertJsonPath('ubicaciones_aplicadas.0.ordenes', [$pedido]);
    }

    public function test_ultima_vez_recuerda_clientes_antiguos_sin_reordenar_fichas_ya_acomodadas(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $hoy = today()->toDateString();
        $antes = today()->subMonths(2)->toDateString();
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/sincronizar';
        $centro = $this->postJson($url, ['id' => (string) Str::uuid(), 'tipo' => 'ubicacion',
            'nombre' => 'Centro', 'fecha' => $antes])->assertOk()->json('ubicacion.id');
        $a = $this->pedido($mesero, ['fecha_orden' => $antes]);
        $b = $this->pedido($mesero, ['fecha_orden' => $antes]);
        $this->postJson($url, ['id' => (string) Str::uuid(), 'tipo' => 'ordenar_grupo', 'ordenes' => [$b, $a],
            'ubicacion_id' => $centro, 'antes_de' => null, 'fecha' => $antes])->assertOk();

        $clienteA = DB::table('ordenes')->where('id', $a)->value('cliente_id');
        $clienteB = DB::table('ordenes')->where('id', $b)->value('cliente_id');
        $nuevoA = $this->pedido($mesero, ['cliente_id' => $clienteA]);
        $nuevoB = $this->pedido($mesero, ['cliente_id' => $clienteB]);
        $manual = $this->pedido($mesero, ['cliente_id' => $clienteA]);
        $nuevo = $this->pedido($mesero);
        $this->patchJson("/api/servicio/delivery/tarjetas/$manual", ['ubicacion_id' => $centro])->assertNoContent();
        $primera = ['id' => (string) Str::uuid(), 'tipo' => 'ultima_vez', 'fecha' => $hoy,
            'ordenes' => [$nuevoA, $manual, $nuevo]];
        $this->postJson($url, $primera)->assertOk()
            ->assertJsonPath('ubicaciones_aplicadas.0.orden_columna', [$manual, $nuevoA]);
        $op = [...$primera, 'id' => (string) Str::uuid(), 'ordenes' => [$nuevoB]];
        foreach (range(1, 2) as $intento) {
            $this->postJson($url, $op)->assertOk()->assertJsonPath('ubicaciones_aplicadas', [
                ['ubicacion_id' => $centro, 'ordenes' => [$nuevoB], 'orden_columna' => [$manual, $nuevoB, $nuevoA]],
            ]);
        }
        $this->getJson('/api/servicio/delivery?fecha='.$hoy)->assertOk()
            ->assertJsonPath('pedidos.0.id', $manual)->assertJsonPath('pedidos.1.id', $nuevoB)
            ->assertJsonPath('pedidos.2.id', $nuevoA)->assertJsonPath('pedidos.3.id', $nuevo)
            ->assertJsonPath('pedidos.3.ubicacion_id', null)->assertJsonPath('pedidos.3.ultima_ubicacion', null);
    }

    public function test_desactivar_ultima_vez_solo_reinicia_las_fichas_automaticas_del_dia(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $hoy = today()->toDateString();
        $ayer = today()->subDay()->toDateString();
        $fechaAnterior = today()->subDays(2)->toDateString();
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/sincronizar';
        $tablero = '/api/servicio/delivery?fecha='.$hoy;
        $nueva = ['tipo' => 'ubicacion', 'fecha' => $fechaAnterior];
        $centro = $this->postJson($url, [...$nueva, 'id' => (string) Str::uuid(), 'nombre' => 'Centro'])->assertOk()->json('ubicacion.id');
        $norte = $this->postJson($url, [...$nueva, 'id' => (string) Str::uuid(), 'nombre' => 'Norte'])->assertOk()->json('ubicacion.id');

        $original = $this->pedido($mesero, ['fecha_orden' => $fechaAnterior]);
        $this->patchJson("/api/servicio/delivery/tarjetas/$original", ['ubicacion_id' => $centro])->assertNoContent();
        $cliente = DB::table('ordenes')->where('id', $original)->value('cliente_id');
        $historia = $this->pedido($mesero, ['cliente_id' => $cliente, 'fecha_orden' => $ayer]);
        $actual = $this->pedido($mesero, ['cliente_id' => $cliente]);
        $manual = $this->pedido($mesero, ['cliente_id' => $cliente]);
        $this->getJson($tablero)->assertOk()->assertJsonPath('ultima_vez_activa', true);
        $automatico = ['tipo' => 'ultima_vez', 'ordenes' => [$actual, $manual], 'fecha' => $hoy];
        $this->postJson($url, [...$automatico, 'ordenes' => [$historia], 'fecha' => $ayer, 'id' => (string) Str::uuid()])
            ->assertJsonPath('ubicaciones_aplicadas.0.ordenes', [$historia]);
        $this->postJson($url, [...$automatico, 'id' => (string) Str::uuid()])->assertOk();
        $this->patchJson("/api/servicio/delivery/tarjetas/$manual", ['ubicacion_id' => $norte])->assertNoContent();

        $apagar = ['tipo' => 'preferencia_ultima_vez', 'fecha' => $hoy, 'activa' => false, 'id' => (string) Str::uuid()];
        $this->postJson($url, $apagar)->assertJsonPath('ordenes_reiniciadas', [$actual]);
        $this->postJson($url, [...$automatico, 'id' => (string) Str::uuid()])->assertJsonPath('ubicaciones_aplicadas', []);
        $this->getJson($tablero)->assertJsonPath('ultima_vez_activa', false);
        $this->assertDatabaseHas('servicio_delivery_tarjetas', ['orden_id' => $historia, 'ubicacion_id' => $centro]);

        $this->patchJson("/api/servicio/delivery/tarjetas/$actual", ['ubicacion_id' => $norte])->assertNoContent();
        $this->postJson($url, [...$apagar, 'activa' => true, 'id' => (string) Str::uuid()])->assertOk();
        $this->postJson($url, $apagar)->assertJsonPath('ordenes_reiniciadas', [$actual]);
        $this->getJson($tablero)->assertJsonPath('ultima_vez_activa', true);
        $this->postJson($url, [...$automatico, 'id' => (string) Str::uuid()])->assertJsonPath('ubicaciones_aplicadas', []);
        $this->assertDatabaseHas('servicio_delivery_tarjetas', [
            'orden_id' => $actual, 'ubicacion_id' => $norte, 'ubicacion_manual' => true, 'ubicacion_recordada_id' => $norte,
        ]);
        $this->assertDatabaseHas('servicio_delivery_tarjetas', ['orden_id' => $manual, 'ubicacion_id' => $norte]);
        $this->ingresar($otro);
        $this->getJson($tablero)->assertJsonPath('ultima_vez_activa', true);
    }

    public function test_recorridos_son_opcionales_privados_y_conservan_el_trazado_por_fecha(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $hoy = today()->toDateString();
        $ayer = today()->subDay()->toDateString();
        $url = '/api/servicio/delivery/sincronizar';
        $this->ingresar($mesero);
        $id = $this->postJson($url, [
            'id' => (string) Str::uuid(), 'tipo' => 'ubicacion', 'fecha' => $ayer, 'nombre' => 'Centro',
        ])->assertOk()->json('ubicacion.id');
        $this->getJson('/api/servicio/delivery?fecha='.$ayer)->assertJsonPath('ubicaciones.0.recorrido', null);

        $puntos = [
            ['latitud' => -17.3936, 'longitud' => -66.157],
            ['latitud' => -17.394, 'longitud' => -66.158],
        ];
        $op = ['id' => (string) Str::uuid(), 'tipo' => 'recorrido_ubicacion', 'fecha' => $ayer, 'ubicacion_id' => $id];
        $this->postJson($url, [...$op, 'puntos' => [$puntos[0]]])->assertUnprocessable();
        $this->postJson($url, [...$op, 'puntos' => [...$puntos, ['latitud' => 90, 'longitud' => 0]]])->assertUnprocessable();
        $this->postJson($url, [...$op, 'puntos' => array_fill(0, 201, $puntos[0])])->assertUnprocessable();
        $this->postJson($url, [...$op, 'puntos' => $puntos])->assertOk();
        $this->postJson($url, [...$op, 'puntos' => $puntos])->assertOk();
        $this->getJson('/api/servicio/delivery?fecha='.$hoy)->assertJsonPath('ubicaciones.0.recorrido.puntos', $puntos);

        $nuevo = [$puntos[1], ['latitud' => -17.3952, 'longitud' => -66.1589]];
        $this->ingresar($otro);
        $this->postJson($url, [...$op, 'id' => (string) Str::uuid(), 'fecha' => $hoy, 'puntos' => $nuevo])->assertOk();
        $this->getJson('/api/servicio/delivery?fecha='.$hoy)->assertJsonPath('ubicaciones.0.recorrido.puntos', $nuevo);

        $this->ingresar($mesero);
        $this->postJson($url, [...$op, 'id' => (string) Str::uuid(), 'fecha' => $hoy, 'puntos' => $nuevo])->assertOk();
        $this->getJson('/api/servicio/delivery?fecha='.$hoy)->assertJsonPath('ubicaciones.0.recorrido.puntos', $nuevo);
        $this->getJson('/api/servicio/delivery?fecha='.$ayer)->assertJsonPath('ubicaciones.0.recorrido.puntos', $puntos);
        $this->postJson($url, [...$op, 'id' => (string) Str::uuid(), 'fecha' => $hoy, 'puntos' => []])->assertOk();
        $this->getJson('/api/servicio/delivery?fecha='.$hoy)->assertJsonPath('ubicaciones.0.recorrido.puntos', []);
        $this->getJson('/api/servicio/delivery?fecha='.$ayer)->assertJsonPath('ubicaciones.0.recorrido.puntos', $puntos);
    }

    public function test_el_recorrido_conserva_su_salida_si_cambia_la_ubicacion_del_restaurante(): void
    {
        $this->ingresar($this->usuario('Mesero', true));
        $fecha = today()->toDateString();
        $tablero = '/api/servicio/delivery?fecha='.$fecha;
        $sincronizar = '/api/servicio/delivery/sincronizar';
        $restaurante = ['latitud' => -17.3936, 'longitud' => -66.157];
        $this->getJson($tablero)->assertOk()->assertJsonPath('origen_restaurante', null);
        DB::table('ubicacion_restaurante')->insert(['id' => 1, ...$restaurante]);
        $this->getJson($tablero)->assertOk()->assertJsonPath('origen_restaurante', $restaurante);

        $id = $this->postJson($sincronizar, [
            'id' => (string) Str::uuid(), 'tipo' => 'ubicacion', 'fecha' => $fecha, 'nombre' => 'Centro',
        ])->assertOk()->json('ubicacion.id');
        $puntos = [
            [...$restaurante, 'es_origen_restaurante' => true],
            ['latitud' => -17.3952, 'longitud' => -66.1589],
        ];
        $this->postJson($sincronizar, [
            'id' => (string) Str::uuid(), 'tipo' => 'recorrido_ubicacion', 'fecha' => $fecha, 'ubicacion_id' => $id, 'puntos' => $puntos,
        ])->assertOk();

        $nuevaSalida = ['latitud' => -17.402, 'longitud' => -66.163];
        DB::table('ubicacion_restaurante')->where('id', 1)->update($nuevaSalida);
        $this->getJson($tablero)->assertOk()
            ->assertJsonPath('origen_restaurante', $nuevaSalida)
            ->assertJsonPath('ubicaciones.0.recorrido.puntos', $puntos);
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
        DB::table('orden_detalles')->where('orden_id', $ajeno)->update(['destino_entrega' => 'mesa']);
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

    public function test_cobro_dividido_por_otro_mesero_habilitado_se_registra_una_vez(): void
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
        $this->postJson($url, $datos)->assertCreated()->assertJsonPath('saldo_pendiente', 0);
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'user_id' => $otro->id]);
        $this->ingresar($mesero);
        $this->postJson($url, $datos)->assertConflict();
        $this->assertDatabaseCount('pagos_ordenes', 2);
    }

    public function test_efectivo_offline_concilia_una_vez_con_la_caja_abierta_y_conserva_el_cambio(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $cajero = $this->usuario('Cajero');
        $pedido = $this->pedido($mesero);
        $caja = Caja::create(['user_id' => $cajero->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 50]);
        DB::table('servicio_delivery_configuracion')->where('id', 1)->update(['caja_responsable_id' => $cajero->id]);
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

    public function test_qr_offline_se_aplica_al_sincronizar_y_su_reintento_no_duplica_el_pago(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $pedido = $this->pedido($mesero);
        $url = '/api/servicio/delivery/cobros-sin-conexion';
        $cobro = ['id' => (string) Str::uuid(), 'orden_id' => $pedido, 'metodo_pago' => 'qr',
            'saldo_esperado' => 50, 'monto_recibido' => 20, 'referencia' => 'operación de prueba'];

        $this->ingresar($this->usuario('Mesero'));
        $this->postJson($url, $cobro)->assertForbidden();
        $this->ingresar($mesero);
        $this->postJson($url, $cobro)->assertOk()->assertJsonPath('cobro.estado', 'registrado')
            ->assertJsonPath('saldo_pendiente', 30);
        $this->postJson($url, $cobro)->assertOk()->assertJsonPath('cobro.estado', 'registrado')
            ->assertJsonPath('saldo_pendiente', 30);
        $this->getJson('/api/servicio/delivery?fecha='.today()->toDateString())
            ->assertOk()->assertJsonCount(0, 'cobros_pendientes')->assertJsonPath('pedidos.0.pago', 'parcial');
        $this->assertDatabaseCount('pagos_ordenes', 1);
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'user_id' => $mesero->id,
            'caja_id' => null, 'metodo_pago' => 'qr', 'monto_pagado' => 20]);
    }

    public function test_cobros_offline_con_saldo_distinto_o_sin_caja_se_guardan_para_revision(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $pedido = $this->pedido($mesero);
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/cobros-sin-conexion';
        $efectivo = ['id' => (string) Str::uuid(), 'orden_id' => $pedido, 'metodo_pago' => 'efectivo',
            'saldo_esperado' => 50, 'monto_recibido' => 80];
        $this->postJson($url, $efectivo)->assertOk()->assertJsonPath('cobro.estado', 'por_revisar')
            ->assertJsonPath('cobro.monto_recibido', 80)->assertJsonPath('cobro.cambio_devuelto', 30);
        $this->assertDatabaseCount('pagos_ordenes', 0);

        $qr = [...$efectivo, 'id' => (string) Str::uuid(), 'metodo_pago' => 'qr', 'monto_recibido' => 50];
        $this->postJson("/api/servicio/delivery/tarjetas/$pedido/cobro", [
            'saldo_esperado' => 50, 'metodo_pago' => 'qr', 'monto_recibido' => 50,
        ])->assertCreated();
        $this->postJson($url, $qr)->assertOk()
            ->assertJsonPath('cobro.estado', 'por_revisar')->assertJsonPath('cobro.monto_recibido', 50);
        $this->getJson('/api/servicio/delivery?fecha='.today()->subDay()->toDateString())
            ->assertOk()->assertJsonCount(2, 'cobros_pendientes');
        $this->assertDatabaseCount('pagos_ordenes', 1);
    }

    public function test_anotar_pago_con_un_importe_separado_y_conciliar_un_cobro_dividido(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $otro = $this->usuario('Mesero', true);
        $cajero = $this->usuario('Cajero');
        $pedido = $this->pedido($mesero);
        $caja = Caja::create(['user_id' => $cajero->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 0]);
        DB::table('servicio_delivery_configuracion')->where('id', 1)->update(['caja_responsable_id' => $cajero->id]);
        $this->ingresar($mesero);
        $url = '/api/servicio/delivery/sincronizar';
        $tablero = '/api/servicio/delivery?fecha='.today()->toDateString();
        $real = "/api/servicio/delivery/tarjetas/$pedido/cobro";
        $anotacion = [
            'id' => (string) Str::uuid(), 'tipo' => 'anotacion_cobro', 'orden_id' => $pedido,
            'revision_base' => null, 'recibido' => true, 'monto_centavos' => 5000, 'saldo_centavos' => 5000,
        ];
        $this->postJson($url, $anotacion)->assertOk();
        $this->postJson($url, $anotacion)->assertOk();
        $this->getJson($tablero)->assertJsonPath('pedidos.0.pago', 'pendiente')
            ->assertJsonPath('pedidos.0.anotacion_cobro.monto_centavos', 5000);
        $this->assertDatabaseCount('pagos_ordenes', 0);

        $montos = [...$anotacion, 'id' => (string) Str::uuid(), 'revision_base' => $anotacion['id'],
            'monto_centavos' => 5000];
        $this->ingresar($otro);
        $this->postJson($url, $montos)->assertConflict();
        $this->ingresar($mesero);
        $this->postJson($url, [...$montos, 'monto_centavos' => 6000])->assertUnprocessable();
        $this->postJson($url, $montos)->assertOk();
        $this->postJson($url, [...$montos, 'id' => (string) Str::uuid()])->assertConflict();
        $this->postJson($real, [
            'saldo_esperado' => 50, 'metodo_pago' => 'qr', 'monto_recibido' => 45, 'revision_anotacion' => $montos['id'],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('pagos_ordenes', 0);
        $this->assertDatabaseHas('servicio_delivery_anotaciones_cobro', ['revision' => $montos['id']]);

        $dividido = ['saldo_esperado' => 50, 'revision_anotacion' => $montos['id'], 'pagos' => [
            ['metodo_pago' => 'efectivo', 'monto_aplicado' => 15, 'monto_recibido' => 20],
            ['metodo_pago' => 'qr', 'monto_aplicado' => 35],
        ]];
        $this->postJson($real.'-dividido', [...$dividido, 'revision_anotacion' => $anotacion['id']])->assertConflict();
        $this->postJson($real.'-dividido', $dividido)->assertCreated()->assertJsonPath('saldo_pendiente', 0);
        $this->postJson($real.'-dividido', $dividido)->assertConflict();
        $this->assertDatabaseCount('pagos_ordenes', 2);
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'caja_id' => $caja->id,
            'metodo_pago' => 'efectivo', 'monto_pagado' => 15, 'cambio_devuelto' => 5]);
        $this->getJson($tablero)->assertJsonPath('pedidos.0.anotacion_cobro', null)->assertJsonPath('pedidos.0.pago', 'pagado');
    }

    public function test_anotacion_parcial_se_liquida_sin_marcar_pagado_el_saldo_restante(): void
    {
        $mesero = $this->usuario('Mesero', true);
        $pedido = $this->pedido($mesero);
        $this->ingresar($mesero);
        $revision = (string) Str::uuid();
        $this->postJson('/api/servicio/delivery/sincronizar', [
            'id' => $revision, 'tipo' => 'anotacion_cobro', 'orden_id' => $pedido, 'revision_base' => null,
            'recibido' => true, 'monto_centavos' => 2000, 'saldo_centavos' => 5000,
        ])->assertOk();
        $url = "/api/servicio/delivery/tarjetas/$pedido/cobro";
        $this->postJson($url, [
            'saldo_esperado' => 50, 'metodo_pago' => 'qr', 'monto_recibido' => 10, 'revision_anotacion' => $revision,
        ])->assertUnprocessable();
        $this->postJson($url, [
            'saldo_esperado' => 50, 'metodo_pago' => 'qr', 'monto_recibido' => 20, 'revision_anotacion' => $revision,
        ])->assertCreated()->assertJsonPath('saldo_pendiente', 30);
        $this->getJson('/api/servicio/delivery?fecha='.today()->toDateString())
            ->assertJsonPath('pedidos.0.pago', 'parcial')->assertJsonPath('pedidos.0.anotacion_cobro', null);
    }

    public function test_acceso_opcional_permite_cobrar_sin_recibir_fichas_y_usa_caja_compartida_aceptada(): void
    {
        $responsable = $this->usuario('Mesero', true);
        $apoyo = $this->usuario('Mesero');
        $admin = $this->usuario('Administrador');
        $cajero = $this->usuario('Cajero');
        $titularCaja = $this->usuario('Cajero');
        $pedido = $this->pedido($responsable);
        $caja = Caja::create(['user_id' => $titularCaja->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 50]);
        $caja->invitaciones()->attach($cajero->id, ['estado' => 'aceptada', 'asignado_por' => $titularCaja->id]);

        $this->ingresar($admin);
        $this->putJson('/api/configuracion', ['servicio' => [
            'caja_delivery_responsable_id' => $cajero->id,
            'asignaciones_meseros' => [
                ['id' => $apoyo->id, 'mesa' => false, 'llevar' => false, 'delivery' => false, 'tablero_delivery' => true],
                ['id' => $responsable->id, 'mesa' => false, 'llevar' => true, 'delivery' => true, 'tablero_delivery' => false],
            ],
        ]])->assertOk();

        $this->assertFalse($apoyo->fresh()->recibeDestinoAutomaticamente('delivery'));
        $this->assertTrue($apoyo->fresh()->tieneTableroDelivery());
        $this->assertTrue($responsable->fresh()->tieneTableroDelivery());
        $this->assertFalse($responsable->fresh()->recibeDestinoAutomaticamente('mesa'));
        $this->assertTrue($responsable->fresh()->recibeDestinoAutomaticamente('llevar'));

        $this->ingresar($apoyo);
        $url = "/api/servicio/delivery/tarjetas/$pedido/cobro";
        $this->getJson($url)->assertOk()->assertJsonPath('efectivo_habilitado', true);
        $this->postJson($url, ['saldo_esperado' => 50, 'metodo_pago' => 'efectivo', 'monto_recibido' => 50])
            ->assertCreated()->assertJsonPath('saldo_pendiente', 0);
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'user_id' => $apoyo->id, 'caja_id' => $caja->id]);
    }

    public function test_reparto_automatico_salta_destinos_sin_mesero_y_conserva_fichas_asignadas(): void
    {
        $encargado = $this->usuario('Mesero', true);
        $asistencia = $this->usuario('Mesero');
        $encargado->forceFill(['asignacion_mesa_automatica' => false])->save();
        $asistencia->forceFill([
            'asignacion_mesa_automatica' => false,
            'asignacion_llevar_automatica' => false,
            'acceso_tablero_delivery' => true,
        ])->save();

        $mesa = $this->pedido($encargado, ['tipo_orden' => 'dine-in', 'mesero_id' => null]);
        $llevar = $this->pedido($encargado, ['tipo_orden' => 'to-go', 'mesero_id' => null]);
        $delivery = $this->pedido($encargado, ['mesero_id' => null]);
        DB::table('orden_detalles')->where('orden_id', $mesa)->update(['destino_entrega' => 'mesa']);
        DB::table('orden_detalles')->where('orden_id', $llevar)->update(['destino_entrega' => 'llevar']);

        $reparto = app(\App\Services\ServicioAsignacionAutomaticaService::class);
        $reparto->registrarYAsignar($asistencia, 'apoyo');
        $reparto->registrarYAsignar($encargado, 'encargado');
        $this->assertDatabaseHas('ordenes', ['id' => $mesa, 'mesero_id' => null]);
        $this->assertDatabaseHas('ordenes', ['id' => $llevar, 'mesero_id' => $encargado->id]);
        $this->assertDatabaseHas('ordenes', ['id' => $delivery, 'mesero_id' => $encargado->id]);

        $encargado->forceFill(['asignacion_llevar_automatica' => false])->save();
        $reparto->reasignarDisponibles();
        $this->assertDatabaseHas('ordenes', ['id' => $llevar, 'mesero_id' => $encargado->id]);
    }

    public function test_el_efectivo_usa_caja_unica_y_requiere_seleccion_si_hay_varias(): void
    {
        $admin = $this->usuario('Administrador');
        $cajero = $this->usuario('Cajero');
        $otro = $this->usuario('Cajero');
        $mesero = $this->usuario('Mesero', true);
        $pedido = $this->pedido($mesero);
        $url = "/api/servicio/delivery/tarjetas/$pedido/cobro";
        $pago = ['saldo_esperado' => 50, 'metodo_pago' => 'efectivo', 'monto_recibido' => 20];

        $this->ingresar($mesero);
        $this->getJson($url)->assertOk()->assertJsonPath('efectivo_habilitado', false)
            ->assertJsonPath('caja_efectivo', null);
        $this->postJson($url, $pago)->assertUnprocessable();

        $primera = Caja::create(['user_id' => $cajero->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 50]);
        $primera->invitaciones()->attach($otro->id, ['estado' => 'aceptada', 'asignado_por' => $cajero->id]);
        $this->ingresar($admin);
        $this->getJson('/api/configuracion')->assertOk()->assertJsonCount(1, 'servicio.cajas_delivery_abiertas')
            ->assertJsonPath('servicio.caja_delivery_efectivo_id', $primera->id);
        $this->ingresar($mesero);
        $this->getJson($url)->assertOk()->assertJsonPath('caja_efectivo.id', $primera->id);

        $segunda = Caja::create(['user_id' => $otro->id, 'estado' => 'abierta', 'fecha_apertura' => now(), 'monto_apertura' => 50]);
        $this->postJson($url, [...$pago, 'caja_esperada_id' => $primera->id])->assertConflict();
        $this->postJson($url, $pago)->assertUnprocessable();
        $this->postJson($url, [...$pago, 'metodo_pago' => 'qr', 'monto_recibido' => 5])->assertCreated();
        $this->putJson('/api/configuracion', ['servicio' => ['caja_delivery_efectivo_id' => $segunda->id]])->assertForbidden();

        $this->ingresar($admin);
        $this->putJson('/api/configuracion', ['servicio' => ['caja_delivery_efectivo_id' => $segunda->id]])
            ->assertOk()->assertJsonCount(2, 'servicio.cajas_delivery_abiertas')
            ->assertJsonPath('servicio.caja_delivery_efectivo_id', $segunda->id);

        $this->ingresar($mesero);
        $this->postJson("/api/servicio/delivery/tarjetas/$pedido/cobro-dividido", [
            'saldo_esperado' => 45, 'caja_esperada_id' => $segunda->id,
            'pagos' => [['metodo_pago' => 'efectivo', 'monto_aplicado' => 10], ['metodo_pago' => 'qr', 'monto_aplicado' => 5]],
        ])->assertCreated()->assertJsonPath('saldo_pendiente', 30);
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'caja_id' => $segunda->id, 'monto_pagado' => 10]);
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'caja_id' => null, 'metodo_pago' => 'qr']);

        $this->ingresar($otro);
        $this->postJson("/api/cajas/{$segunda->id}/cerrar", ['monto_cierre' => 60])->assertOk();
        $this->ingresar($mesero);
        $this->getJson($url)->assertOk()->assertJsonPath('caja_efectivo.id', $primera->id);
        $this->postJson($url, [...$pago, 'saldo_esperado' => 30, 'caja_esperada_id' => $segunda->id])->assertConflict();
        $this->assertDatabaseCount('pagos_ordenes', 3);
        $this->postJson($url, [...$pago, 'saldo_esperado' => 30, 'caja_esperada_id' => $primera->id])->assertCreated();
        $this->assertDatabaseHas('pagos_ordenes', ['id_orden' => $pedido, 'caja_id' => $primera->id, 'monto_pagado' => 20]);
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
