<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('asignacion_mesa_automatica')->default(true);
            $table->boolean('asignacion_llevar_automatica')->default(true);
            $table->boolean('acceso_tablero_delivery')->default(false);
        });
        Schema::table('servicio_delivery_configuracion', function (Blueprint $table) {
            $table->boolean('ultima_vez_activa')->default(true);
        });

        $preferencia = DB::table('servicio_delivery_preferencias as p')
            ->join('users as u', 'u.id', '=', 'p.mesero_id')
            ->where('u.asignacion_delivery_automatica', true)
            ->orderBy('p.mesero_id')->value('p.ultima_vez_activa');

        DB::table('servicio_delivery_configuracion')->updateOrInsert(
            ['id' => 1],
            ['ultima_vez_activa' => $preferencia ?? true]
        );
    }

    public function down(): void
    {
        Schema::table('servicio_delivery_configuracion', fn (Blueprint $table) => $table->dropColumn('ultima_vez_activa'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn([
            'asignacion_mesa_automatica', 'asignacion_llevar_automatica', 'acceso_tablero_delivery',
        ]));
    }
};
