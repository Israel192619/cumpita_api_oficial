<?php

namespace App\Models;

use App\Services\DiarioCosto;

trait RegistraInventario
{
    public bool $aplicandoDiario = false;

    public ?array $reposicionCosto = null;

    // Eloquent invokes this for both save() and atomic increment/decrement.
    public function syncChanges()
    {
        parent::syncChanges();
        if (! $this->aplicandoDiario && $this->wasChanged(['stock', 'costo_unitario', 'maneja_stock', 'metodo_costo'])) {
            $tipo = $this->reposicionCosto ? 'reposicion' :
                ($this->wasChanged(['costo_unitario', 'maneja_stock', 'metodo_costo']) ? 'configuracion' : 'stock');
            DiarioCosto::registrar(DiarioCosto::clave($this), $tipo, [
                'antes' => (int) $this->getRawOriginal('stock'), 'despues' => (int) $this->stock,
                'base' => $this->getRawOriginal('costo_unitario'), 'final' => $this->costo_unitario,
                'origen' => $this->reposicionCosto,
            ]);
            $this->reposicionCosto = null;
        }

        return $this;
    }
}
