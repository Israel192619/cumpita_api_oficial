<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AjusteStock extends Model
{
    protected $table = 'ajustes_stock';
    protected $hidden = ['operacion_costo_id', 'costo_compra_unitario', 'costo_promedio_resultante', 'proveedor_id', 'subtotal_compra', 'producto_comprado_id'];

    protected $fillable = [
        'producto_id', 'modificador_opcion_id', 'tipo', 'cantidad', 'stock_anterior', 'stock_final', 'motivo', 'usuario_id', 'revertido_por_ajuste_id', 'campo_stock',
        'operacion_costo_id', 'costo_compra_unitario', 'costo_promedio_resultante', 'proveedor_id', 'subtotal_compra', 'producto_comprado_id', 'pedido_compra_id',
    ];

    public function producto()
    {
        return $this->belongsTo(Producto::class);
    }

    public function modificadorOpcion() { return $this->belongsTo(ModificadorOpcion::class); }

    public function usuario()
    {
        return $this->belongsTo(User::class);
    }

    public function reversion()
    {
        return $this->belongsTo(self::class, 'revertido_por_ajuste_id');
    }
}
