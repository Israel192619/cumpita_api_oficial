<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orden_detalles', function (Blueprint $table) {
            $table->string('destino_entrega', 12)->default('mesa')->after('nota')->index();
        });

        DB::table('orden_detalles')
            ->whereIn('orden_id', DB::table('ordenes')->whereIn('tipo_orden', ['to-go', 'delivery'])->select('id'))
            ->update(['destino_entrega' => 'llevar']);
    }

    public function down(): void
    {
        Schema::table('orden_detalles', fn (Blueprint $table) => $table->dropColumn('destino_entrega'));
    }
};
