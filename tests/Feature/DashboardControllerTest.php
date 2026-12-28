<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\EstacionTrabajo;
use App\Models\Orden;
use App\Models\OrdenDetalle;
use App\Models\PagoOrden;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class DashboardControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_calcula_periodo_y_mantiene_operacion_e_inventario_actuales(): void
    {
        $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
        $categoria = Categoria::create(['nombre' => 'Platos']);
        $subcategoria = Categoria::create(['nombre' => 'Pescados', 'parent_id' => $categoria->id]);
        $otraCategoria = Categoria::create(['nombre' => 'Entradas']);
        $cocina = EstacionTrabajo::create(['nombre' => 'Cocina', 'codigo' => 'COCINA', 'activa' => true, 'orden' => 1]);
        $parrilla = EstacionTrabajo::create(['nombre' => 'Parrilla', 'codigo' => 'PARRILLA', 'activa' => true, 'orden' => 2]);
        $pescado = Producto::create([
            'categoria_id' => $subcategoria->id, 'estacion_id' => $parrilla->id, 'nombre' => 'Pescado',
            'precio' => 50, 'activo' => true, 'maneja_stock' => true, 'stock' => 2, 'stock_minimo' => 3,
        ]);
        $sopa = Producto::create([
            'categoria_id' => $otraCategoria->id, 'estacion_id' => $cocina->id, 'nombre' => 'Sopa',
            'precio' => 20, 'activo' => true, 'maneja_stock' => false,
        ]);
        $orden = Orden::create([
            'user_id' => $admin->id, 'numero_orden' => 10, 'subtotal' => 120, 'descuento' => 0,
            'total' => 120, 'estado' => 'preparando', 'estado_pago' => 'parcial', 'tipo_flujo' => 'normal',
        ]);
        OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $pescado->id,
            'estacion_id' => $parrilla->id, 'cantidad' => 2, 'precio_unitario' => 50, 'estado_cocina' => 'pendiente']);
        OrdenDetalle::create(['orden_id' => $orden->id, 'producto_id' => $sopa->id,
            'estacion_id' => $cocina->id, 'cantidad' => 1, 'precio_unitario' => 20, 'estado_cocina' => 'pendiente']);

        PagoOrden::create(['id_orden' => $orden->id, 'monto_recibido' => 80, 'monto_pagado' => 80,
            'cambio_devuelto' => 0, 'metodo_pago' => 'qr', 'tipo_pago' => 'pago', 'fecha_pago' => now()]);
        PagoOrden::create(['id_orden' => $orden->id, 'monto_recibido' => 20, 'monto_pagado' => 20,
            'cambio_devuelto' => 0, 'metodo_pago' => 'efectivo', 'tipo_pago' => 'pago', 'fecha_pago' => now()]);
        PagoOrden::create(['id_orden' => $orden->id, 'monto_recibido' => -10, 'monto_pagado' => -10,
            'cambio_devuelto' => 0, 'metodo_pago' => 'qr', 'tipo_pago' => 'devolucion', 'fecha_pago' => now()]);
        Orden::create(['user_id' => $admin->id, 'numero_orden' => 11, 'subtotal' => 0, 'descuento' => 0,
            'total' => 0, 'estado' => 'pendiente', 'estado_pago' => 'pendiente', 'tipo_flujo' => 'preorden',
            'estado_preorden' => 'programada', 'fecha_programada' => now()]);

        $fecha = now()->toDateString();
        $this->withToken(JWTAuth::fromUser($admin))->getJson("/api/dashboard?desde={$fecha}&hasta={$fecha}")
            ->assertOk()
            ->assertJsonPath('kpis.venta_total', 90)
            ->assertJsonPath('kpis.qr', 70)
            ->assertJsonPath('kpis.efectivo', 20)
            ->assertJsonPath('kpis.cantidad_ordenes', 1)
            ->assertJsonPath('kpis.ticket_promedio', 90)
            ->assertJsonPath('operacion.ordenes_pendientes', 1)
            ->assertJsonPath('operacion.cocina_pendientes', 1)
            ->assertJsonPath('operacion.parrilla_pendientes', 1)
            ->assertJsonPath('operacion.preordenes_programadas', 1)
            ->assertJsonPath('productos_por_agotar.0.nombre', 'Pescado')
            ->assertJsonPath('productos_mas_vendidos.0.nombre', 'Pescado')
            ->assertJsonPath('productos_mas_vendidos.0.cantidad', 2);

        $token = JWTAuth::fromUser($admin);
        $this->withToken($token)->getJson("/api/dashboard?desde={$fecha}&hasta={$fecha}&categoria_id={$categoria->id}")
            ->assertOk()
            ->assertJsonCount(1, 'productos_mas_vendidos')
            ->assertJsonPath('productos_mas_vendidos.0.nombre', 'Pescado');
        $this->withToken($token)->getJson("/api/dashboard?desde={$fecha}&hasta={$fecha}&subcategoria_id={$subcategoria->id}")
            ->assertOk()
            ->assertJsonCount(1, 'productos_mas_vendidos')
            ->assertJsonPath('productos_mas_vendidos.0.nombre', 'Pescado');
    }

    public function test_dashboard_solo_admite_administracion_y_valida_periodo(): void
    {
        $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
        $mesero = User::factory()->create(['role_id' => Role::create(['nombre' => 'Mesero'])->id]);

        $this->withToken(JWTAuth::fromUser($mesero))->getJson('/api/dashboard?desde=2026-08-01&hasta=2026-08-18')
            ->assertForbidden();
        $this->withToken(JWTAuth::fromUser($admin))->getJson('/api/dashboard?desde=2026-08-18&hasta=2026-08-01')
            ->assertUnprocessable();
    }

    public function test_actividad_separa_dias_trabajados_de_cobros_y_saldos(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-10 00:05:00', 'America/La_Paz'));
        $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
        $mesero = User::factory()->create(['role_id' => Role::create(['nombre' => 'Mesero'])->id]);
        $base = [
            'user_id' => $admin->id, 'subtotal' => 120, 'descuento' => 0, 'total' => 120,
            'estado' => 'pendiente', 'estado_pago' => 'pendiente', 'tipo_flujo' => 'normal',
        ];
        $orden = Orden::create(array_replace($base, ['numero_orden' => 1, 'fecha_orden' => '2026-11-30 23:55:00']));
        Orden::create(array_replace($base, [
            'numero_orden' => 2, 'tipo_flujo' => 'preorden', 'estado_preorden' => 'activada',
            'fecha_orden' => '2026-12-02 10:00:00', 'preorden_activada_en' => '2026-12-03 12:00:00',
        ]));
        Orden::create(array_replace($base, [
            'numero_orden' => 3, 'tipo_flujo' => 'preorden', 'estado_preorden' => 'programada',
            'fecha_orden' => '2026-12-04 10:00:00',
        ]));
        Orden::create(array_replace($base, ['numero_orden' => 4, 'fecha_orden' => '2026-12-04 10:00:00', 'estado' => 'cancelado']));
        Orden::create(array_replace($base, ['numero_orden' => 5, 'fecha_orden' => '2026-12-04 10:00:00', 'estado_solicitud' => 'pendiente']));
        foreach ([['qr', 'pago', 80], ['efectivo', 'pago', 20], ['qr', 'devolucion', -10]] as [$metodo, $tipo, $monto]) {
            PagoOrden::create([
                'id_orden' => $orden->id, 'metodo_pago' => $metodo, 'tipo_pago' => $tipo,
                'monto_recibido' => $monto, 'monto_pagado' => $monto, 'cambio_devuelto' => 0,
                'fecha_pago' => '2026-12-01 00:10:00',
            ]);
        }

        $url = '/api/dashboard/actividad?mes=2026-12';
        $this->withToken(JWTAuth::fromUser($mesero))->getJson($url)->assertForbidden();
        $this->withToken(JWTAuth::fromUser($admin))->getJson($url)
            ->assertOk()
            ->assertJsonPath('hoy', '2026-12-10')
            ->assertExactJson([
                'hoy' => '2026-12-10',
                'dias' => [
                    ['fecha' => '2026-11-30', 'ordenes' => 1, 'movimientos' => 0,
                        'vendido' => 120, 'saldo_actual' => 30, 'cobrado' => 0],
                    ['fecha' => '2026-12-01', 'ordenes' => 0, 'movimientos' => 3,
                        'vendido' => 0, 'saldo_actual' => 0, 'cobrado' => 90],
                    ['fecha' => '2026-12-03', 'ordenes' => 1, 'movimientos' => 0,
                        'vendido' => 120, 'saldo_actual' => 120, 'cobrado' => 0],
                ],
            ]);
        $this->getJson('/api/dashboard/actividad?mes=2026-13')->assertUnprocessable();
    }

    public function test_no_suma_apertura_antigua_si_se_cierra_hoy_y_se_abre_otra_caja(): void
    {
        $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
        $this->travelTo(\Carbon\Carbon::parse('2026-11-28 12:00:00'));
        $anterior = \App\Models\Caja::create(['user_id'=>$admin->id,'monto_apertura'=>400,'fecha_apertura'=>'2026-11-26 11:40:51','fecha_cierre'=>'2026-11-28 11:21:37','estado'=>'cerrada']);
        $actual = \App\Models\Caja::create(['user_id'=>$admin->id,'monto_apertura'=>400,'fecha_apertura'=>'2026-11-28 11:21:47','estado'=>'abierta']);
        $this->withToken(JWTAuth::fromUser($admin))->getJson('/api/dashboard?desde=2026-11-28&hasta=2026-11-28')
            ->assertOk()->assertJsonPath('kpis.monto_apertura',400)->assertJsonPath('kpis.efectivo_esperado',400)->assertJsonPath('kpis.total_caja_qr',400);
        $this->getJson('/api/dashboard?desde=2026-11-26&hasta=2026-11-28')->assertOk()->assertJsonPath('kpis.monto_apertura',800);
        $this->assertSame('400.00',$anterior->fresh()->monto_apertura);$this->assertSame('400.00',$actual->fresh()->monto_apertura);
        $this->assertSame('cerrada',$anterior->fresh()->estado);$this->assertDatabaseCount('cajas',2);
    }

    public function test_conserva_movimientos_de_hoy_en_cajas_antiguas_sin_repetir_su_apertura(): void
    {
        $admin = User::factory()->create(['role_id' => Role::create(['nombre' => 'Administrador'])->id]);
        $this->travelTo(\Carbon\Carbon::parse('2026-11-28 12:00:00'));
        $caja = \App\Models\Caja::create(['user_id'=>$admin->id,'monto_apertura'=>400,'fecha_apertura'=>'2026-11-26 11:40:51','estado'=>'abierta']);
        \App\Models\MovimientoCaja::create(['caja_id'=>$caja->id,'usuario_id'=>$admin->id,'tipo'=>'INGRESO','monto'=>100,'motivo'=>'Ingreso hoy','estado'=>'ACTIVO']);
        \App\Models\MovimientoCaja::create(['caja_id'=>$caja->id,'usuario_id'=>$admin->id,'tipo'=>'RETIRO','monto'=>20,'motivo'=>'Retiro hoy','estado'=>'ACTIVO']);
        \App\Models\GastoCaja::create(['caja_id'=>$caja->id,'usuario_id'=>$admin->id,'categoria'=>'OTROS','concepto'=>'Gasto hoy','monto'=>10,'estado'=>'ACTIVO']);
        $this->withToken(JWTAuth::fromUser($admin))->getJson('/api/dashboard?desde=2026-11-28&hasta=2026-11-28')
            ->assertOk()->assertJsonPath('kpis.monto_apertura',0)->assertJsonPath('kpis.ingresos_caja',100)->assertJsonPath('kpis.retiros_caja',20)->assertJsonPath('kpis.gastos_caja',10)->assertJsonPath('kpis.efectivo_esperado',70);
    }
}
