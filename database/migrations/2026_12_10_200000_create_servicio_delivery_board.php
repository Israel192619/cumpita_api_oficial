<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servicio_delivery_ubicaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mesero_id')->constrained('users')->cascadeOnDelete();
            $table->string('nombre', 60);
            $table->unique(['mesero_id', 'nombre']);
            $table->timestamps();
        });

        Schema::create('servicio_delivery_tarjetas', function (Blueprint $table) {
            $table->foreignId('orden_id')->primary()->constrained('ordenes')->cascadeOnDelete();
            $table->foreignId('ubicacion_id')->nullable()->constrained('servicio_delivery_ubicaciones')->nullOnDelete();
            $table->boolean('platos_devueltos')->default(false);
            $table->timestamps();
        });

        Schema::create('servicio_delivery_configuracion', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->foreignId('caja_responsable_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servicio_delivery_configuracion');
        Schema::dropIfExists('servicio_delivery_tarjetas');
        Schema::dropIfExists('servicio_delivery_ubicaciones');
    }
};
