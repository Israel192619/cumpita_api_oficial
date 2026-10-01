<?php

namespace Tests\Unit;

use App\Events\OrdenCocinaActualizadaEvent;
use App\Events\OrdenCreadaEvent;
use App\Events\AtencionCocinaSolicitadaEvent;
use App\Events\ServicioSesionActualizadaEvent;
use App\Events\ServicioFichaActualizadaEvent;
use App\Models\Orden;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use PHPUnit\Framework\TestCase;

class OrdenBroadcastPayloadTest extends TestCase
{
    public function test_orden_creada_solo_publica_identificador_y_tipo(): void
    {
        $orden = new Orden();
        $orden->id = 125;

        $payload = (new OrdenCreadaEvent($orden))->broadcastWith();

        $this->assertSame(['tipo' => 'orden_creada', 'orden_id' => 125], $payload);
        $this->assertLessThan(100, strlen(json_encode($payload)));
        $this->assertInstanceOf(ShouldBroadcastNow::class, new OrdenCreadaEvent($orden));
    }

    public function test_orden_actualizada_solo_publica_identificador_y_tipo(): void
    {
        $orden = new Orden();
        $orden->id = 125;

        $payload = (new OrdenCocinaActualizadaEvent($orden, range(1, 100)))->broadcastWith();

        $this->assertSame(['tipo' => 'orden_actualizada', 'orden_id' => 125], $payload);
        $this->assertLessThan(100, strlen(json_encode($payload)));
        $this->assertInstanceOf(ShouldBroadcastNow::class, new OrdenCocinaActualizadaEvent($orden));
        $this->assertInstanceOf(\Illuminate\Contracts\Events\ShouldDispatchAfterCommit::class, new OrdenCocinaActualizadaEvent($orden));
    }

    public function test_sesion_de_servicio_publica_solo_identificadores_minimos(): void
    {
        $payload = (new ServicioSesionActualizadaEvent('sesion_iniciada', 7, 'sesion-123'))->broadcastWith();

        $this->assertSame([
            'tipo' => 'sesion_iniciada', 'user_id' => 7, 'session_id' => 'sesion-123',
        ], $payload);
        $this->assertLessThan(120, strlen(json_encode($payload)));
    }

    public function test_cocina_incluye_estados_para_actualizar_servicio_sin_otra_consulta(): void
    {
        $orden = new Orden();
        $orden->id = 125;
        $detalles = [['id' => 42, 'listo' => true, 'servido' => true]];
        $payload = (new OrdenCocinaActualizadaEvent($orden, [], 'kds', $detalles))->broadcastWith();
        $this->assertSame($detalles, $payload['detalles']);
        $this->assertSame('kds', $payload['origen']);
    }

    public function test_toque_de_servicio_identifica_la_ficha_virtual_y_al_mesero(): void
    {
        $evento = new AtencionCocinaSolicitadaEvent(5, 'mesa', 7, 'Marco');
        $this->assertSame([
            'orden_id' => 5,
            'destino_entrega' => 'mesa',
            'solicitado_por_id' => 7,
            'solicitado_por' => 'Marco',
        ], $evento->broadcastWith());
        $this->assertInstanceOf(ShouldBroadcastNow::class, $evento);
    }

    public function test_actualizacion_de_servicio_identifica_la_mitad_del_pedido_mixto(): void
    {
        $orden = new Orden();
        $orden->id = 5;
        $evento = ServicioFichaActualizadaEvent::desdeOrden(
            $orden,
            'tomada',
            ['id' => 5, 'ficha_clave' => '5-llevar', 'mesero_id' => 7],
            'llevar',
        );

        $this->assertSame(7, $evento->meseroId);
        $this->assertSame('llevar', $evento->broadcastWith()['destino_entrega']);
        $this->assertSame('5-llevar', $evento->broadcastWith()['ficha']['ficha_clave']);
    }

}
