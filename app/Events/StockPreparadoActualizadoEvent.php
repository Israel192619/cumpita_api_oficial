<?php

namespace App\Events;

use App\Models\Producto;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class StockPreparadoActualizadoEvent implements ShouldBroadcastNow, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public int $productoId) {}

    public function broadcastOn(): array { return [new Channel('canal-ordenes')]; }
    public function broadcastAs(): string { return 'StockPreparadoActualizado'; }

    public function broadcastWith(): array
    {
        $producto = Producto::find($this->productoId);
        return [
            'producto_id' => $this->productoId,
            'producto' => $producto?->nombre,
            'stock_total' => (int) ($producto?->stock ?? 0),
            'stock_preparado' => (int) ($producto?->stock_preparado ?? 0),
            'faltan_preparar' => (int) ($producto?->stock_pendiente_preparar ?? 0),
        ];
    }
}
