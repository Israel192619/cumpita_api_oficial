<?php
namespace Tests\Feature;

use App\Models\{Categoria, Cliente, EstacionTrabajo, Modificador, ModificadorOpcion, Orden, Producto, ProductoCombinacion, Role, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class CocinaPedidosTest extends TestCase
{
    use RefreshDatabase;

    public function test_pedido_mixto_es_un_solo_cobro_y_dos_fichas_operativas(): void
    {
        $role = Role::create(['nombre' => 'Administrador']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $cliente = Cliente::create(['nombre' => 'Cliente mixto']);
        $categoria = Categoria::create(['nombre' => 'Platos']);
        $cocina = EstacionTrabajo::create(['codigo' => 'COCINA', 'nombre' => 'Cocina', 'activa' => true, 'orden' => 1]);
        $mesa = Producto::create(['categoria_id' => $categoria->id, 'estacion_id' => $cocina->id,
            'nombre' => 'Comer aquí', 'precio' => 20, 'activo' => true, 'maneja_stock' => false]);
        $llevar = Producto::create(['categoria_id' => $categoria->id, 'estacion_id' => $cocina->id,
            'nombre' => 'Retirar luego', 'precio' => 30, 'activo' => true, 'maneja_stock' => false]);

        $creada = $this->withToken(JWTAuth::fromUser($user))->postJson('/api/ordenes', [
            'cliente_id' => $cliente->id,
            'tipo_orden' => 'dine-in',
            'subtotal' => 50,
            'total' => 50,
            'items' => [
                ['producto_id' => $mesa->id, 'cantidad' => 1, 'precio_unitario' => 20, 'destino_entrega' => 'mesa'],
                ['producto_id' => $llevar->id, 'cantidad' => 1, 'precio_unitario' => 30, 'destino_entrega' => 'llevar'],
            ],
        ])->assertCreated();

        $this->assertDatabaseCount('ordenes', 1);
        $this->assertDatabaseHas('orden_detalles', ['producto_id' => $mesa->id, 'destino_entrega' => 'mesa']);
        $this->assertDatabaseHas('orden_detalles', ['producto_id' => $llevar->id, 'destino_entrega' => 'llevar']);

        $fichas = collect($this->getJson('/api/kds/pedidos?fecha='.now()->toDateString().'&estacion=COCINA')
            ->assertOk()->assertJsonCount(2, 'ordenes')->json('ordenes'))->keyBy('destino_entrega');
        $this->assertSame($creada->json('orden.id'), $fichas['mesa']['id']);
        $this->assertSame($creada->json('orden.id'), $fichas['llevar']['id']);
        $this->assertSame('A', $fichas['mesa']['sufijo_ficha']);
        $this->assertSame('B', $fichas['llevar']['sufijo_ficha']);
        $this->assertSame('Comer aquí', $fichas['mesa']['detalles'][0]['producto']['nombre']);
        $this->assertSame('Retirar luego', $fichas['llevar']['detalles'][0]['producto']['nombre']);
    }

    public function test_un_adicional_de_otro_destino_conserva_la_letra_aunque_cada_estacion_vea_una_sola_ficha(): void
    {
        $this->travelTo(now()->setTime(12, 0));
        $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
        $rolMesero = Role::create(['nombre' => 'Mesero']);
        [$mesero, $meseroLlevar, $meseroDelivery] = collect(['Ana', 'Luis', 'Rosa'])
            ->map(fn (string $nombre) => User::factory()->create(['role_id' => $rolMesero->id, 'name' => $nombre]))
            ->all();
        $cliente = Cliente::create(['nombre' => 'Cliente mixto']);
        $categoria = Categoria::create(['nombre' => 'Platos']);
        $cocina = EstacionTrabajo::create(['codigo' => 'COCINA', 'nombre' => 'Cocina', 'activa' => true, 'orden' => 1]);
        $parrilla = EstacionTrabajo::create(['codigo' => 'PARRILLA', 'nombre' => 'Parrilla', 'activa' => true, 'orden' => 2]);
        $plato = Producto::create(['categoria_id' => $categoria->id, 'estacion_id' => $cocina->id,
            'nombre' => 'Plato para mesa', 'precio' => 20, 'activo' => true, 'maneja_stock' => false]);
        $extra = Producto::create(['categoria_id' => $categoria->id, 'estacion_id' => $parrilla->id,
            'nombre' => 'Extra para llevar', 'precio' => 30, 'activo' => true, 'maneja_stock' => false]);
        $adminToken = JWTAuth::fromUser($admin);
        $id = $this->withToken($adminToken)->postJson('/api/ordenes', [
            'cliente_id' => $cliente->id, 'tipo_orden' => 'dine-in', 'subtotal' => 20, 'total' => 20,
            'items' => [['producto_id' => $plato->id, 'cantidad' => 1, 'precio_unitario' => 20, 'destino_entrega' => 'mesa']],
        ])->assertCreated()->json('orden.id');
        $tablero = '/api/kds/pedidos?fecha='.now()->toDateString().'&orden_ids[]='.$id.'&estacion=';

        $this->getJson($tablero.'COCINA')->assertOk()->assertJsonPath('ordenes.0.sufijo_ficha', null);
        $this->withToken(JWTAuth::fromUser($mesero))->postJson('/api/servicio/ordenes/'.$id.'/adicionales', [
            'producto_id' => $extra->id, 'cantidad' => 1, 'destino_entrega' => 'llevar',
        ])->assertCreated();
        $this->assertDatabaseCount('ordenes', 1);
        $this->withToken($adminToken)->getJson($tablero.'PARRILLA')->assertOk()
            ->assertJsonPath('ordenes.0.mesero', null);
        foreach (['mesa' => $mesero, 'llevar' => $meseroLlevar] as $destino => $responsable) {
            $this->withToken(JWTAuth::fromUser($responsable))->postJson('/api/servicio/fichas/'.$id.'/tomar', [
                'destino_entrega' => $destino,
            ])->assertOk();
        }
        $this->withToken($adminToken);

        $verificar = function (string $lista) use ($tablero, $id, $plato, $extra, $mesero, $meseroLlevar) {
            $fichas = [['COCINA', 'mesa', 'A', $plato, $mesero], ['PARRILLA', 'llevar', 'B', $extra, $meseroLlevar]];
            foreach ($fichas as [$estacion, $destino, $letra, $producto, $responsable]) {
                $this->getJson($tablero.$estacion)->assertOk()->assertJsonCount(1, $lista)
                    ->assertJsonPath($lista.'.0.ficha_clave', $id.'-'.$destino)
                    ->assertJsonPath($lista.'.0.es_mixta', true)
                    ->assertJsonPath($lista.'.0.sufijo_ficha', $letra)
                    ->assertJsonPath($lista.'.0.mesero.id', $responsable->id)
                    ->assertJsonPath($lista.'.0.mesero.name', $responsable->name)
                    ->assertJsonMissingPath($lista.'.0.asignaciones_servicio')
                    ->assertJsonCount(1, $lista.'.0.detalles')
                    ->assertJsonPath($lista.'.0.detalles.0.producto_id', $producto->id);
            }
        };
        $verificar('ordenes');
        $orden = Orden::findOrFail($id);
        $orden->update(['tipo_flujo' => 'preorden', 'estado_preorden' => 'programada', 'fecha_programada' => now()->addHour()]);
        $verificar('preordenes_programadas');
        $orden->update(['fecha_programada' => now()->addMinutes(3)]);
        $verificar('ordenes');

        $orden->update(['tipo_flujo' => 'normal', 'estado_preorden' => null, 'fecha_programada' => null]);
        $this->withToken(JWTAuth::fromUser($meseroDelivery))->postJson('/api/servicio/ordenes/'.$id.'/adicionales', [
            'producto_id' => $extra->id, 'cantidad' => 1, 'destino_entrega' => 'delivery',
        ])->assertCreated();
        $this->postJson('/api/servicio/fichas/'.$id.'/tomar', ['destino_entrega' => 'delivery'])->assertOk();
        $fichasParrilla = collect($this->withToken($adminToken)->getJson($tablero.'PARRILLA')
            ->assertOk()->assertJsonCount(2, 'ordenes')->json('ordenes'))->keyBy('sufijo_ficha');
        $this->assertSame('Luis', $fichasParrilla['B']['mesero']['name']);
        $this->assertSame('Rosa', $fichasParrilla['C']['mesero']['name']);
    }

    public function test_combinacion_guarda_snapshot_y_llega_a_cocina_sin_perder_opciones(): void
    {
        $role = Role::create(['nombre' => 'Administrador']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $cliente = Cliente::create(['nombre' => 'Cliente combinación']);
        $categoria = Categoria::create(['nombre' => 'Pescados']);
        $cocina = EstacionTrabajo::create(['codigo' => 'COCINA', 'nombre' => 'Cocina', 'activa' => true, 'orden' => 1]);
        $parrilla = EstacionTrabajo::create(['codigo' => 'PARRILLA', 'nombre' => 'Parrilla', 'activa' => true, 'orden' => 2]);
        $producto = Producto::create(['categoria_id' => $categoria->id, 'estacion_id' => $cocina->id,
            'nombre' => 'Pescado', 'precio' => 50, 'activo' => true, 'maneja_stock' => false]);
        $grupo = Modificador::create(['nombre' => 'Guarniciones', 'tipo' => 'multiple',
            'requerido' => false, 'activo' => true, 'estacion_id' => $cocina->id]);
        $arroz = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Arroz batido',
            'precio_extra' => 0, 'activo' => true, 'maneja_stock' => false]);
        $ensalada = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Ensalada',
            'precio_extra' => 0, 'activo' => true, 'maneja_stock' => false]);
        $mote = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Mote',
            'precio_extra' => 0, 'activo' => true, 'maneja_stock' => false]);
        $terminos = Modificador::create(['nombre' => 'Términos de cocción', 'tipo' => 'unico',
            'requerido' => false, 'activo' => true, 'estacion_id' => $parrilla->id]);
        $bienCocido = ModificadorOpcion::create(['modificador_id' => $terminos->id, 'nombre' => 'Bien cocido',
            'precio_extra' => 0, 'activo' => true, 'maneja_stock' => false]);
        $producto->opciones()->attach([$arroz->id, $ensalada->id, $mote->id, $bienCocido->id]);
        $combinacion = ProductoCombinacion::create(['producto_id' => $producto->id, 'nombre' => 'Opción 2', 'activo' => true]);
        $combinacion->opciones()->attach([$arroz->id, $ensalada->id]);

        $this->withToken(JWTAuth::fromUser($user))->postJson('/api/ordenes', [
            'cliente_id' => $cliente->id, 'tipo_orden' => 'to-go', 'subtotal' => 50, 'total' => 50,
            'observaciones' => 'Entregar todo junto',
            'items' => [['producto_id' => $producto->id, 'combinacion_id' => $combinacion->id,
                'cantidad' => 1, 'precio_unitario' => 50, 'modificadores' => [
                    ['modificador_opcion_id' => $arroz->id, 'precio_extra' => 0],
                    ['modificador_opcion_id' => $mote->id, 'precio_extra' => 0],
                    ['modificador_opcion_id' => $bienCocido->id, 'precio_extra' => 0],
                ]]],
        ])->assertCreated();

        $this->assertDatabaseHas('orden_detalles', ['producto_combinacion_id' => $combinacion->id, 'combinacion_nombre' => 'Opción 2']);
        $this->assertDatabaseCount('orden_detalle_opciones', 3);
        $combinacion->update(['nombre' => 'Guarnición ligera']);
        $this->getJson('/api/kds/pedidos?fecha='.now()->toDateString().'&estacion=COCINA')
            ->assertOk()->assertJsonPath('ordenes.0.observaciones', 'Entregar todo junto')
            ->assertJsonPath('ordenes.0.detalles.0.combinacion_nombre', 'Guarnición ligera')
            ->assertJsonPath('ordenes.0.detalles.0.combinacion_resumen', 'Arroz batido y Mote')
            ->assertJsonPath('ordenes.0.detalles.0.combinacion_ajustes.0.nombre', 'Con Mote')
            ->assertJsonPath('ordenes.0.detalles.0.combinacion_ajustes.1.nombre', 'Sin Ensalada')
            ->assertJsonCount(2, 'ordenes.0.detalles.0.opciones');
        $this->getJson('/api/kds/pedidos?fecha='.now()->toDateString().'&estacion=PARRILLA')
            ->assertOk()->assertJsonPath('ordenes.0.detalles.0.opciones.0.modificador_opcion.nombre', 'Bien cocido')
            ->assertJsonCount(1, 'ordenes.0.detalles.0.opciones');

        $papa = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Papa hervida',
            'precio_extra' => 0, 'activo' => true, 'maneja_stock' => false]);
        $yuca = ModificadorOpcion::create(['modificador_id' => $grupo->id, 'nombre' => 'Yuca',
            'precio_extra' => 0, 'activo' => true, 'maneja_stock' => false]);
        $producto->opciones()->attach([$papa->id, $yuca->id]);
        $normal = ProductoCombinacion::create(['producto_id' => $producto->id, 'nombre' => 'Normal', 'activo' => true]);
        $normal->opciones()->attach([$papa->id, $yuca->id, $ensalada->id, $mote->id]);
        $this->postJson('/api/ordenes', [
            'cliente_id' => $cliente->id, 'tipo_orden' => 'to-go', 'subtotal' => 50, 'total' => 50,
            'items' => [['producto_id' => $producto->id, 'combinacion_id' => $normal->id,
                'cantidad' => 1, 'precio_unitario' => 50, 'modificadores' => [
                    ['modificador_opcion_id' => $yuca->id, 'precio_extra' => 0],
                    ['modificador_opcion_id' => $ensalada->id, 'precio_extra' => 0],
                ]]],
        ])->assertCreated();
        $this->getJson('/api/kds/pedidos?fecha='.now()->toDateString().'&estacion=COCINA')
            ->assertOk()
            ->assertJsonPath('ordenes.1.detalles.0.combinacion_nombre', 'Normal')
            ->assertJsonPath('ordenes.1.detalles.0.combinacion_resumen', 'Yuca y Ensalada');
    }

    public function test_pedido_nuevo_conserva_producto_categoria_y_guarniciones_en_ambas_estaciones(): void
    {
        $role = Role::create(['nombre' => 'Administrador']);
        $user = User::factory()->create(['role_id' => $role->id]);
        $cliente = Cliente::create(['nombre' => 'Cliente prueba']);
        $categoria = Categoria::create(['nombre' => 'Platos']);
        $cocina = EstacionTrabajo::firstOrCreate(['codigo' => 'COCINA'], ['nombre' => 'Cocina', 'activa' => true, 'orden' => 1]);
        $parrilla = EstacionTrabajo::firstOrCreate(['codigo' => 'PARRILLA'], ['nombre' => 'Parrilla', 'activa' => true, 'orden' => 2]);
        $producto = Producto::create(['categoria_id' => $categoria->id, 'estacion_id' => $parrilla->id,
            'nombre' => 'Carne', 'precio' => 30, 'activo' => true, 'maneja_stock' => false]);
        $modificador = Modificador::create(['nombre' => 'Guarnicion', 'tipo' => 'unico',
            'requerido' => false, 'activo' => true, 'estacion_id' => $cocina->id]);
        $opcion = ModificadorOpcion::create(['modificador_id' => $modificador->id, 'nombre' => 'Arroz',
            'precio_extra' => 0, 'activo' => true, 'maneja_stock' => false]);
        $producto->opciones()->attach($opcion->id);
        $this->withToken(JWTAuth::fromUser($user))->postJson('/api/ordenes', [
            'cliente_id' => $cliente->id, 'tipo_orden' => 'to-go', 'subtotal' => 30, 'total' => 30,
            'items' => [['producto_id' => $producto->id, 'cantidad' => 1, 'precio_unitario' => 30,
                'modificadores' => [['modificador_opcion_id' => $opcion->id, 'precio_extra' => 0]]]],
        ])->assertCreated();
        $rolMesero = Role::create(['nombre' => 'Mesero']);
        $mesero = User::factory()->create(['role_id' => $rolMesero->id, 'name' => 'Mesero de prueba']);
        \App\Models\Orden::firstOrFail()->update(['mesero_id' => $mesero->id]);
        foreach (['COCINA', 'PARRILLA'] as $estacion) {
            $response = $this->getJson('/api/kds/pedidos?fecha='.now()->toDateString().'&estacion='.$estacion)
                ->assertOk()->assertJsonCount(1, 'ordenes')
                ->assertJsonPath('ordenes.0.mesero.name', 'Mesero de prueba')
                ->assertJsonPath('ordenes.0.detalles.0.producto.nombre', 'Carne')
                ->assertJsonPath('ordenes.0.detalles.0.producto.categoria.nombre', 'Platos');
            if ($estacion === 'COCINA') {
                $response->assertJsonPath('ordenes.0.detalles.0.opciones.0.modificador_opcion.nombre', 'Arroz')
                    ->assertJsonPath('ordenes.0.detalles.0.bloqueado', true);
            }
        }
    }

    public function test_consulta_parcial_equivale_al_tablero_y_no_incluye_otras_fichas(): void
    {
        $this->test_pedido_nuevo_conserva_producto_categoria_y_guarniciones_en_ambas_estaciones();
        $producto = Producto::where('nombre', 'Carne')->firstOrFail();
        $opcion = ModificadorOpcion::where('nombre', 'Arroz')->firstOrFail();
        for ($i = 0; $i < 9; $i++) {
            $this->postJson('/api/ordenes', [
                'cliente_id' => Cliente::first()->id, 'tipo_orden' => 'to-go', 'subtotal' => 30, 'total' => 30,
                'items' => [['producto_id' => $producto->id, 'cantidad' => 1, 'precio_unitario' => 30,
                    'modificadores' => [['modificador_opcion_id' => $opcion->id, 'precio_extra' => 0]]]],
            ])->assertCreated();
        }
        foreach (['COCINA', 'PARRILLA'] as $estacion) {
            $url = '/api/kds/pedidos?fecha='.now()->toDateString().'&estacion='.$estacion;
            $completa = $this->getJson($url)->assertOk()->assertJsonCount(10, 'ordenes');
            $orden = $completa->json('ordenes.0');
            $parcial = $this->getJson($url.'&orden_ids[]='.$orden['id'])->assertOk()->assertJsonCount(1, 'ordenes');
            $this->assertSame($orden, $parcial->json('ordenes.0'));
            $this->assertSame([$orden['id']], $parcial->json('orden_ids'));
            $this->assertLessThan(strlen($completa->getContent()) / 3, strlen($parcial->getContent()));
            $this->getJson($url.'&orden_ids[]=999999')->assertOk()->assertJsonCount(0, 'ordenes');
            $this->getJson($url.'&orden_ids[]=invalido')->assertUnprocessable();
            $this->getJson($url.'&orden_ids[]='.$orden['id'].'&fecha=2000-01-01')->assertOk()->assertJsonCount(0, 'ordenes');
        }
    }

    public function test_consulta_parcial_respeta_la_estacion_del_usuario(): void
    {
        $this->test_pedido_nuevo_conserva_producto_categoria_y_guarniciones_en_ambas_estaciones();
        $role = Role::create(['nombre' => 'Cocinero']);
        $user = User::factory()->create(['role_id' => $role->id, 'estacion_id' => EstacionTrabajo::where('codigo', 'COCINA')->value('id')]);
        $this->withToken(JWTAuth::fromUser($user))
            ->getJson('/api/kds/pedidos?estacion=PARRILLA&orden_ids[]=1')->assertForbidden();
    }

    public function test_asignaciones_no_agregan_consultas_por_cada_pantalla(): void
    {
        $this->test_pedido_nuevo_conserva_producto_categoria_y_guarniciones_en_ambas_estaciones();
        $service = app(\App\Services\KdsAsignacionService::class);
        $estacion = EstacionTrabajo::where('codigo', 'PARRILLA')->firstOrFail();
        $user = User::firstOrFail();
        $service->registrarSesion($user, $estacion->id);
        $medir = function () use ($service, $estacion) {
            \Illuminate\Support\Facades\DB::enableQueryLog();
            \Illuminate\Support\Facades\DB::flushQueryLog();
            $service->sincronizarAsignaciones($estacion->id);
            $service->asignacionesParaEstacion($estacion->id);
            $count = count(\Illuminate\Support\Facades\DB::getQueryLog());
            \Illuminate\Support\Facades\DB::disableQueryLog();
            return $count;
        };
        $unaPantalla = $medir();
        foreach (range(1, 4) as $i) {
            $otro = User::factory()->create(['role_id' => $user->role_id]);
            $service->registrarSesion($otro, $estacion->id);
        }
        $this->assertSame($unaPantalla, $medir());
        $asignaciones = $service->asignacionesParaEstacion($estacion->id);
        $this->assertCount(1, $asignaciones);
        $this->assertSame($user->id, array_values($asignaciones)[0]['user_id']);
    }

    public function test_preorden_programada_y_activada_coincide_en_consulta_parcial(): void
    {
        $this->test_pedido_nuevo_conserva_producto_categoria_y_guarniciones_en_ambas_estaciones();
        $orden = \App\Models\Orden::firstOrFail();
        $orden->update(['tipo_flujo' => 'preorden', 'estado_preorden' => 'programada', 'fecha_programada' => now()->addMinutes(10)]);
        foreach (['programada', 'activada'] as $estado) {
            $orden->update(['estado_preorden' => $estado]);
            foreach (['COCINA', 'PARRILLA'] as $estacion) {
                $url = '/api/kds/pedidos?fecha='.now()->toDateString().'&estacion='.$estacion;
                $completa = $this->getJson($url)->assertOk();
                $parcial = $this->getJson($url.'&orden_ids[]='.$orden->id)->assertOk();
                $this->assertSame($completa->json('ordenes'), $parcial->json('ordenes'));
                $this->assertSame($completa->json('preordenes_programadas'), $parcial->json('preordenes_programadas'));
            }
        }
    }

    public function test_mesa_y_para_llevar_aparecen_en_ambas_estaciones_cinco_minutos_antes_sin_activarse(): void
    {
        $this->test_pedido_nuevo_conserva_producto_categoria_y_guarniciones_en_ambas_estaciones();
        $orden = \App\Models\Orden::firstOrFail();
        $orden->update([
            'tipo_orden' => 'to-go',
            'tipo_flujo' => 'preorden',
            'estado_preorden' => 'programada',
            'fecha_programada' => now()->addMinutes(4),
        ]);

        foreach (['COCINA', 'PARRILLA'] as $estacion) {
            $this->getJson('/api/kds/pedidos?fecha='.now()->toDateString().'&estacion='.$estacion)
                ->assertOk()
                ->assertJsonPath('ordenes.0.id', $orden->id)
                ->assertJsonPath('ordenes.0.preorden_temprana', true)
                ->assertJsonPath('ordenes.0.preorden_cliente_no_llego', false);
        }

        $this->assertSame('programada', $orden->fresh()->estado_preorden);
    }

    public function test_parrilla_recibe_y_cuenta_preorden_programada_desde_treinta_minutos_antes(): void
    {
        $this->test_pedido_nuevo_conserva_producto_categoria_y_guarniciones_en_ambas_estaciones();
        $orden = \App\Models\Orden::firstOrFail();
        $orden->update([
            'tipo_orden' => 'dine-in',
            'tipo_flujo' => 'preorden',
            'estado_preorden' => 'programada',
            'fecha_programada' => now()->addMinutes(20),
        ]);

        $this->getJson('/api/kds/pedidos?fecha='.now()->toDateString().'&estacion=PARRILLA')
            ->assertOk()
            ->assertJsonPath('ordenes.0.id', $orden->id)
            ->assertJsonPath('ordenes.0.preorden_temprana', true);
        $this->getJson('/api/kds/preordenes-proximas?fecha='.now()->toDateString().'&estacion=PARRILLA')
            ->assertOk()->assertJsonPath('ids.0', $orden->id);

        $this->getJson('/api/kds/pedidos?fecha='.now()->toDateString().'&estacion=COCINA')
            ->assertOk()->assertJsonCount(0, 'ordenes');
        $this->assertSame('programada', $orden->fresh()->estado_preorden);
    }

    public function test_delivery_se_activa_automaticamente_tres_minutos_antes(): void
    {
        $this->test_pedido_nuevo_conserva_producto_categoria_y_guarniciones_en_ambas_estaciones();
        $orden = \App\Models\Orden::firstOrFail();
        $orden->update([
            'tipo_orden' => 'delivery',
            'tipo_flujo' => 'preorden',
            'estado_preorden' => 'programada',
            'fecha_programada' => now()->addMinutes(2),
        ]);

        $this->getJson('/api/kds/pedidos?fecha='.now()->toDateString().'&estacion=COCINA')
            ->assertOk()
            ->assertJsonPath('ordenes.0.id', $orden->id)
            ->assertJsonPath('ordenes.0.estado_preorden', 'activada');

        $orden->refresh();
        $this->assertSame('activada', $orden->estado_preorden);
        $this->assertNotNull($orden->preorden_activada_en);
        $this->assertNull($orden->preorden_activada_por);
    }
}
