<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servicio_delivery_comentarios', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('orden_id')->constrained('ordenes')->cascadeOnDelete();
            $table->foreignId('mesero_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('texto', 500);
            $table->timestamp('created_at');
        });
        Schema::create('servicio_delivery_operaciones', function (Blueprint $table) {
            $table->foreignId('mesero_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('operacion_id');
            $table->char('huella', 64);
            $table->json('resultado');
            $table->timestamp('created_at');
            $table->primary(['mesero_id', 'operacion_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servicio_delivery_operaciones');
        Schema::dropIfExists('servicio_delivery_comentarios');
    }
};
