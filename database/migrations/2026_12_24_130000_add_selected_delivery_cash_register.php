<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servicio_delivery_configuracion', function (Blueprint $table) {
            $table->foreignId('caja_efectivo_id')->nullable()->constrained('cajas')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('servicio_delivery_configuracion', function (Blueprint $table) {
            $table->dropConstrainedForeignId('caja_efectivo_id');
        });
    }
};
