<?php

namespace App\Services;

use App\Models\Caja;
use App\Models\Orden;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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

    /** @return array{caja: ?Caja, cajas: Collection, aviso: ?string} */
    public function estadoCajaEfectivo(bool $bloquear = false): array
    {
        $configuracion = DB::table('servicio_delivery_configuracion')->where('id', 1)
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->first();
        $abiertas = Caja::query()->where('estado', 'abierta')->orderBy('id')
            ->when($bloquear, fn ($q) => $q->lockForUpdate())->get();
        $caja = $abiertas->count() === 1 ? $abiertas->first() : null;

        if ($abiertas->count() > 1) {
            if ($configuracion?->caja_efectivo_id) {
                $caja = $abiertas->find($configuracion->caja_efectivo_id);
            } elseif ($configuracion?->caja_responsable_id) {
                // Respeta la selección anterior si identifica una sola caja física.
                $caja = $this->cajaDelResponsable($abiertas, (int) $configuracion->caja_responsable_id);
            }
        }

        $aviso = $caja ? null : ($abiertas->isEmpty()
            ? 'Abre una caja para registrar los cobros de Delivery en efectivo.'
            : 'Hay varias cajas abiertas. Elige una en Administración → Configuración para cobrar en efectivo.');

        return ['caja' => $caja, 'cajas' => $abiertas, 'aviso' => $aviso];
    }

    private function cajaDelResponsable(Collection $abiertas, int $responsable): ?Caja
    {
        $propias = $abiertas->where('user_id', $responsable);
        if ($propias->isNotEmpty()) {
            return $propias->count() === 1 ? $propias->first() : null;
        }

        $compartidas = Caja::query()->whereKey($abiertas->modelKeys())
            ->whereHas('usuarios', fn ($usuarios) => $usuarios->whereKey($responsable))->pluck('id');

        return $compartidas->count() === 1 ? $abiertas->find($compartidas->first()) : null;
    }

    public function bloquearConfiguracionCaja(): void
    {
        DB::table('servicio_delivery_configuracion')->where('id', 1)->lockForUpdate()->first();
    }

    public function seleccionarCajaEfectivo(int $id): void
    {
        DB::transaction(function () use ($id) {
            $this->bloquearConfiguracionCaja();
            abort_unless(Caja::query()->whereKey($id)->where('estado', 'abierta')->lockForUpdate()->first(),
                422, 'Esa caja se cerró. Elige otra caja abierta.');
            DB::table('servicio_delivery_configuracion')->where('id', 1)->update([
                'caja_efectivo_id' => $id,
                'caja_responsable_id' => null,
            ]);
        }, 3);
    }

    public function cajaParaCobro(?int $esperada): Caja
    {
        $estado = $this->estadoCajaEfectivo(true);
        $caja = $estado['caja'];
        abort_if($esperada !== null && (int) $caja?->id !== $esperada, 409,
            'La caja de efectivo cambió. Vuelve a abrir el cobro para confirmar dónde se registrará.');
        abort_unless($caja, 422, $estado['aviso']);

        return $caja;
    }
}
