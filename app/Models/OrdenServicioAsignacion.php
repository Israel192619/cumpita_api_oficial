<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrdenServicioAsignacion extends Model
{
    protected $table = 'orden_servicio_asignaciones';

    protected $fillable = ['orden_id', 'destino_entrega', 'mesero_id', 'tomada_en'];

    protected $casts = ['tomada_en' => 'datetime'];

    public function mesero()
    {
        return $this->belongsTo(User::class, 'mesero_id');
    }

    public function orden()
    {
        return $this->belongsTo(Orden::class, 'orden_id');
    }
}
