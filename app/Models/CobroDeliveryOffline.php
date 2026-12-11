<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CobroDeliveryOffline extends Model
{
    protected $table = 'servicio_delivery_cobros_offline';
    protected $keyType = 'string';
    public $incrementing = false;

    protected $fillable = [
        'id', 'mesero_id', 'orden_id', 'numero_orden', 'metodo_pago', 'saldo_esperado',
        'monto_recibido', 'cambio_devuelto', 'referencia', 'estado', 'motivo', 'huella', 'pago_id',
    ];

    public function mesero(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mesero_id');
    }

    public function resumen(): array
    {
        return [
            'id' => $this->id,
            'orden_id' => $this->orden_id === null ? null : (int) $this->orden_id,
            'numero_orden' => (int) $this->numero_orden,
            'metodo_pago' => $this->metodo_pago,
            'monto_recibido' => (float) $this->monto_recibido,
            'cambio_devuelto' => (float) $this->cambio_devuelto,
            'referencia' => $this->referencia,
            'estado' => $this->estado,
            'motivo' => $this->motivo,
        ];
    }
}
