<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servicio_delivery_preferencias', function (Blueprint $table) {
            $table->foreignId('mesero_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->boolean('ultima_vez_activa')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servicio_delivery_preferencias');
    }
};
