<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PagoOrdenCorreccion extends Model
{
    protected $table = 'pago_orden_correcciones';

    protected $fillable = [
        'pago_orden_id',
        'user_id',
        'metodo_anterior',
        'metodo_nuevo',
        'caja_anterior_id',
        'caja_nueva_id',
        'monto_recibido_anterior',
        'cambio_devuelto_anterior',
        'motivo',
    ];

    protected $casts = [
        'monto_recibido_anterior' => 'decimal:2',
        'cambio_devuelto_anterior' => 'decimal:2',
    ];

    public function pago()
    {
        return $this->belongsTo(PagoOrden::class, 'pago_orden_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
