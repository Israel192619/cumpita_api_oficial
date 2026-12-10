<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servicio_delivery_tarjetas', function (Blueprint $table) {
            $table->unsignedInteger('posicion')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('servicio_delivery_tarjetas', function (Blueprint $table) {
            $table->dropColumn('posicion');
        });
    }
};
