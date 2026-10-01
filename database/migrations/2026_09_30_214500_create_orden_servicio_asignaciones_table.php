<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orden_servicio_asignaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('orden_id')->constrained('ordenes')->cascadeOnDelete();
            $table->string('destino_entrega', 12);
            $table->foreignId('mesero_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('tomada_en')->nullable();
            $table->timestamps();
            $table->unique(['orden_id', 'destino_entrega']);
            $table->index(['mesero_id', 'destino_entrega']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orden_servicio_asignaciones');
    }
};
