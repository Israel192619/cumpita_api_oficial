<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AtencionCocinaSolicitadaEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $ordenId,
        public string $destinoEntrega,
        public int $solicitadoPorId,
        public string $solicitadoPor,
    ) {}

    public function broadcastOn(): array
    {
        return [new Channel('canal-ordenes')];
    }

    public function broadcastAs(): string
    {
        return 'AtencionCocinaSolicitada';
    }

    public function broadcastWith(): array
    {
        return [
            'orden_id' => $this->ordenId,
            'destino_entrega' => $this->destinoEntrega,
            'solicitado_por_id' => $this->solicitadoPorId,
            'solicitado_por' => $this->solicitadoPor,
        ];
    }
}
