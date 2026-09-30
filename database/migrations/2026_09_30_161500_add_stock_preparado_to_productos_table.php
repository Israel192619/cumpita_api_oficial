<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            $table->boolean('maneja_stock_preparado')->default(false)->after('stock_minimo');
            $table->unsignedInteger('stock_preparado')->nullable()->after('maneja_stock_preparado');
            $table->unsignedInteger('stock_pendiente_preparar')->default(0)->after('stock_preparado');
        });
    }

    public function down(): void
    {
        Schema::table('productos', fn (Blueprint $table) => $table->dropColumn([
            'maneja_stock_preparado', 'stock_preparado', 'stock_pendiente_preparar',
        ]));
    }
};
