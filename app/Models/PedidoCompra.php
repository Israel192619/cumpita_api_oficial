<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PedidoCompra extends Model
{
    protected $table = 'pedidos_compra';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['firma', 'busqueda', 'secuencia'];

    protected $casts = ['lineas' => 'array', 'recibido_en' => 'immutable_datetime', 'total' => 'decimal:2', 'pagado' => 'decimal:2', 'version' => 'integer'];

    protected $appends = ['vence_en', 'editable', 'saldo', 'favor', 'pago'];

    public function getVenceEnAttribute()
    {
        return $this->recibido_en?->addDays(30);
    }

    public function getEditableAttribute(): bool
    {
        return $this->estado === 'pendiente' || ($this->estado === 'recibido' && $this->secuencia && $this->vence_en->isFuture());
    }

    public function getSaldoAttribute(): float
    {
        return $this->estado === 'cancelado' ? 0 : max(0, round($this->total - $this->pagado, 2));
    }

    public function getFavorAttribute(): float
    {
        return max(0, round($this->pagado - ($this->estado === 'cancelado' ? 0 : $this->total), 2));
    }

    public function getPagoAttribute(): string
    {
        if ($this->favor) {
            return $this->resolucion ?? 'reembolso_pendiente';
        }
        if ($this->estado === 'cancelado') {
            return 'anulado';
        }

        return ! $this->saldo ? 'pagado' : ($this->pagado > 0 ? 'parcial' : 'sin_pagar');
    }
}
