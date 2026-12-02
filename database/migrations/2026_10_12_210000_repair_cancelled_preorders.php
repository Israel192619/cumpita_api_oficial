<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('ordenes')
            ->where('tipo_flujo', 'preorden')
            ->where('estado', 'cancelado')
            ->where('estado_preorden', '!=', 'cancelada')
            ->update([
                'estado_preorden' => 'cancelada',
                'preorden_cancelada_en' => DB::raw('COALESCE(preorden_cancelada_en, updated_at)'),
            ]);
    }

    public function down(): void
    {
        // No se restauran estados inconsistentes que permitían reactivar cancelaciones.
    }
};
