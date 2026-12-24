<?php

namespace App\Services;

use App\Models\Caja;
use App\Models\Orden;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class TableroDeliveryService
{
    public function habilitado(?User $mesero): bool
    {
        return $mesero?->tieneTableroDelivery()
            && mb_strtolower(trim($mesero->role?->nombre ?? '')) === 'mesero';
    }

    public function verificarMesero(?User $mesero): void
    {
        abort_unless($this->habilitado($mesero), 403, 'Administración debe habilitarte para delivery.');
    }

    public function pedidos(string $fecha): Builder
    {
        return Orden::query()->operativas()->deFechaOperativa($fecha)
            ->where('estado', '<>', 'cancelado')
            ->where(fn ($q) => $q->where('tipo_orden', 'delivery')
                ->orWhereHas('detalles', fn ($detalle) => $detalle->where('destino_entrega', 'delivery')));
    }

    public function esDelivery(Orden $orden): bool
    {
        $orden->loadMissing('detalles');

        return app(OrdenDestinoService::class)
            ->normalizarDestinos($orden, $orden->detalles->pluck('destino_entrega'))
            ->contains('delivery');
    }

    public function verificarPedido(Orden $orden, ?User $mesero): void
    {
        $this->verificarMesero($mesero);
        abort_unless($orden->estado !== 'cancelado'
            && in_array($orden->estado_solicitud, [null, 'aceptada'], true)
            && ($orden->tipo_flujo !== 'preorden' || $orden->estado_preorden === 'activada')
            && $this->esDelivery($orden), 403, 'Este pedido ya no está disponible en el tablero de delivery.');
    }

    public function responsableCajaId(): ?int
    {
        $id = DB::table('servicio_delivery_configuracion')->where('id', 1)->value('caja_responsable_id');

        return $id === null ? null : (int) $id;
    }

    public function cajaEfectivo(bool $bloquear = false): ?Caja
    {
        $id = $this->responsableCajaId();
        if ($id === null) return null;

        $abiertas = Caja::query()->where('estado', 'abierta')->orderBy('id');
        $propias = (clone $abiertas)->where('user_id', $id)
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->limit(2)->get();
        if ($propias->isNotEmpty()) return $propias->count() === 1 ? $propias->first() : null;

        $compartidas = $abiertas->whereHas('usuarios', fn ($usuarios) => $usuarios->whereKey($id))
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->limit(2)->get();

        return $compartidas->count() === 1 ? $compartidas->first() : null;
    }
}
