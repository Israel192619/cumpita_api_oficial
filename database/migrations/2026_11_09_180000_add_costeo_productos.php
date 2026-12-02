<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->string('metodo_costo', 15)->nullable();
            $table->decimal('costo_unitario', 16, 4)->nullable();
            $table->json('receta_costos')->nullable();
        });
        Schema::table('modificador_opciones', fn (Blueprint $table) => $table->decimal('costo_unitario', 16, 4)->nullable());
        Schema::table('orden_detalles', function (Blueprint $table) {
            $table->decimal('costo_unitario', 16, 4)->nullable();
            $table->json('costo_partes')->nullable();
        });
        Schema::table('ajustes_stock', function (Blueprint $table) {
            $table->uuid('operacion_costo_id')->nullable()->unique();
            $table->decimal('costo_compra_unitario', 16, 4)->nullable();
            $table->decimal('costo_promedio_resultante', 16, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ajustes_stock', function (Blueprint $table) {
            $table->dropUnique(['operacion_costo_id']);
            $table->dropColumn(['operacion_costo_id', 'costo_compra_unitario', 'costo_promedio_resultante']);
        });
        Schema::table('orden_detalles', fn (Blueprint $table) => $table->dropColumn(['costo_unitario', 'costo_partes']));
        Schema::table('modificador_opciones', fn (Blueprint $table) => $table->dropColumn('costo_unitario'));
        Schema::table('productos', fn (Blueprint $table) => $table->dropColumn(['metodo_costo', 'costo_unitario', 'receta_costos']));
    }
};
