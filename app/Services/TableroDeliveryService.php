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
        return $mesero?->asignacion_delivery_automatica
            && mb_strtolower(trim($mesero->role?->nombre ?? '')) === 'mesero';
    }

    public function verificarMesero(?User $mesero): void
    {
        abort_unless($this->habilitado($mesero), 403, 'Administración debe habilitarte para delivery.');
    }

    public function pedidos(User $mesero, string $fecha): Builder
    {
        return Orden::query()->operativas()->deFechaOperativa($fecha)
            ->where('estado', '<>', 'cancelado')
            ->where(fn ($q) => $q->where('mesero_id', $mesero->id)->orWhereHas(
                'asignacionesServicio', fn ($q) => $q->where('destino_entrega', 'delivery')->where('mesero_id', $mesero->id)
            ));
    }

    /** Misma responsabilidad por destino que en Servicio. En una orden mixta solo cuenta la ficha de delivery. */
    public function esResponsable(Orden $orden, User $mesero): bool
    {
        $orden->loadMissing(['detalles', 'asignacionesServicio']);
        $destinos = app(OrdenDestinoService::class)->normalizarDestinos($orden, $orden->detalles->pluck('destino_entrega'));

        if (!$destinos->contains('delivery')) return false;

        $id = $destinos->count() > 1
            ? $orden->asignacionesServicio->firstWhere('destino_entrega', 'delivery')?->mesero_id
            : $orden->mesero_id;

        return (int) $id === (int) $mesero->id;
    }

    public function verificarPedido(Orden $orden, ?User $mesero): void
    {
        $this->verificarMesero($mesero);
        abort_unless($orden->estado !== 'cancelado'
            && in_array($orden->estado_solicitud, [null, 'aceptada'], true)
            && ($orden->tipo_flujo !== 'preorden' || $orden->estado_preorden === 'activada')
            && $this->esResponsable($orden, $mesero), 403, 'Esta ficha de delivery ya no está asignada a tu sesión.');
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

        $cajas = Caja::query()->where('user_id', $id)->where('estado', 'abierta')->orderBy('id')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->limit(2)->get();

        return $cajas->count() === 1 ? $cajas->first() : null;
    }
}
