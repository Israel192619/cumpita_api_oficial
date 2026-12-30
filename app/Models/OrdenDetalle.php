<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrdenDetalle extends Model
{
    protected function finishSave(array $options)
    {
        if ($this->isDirty('costo_partes') || $this->wasRecentlyCreated && $this->costo_partes) {
            \App\Services\DiarioCosto::vincular($this);
        }
        parent::finishSave($options);
    }

    protected static function booted(): void
    {
        static::saved(fn (OrdenDetalle $detalle) => app(\App\Services\KdsEstacionService::class)->sincronizarDetalle($detalle));
    }

    protected $table = 'orden_detalles'; 
    protected $hidden = ['costo_revisado', 'costo_unitario', 'costo_partes'];

    protected $fillable = [
        'orden_id',
        'producto_id',
        'producto_combinacion_id',
        'combinacion_nombre',
        'estacion_id',
        'cantidad',
        'precio_unitario',
        'descuento_tipo',
        'descuento_valor',
        'descuento_unitario',
        'costo_unitario',
        'costo_partes',
        'nota',
        'destino_entrega',
        'estado_cocina',
        'fecha_servido',
    ];

    protected $casts = [
        'cantidad' => 'integer',
        'precio_unitario' => 'decimal:2',
        'descuento_valor' => 'decimal:2',
        'descuento_unitario' => 'decimal:2',
        'costo_unitario' => 'decimal:4',
        'costo_partes' => 'array',
        'nota' => 'string',
        'fecha_servido' => 'datetime',
    ];

    /**
     * Relación con Orden
     */
    public function orden()
    {
        return $this->belongsTo(Orden::class);
    }

    /**
     * Relación con Producto
     */
    public function producto()
    {
        return $this->belongsTo(Producto::class);
    }

    /**
     * Relación con las opciones del detalle
     */
    public function opciones()
    {
        return $this->hasMany(OrdenDetalleOpcion::class);
    }

    public function combinacion()
    {
        return $this->belongsTo(ProductoCombinacion::class, 'producto_combinacion_id');
    }

    /** Estación congelada cuando se creó el detalle; no depende de cambios posteriores del producto. */
    public function estacion()
    {
        return $this->belongsTo(EstacionTrabajo::class, 'estacion_id');
    }

    public function estadosEstacion()
    {
        return $this->hasMany(OrdenDetalleEstacion::class, 'orden_detalle_id');
    }

    public function historialCambios()
    {
        return $this->hasMany(HistorialCambioOrden::class, 'orden_detalle_id');
    }
}
