<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClienteProductoDescuento extends Model
{
    protected $table = 'cliente_producto_descuentos';
    protected $fillable = ['cliente_id', 'producto_id', 'tipo', 'valor', 'activo'];
    protected $casts = ['valor' => 'decimal:2', 'activo' => 'boolean'];

    public function producto() { return $this->belongsTo(Producto::class); }
    public function cliente() { return $this->belongsTo(Cliente::class); }
}
