<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('orden_detalles')
            ->whereIn('orden_id', DB::table('ordenes')->select('id')->where('tipo_orden', 'delivery'))
            ->where('destino_entrega', 'llevar')
            ->update(['destino_entrega' => 'delivery']);
    }

    public function down(): void
    {
        DB::table('orden_detalles')
            ->where('destino_entrega', 'delivery')
            ->update(['destino_entrega' => 'llevar']);
    }
};
