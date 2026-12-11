<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servicio_delivery_cobros_offline', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('mesero_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('orden_id')->nullable()->constrained('ordenes')->nullOnDelete();
            $table->unsignedBigInteger('numero_orden');
            $table->string('metodo_pago', 10);
            $table->decimal('saldo_esperado', 10, 2);
            $table->decimal('monto_recibido', 10, 2);
            $table->decimal('cambio_devuelto', 10, 2);
            $table->string('referencia', 80)->nullable();
            $table->string('estado', 20);
            $table->string('motivo')->nullable();
            $table->char('huella', 64);
            $table->foreignId('pago_id')->nullable()->unique()->constrained('pagos_ordenes')->nullOnDelete();
            $table->timestamps();
            $table->index(['mesero_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servicio_delivery_cobros_offline');
    }
};
