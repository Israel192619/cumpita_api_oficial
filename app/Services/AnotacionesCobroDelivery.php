<?php

namespace App\Services;

use App\Models\Orden;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AnotacionesCobroDelivery
{
    public function paraPedidos(int $mesero, array $pedidos): Collection
    {
        return DB::table('servicio_delivery_anotaciones_cobro')->where('mesero_id', $mesero)
            ->whereIn('orden_id', $pedidos)->get()->keyBy('orden_id')->map(fn ($nota) => [
                'revision' => $nota->revision,
                'monto_centavos' => (int) $nota->monto_centavos,
                'saldo_centavos' => (int) $nota->saldo_centavos,
            ]);
    }

    public function guardar(Orden $orden, int $mesero, string $revision, array $datos): void
    {
        $consulta = $this->nota($orden->id, $mesero);
        $nota = $consulta->lockForUpdate()->first();
        abort_unless(($nota?->revision ?? null) === $datos['revision_base'], 409,
            'La anotación cambió en otro dispositivo. Revisa el importe antes de volver a guardar.');
        if (!$datos['recibido']) {
            $consulta->delete();

            return;
        }

        $monto = (int) $datos['monto_centavos'];
        $saldo = (int) $datos['saldo_centavos'];
        abort_if($monto <= 0 || $monto > $saldo, 422, 'El importe debe ser positivo y no superar el saldo al anotar.');

        // Conservar lo que se anotó incluso si Caja cambió el saldo mientras el mesero estaba sin señal.
        abort_if($saldo <= 0 && !$nota, 422, 'Ya no hay saldo para anotar en este pedido.');
        DB::table('servicio_delivery_anotaciones_cobro')->upsert([
            [
                'orden_id' => $orden->id, 'mesero_id' => $mesero, 'revision' => $revision,
                'monto_centavos' => $monto, 'saldo_centavos' => $saldo,
            ],
        ], ['orden_id', 'mesero_id'], ['revision', 'monto_centavos', 'saldo_centavos']);
    }

    /** El controlador llama dentro de la misma transacción del pago, con la orden bloqueada. */
    public function conciliar(int $orden, int $mesero, string $revision, float $montoAplicado): void
    {
        $consulta = $this->nota($orden, $mesero);
        $nota = $consulta->lockForUpdate()->first();
        abort_unless($nota && $nota->revision === $revision, 409, 'La anotación cambió. Vuelve a abrir el cobro.');

        $total = (int) round($montoAplicado * 100);
        abort_unless($total === (int) $nota->monto_centavos, 422,
            'Ajusta el importe anotado si el total del cobro real es diferente.');
        $consulta->delete();
    }

    private function nota(int $orden, int $mesero): Builder
    {
        return DB::table('servicio_delivery_anotaciones_cobro')->where('orden_id', $orden)->where('mesero_id', $mesero);
    }
}
