<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servicio_delivery_anotaciones_cobro', function (Blueprint $table) {
            $table->foreignId('orden_id')->constrained('ordenes')->cascadeOnDelete();
            $table->foreignId('mesero_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('revision');
            $table->boolean('efectivo');
            $table->boolean('qr');
            $table->unsignedBigInteger('efectivo_centavos')->nullable();
            $table->unsignedBigInteger('qr_centavos')->nullable();
            $table->unsignedBigInteger('saldo_centavos');
            $table->primary(['orden_id', 'mesero_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servicio_delivery_anotaciones_cobro');
    }
};
