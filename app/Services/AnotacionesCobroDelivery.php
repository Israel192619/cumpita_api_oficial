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
                'efectivo' => (bool) $nota->efectivo,
                'qr' => (bool) $nota->qr,
                'efectivo_centavos' => $nota->efectivo_centavos === null ? null : (int) $nota->efectivo_centavos,
                'qr_centavos' => $nota->qr_centavos === null ? null : (int) $nota->qr_centavos,
                'saldo_centavos' => (int) $nota->saldo_centavos,
            ]);
    }

    public function guardar(Orden $orden, int $mesero, string $revision, array $datos): void
    {
        $consulta = $this->nota($orden->id, $mesero);
        $nota = $consulta->lockForUpdate()->first();
        abort_unless(($nota?->revision ?? null) === $datos['revision_base'], 409,
            'La anotación cambió en otro dispositivo. Revisa las marcas antes de volver a guardar.');
        if (!$datos['efectivo'] && !$datos['qr']) {
            $consulta->delete();

            return;
        }

        $efectivo = $datos['efectivo'] ? $datos['efectivo_centavos'] : null;
        $qr = $datos['qr'] ? $datos['qr_centavos'] : null;
        $saldo = (int) $datos['saldo_centavos'];
        abort_if(($efectivo ?? 0) + ($qr ?? 0) > $saldo, 422, 'Los importes anotados superan el saldo de referencia.');

        // Conservar lo que se anotó incluso si Caja cambió el saldo mientras el mesero estaba sin señal.
        abort_if($saldo <= 0 && !$nota, 422, 'Ya no hay saldo para anotar en este pedido.');
        DB::table('servicio_delivery_anotaciones_cobro')->upsert([
            [
                'orden_id' => $orden->id, 'mesero_id' => $mesero, 'revision' => $revision,
                'efectivo' => (bool) $datos['efectivo'], 'qr' => (bool) $datos['qr'],
                'efectivo_centavos' => $efectivo, 'qr_centavos' => $qr, 'saldo_centavos' => $saldo,
            ],
        ], ['orden_id', 'mesero_id'], ['revision', 'efectivo', 'qr', 'efectivo_centavos', 'qr_centavos', 'saldo_centavos']);
    }

    /** El controlador llama dentro de la misma transacción del pago, con la orden bloqueada. */
    public function conciliar(int $orden, int $mesero, ?string $revision, array $partes): void
    {
        if ($revision === null) return;
        $consulta = $this->nota($orden, $mesero);
        $nota = $consulta->lockForUpdate()->first();
        abort_unless($nota && $nota->revision === $revision, 409, 'La anotación cambió. Vuelve a abrir el cobro.');

        $importes = collect($partes)->groupBy('metodo_pago')
            ->map(fn (Collection $filas) => (int) round($filas->sum('monto_aplicado') * 100));
        abort_unless($importes->has('efectivo') === (bool) $nota->efectivo && $importes->has('qr') === (bool) $nota->qr,
            422, 'Los métodos del cobro deben coincidir con las marcas. Corrige las marcas o registra ambos métodos.');
        foreach (['efectivo', 'qr'] as $metodo) {
            $centavos = $nota->{$metodo.'_centavos'};
            if ($centavos === null && ($nota->efectivo xor $nota->qr) && $nota->{$metodo}) {
                $centavos = $nota->saldo_centavos;
            }
            abort_if($centavos !== null && $importes->get($metodo) !== (int) $centavos,
                422, 'Corrige primero los montos de la anotación si el cobro real es diferente.');
        }
        $consulta->delete();
    }

    private function nota(int $orden, int $mesero): Builder
    {
        return DB::table('servicio_delivery_anotaciones_cobro')->where('orden_id', $orden)->where('mesero_id', $mesero);
    }
}
