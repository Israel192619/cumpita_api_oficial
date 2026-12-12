<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servicio_delivery_ubicacion_recorridos', function (Blueprint $table) {
            $table->foreignId('ubicacion_id')->constrained('servicio_delivery_ubicaciones')->cascadeOnDelete();
            $table->date('fecha');
            $table->json('puntos');
            $table->primary(['ubicacion_id', 'fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servicio_delivery_ubicacion_recorridos');
    }
};
