<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pago_orden_correcciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pago_orden_id')->constrained('pagos_ordenes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('metodo_anterior', 20);
            $table->string('metodo_nuevo', 20);
            $table->foreignId('caja_anterior_id')->nullable()->constrained('cajas')->nullOnDelete();
            $table->foreignId('caja_nueva_id')->nullable()->constrained('cajas')->nullOnDelete();
            $table->decimal('monto_recibido_anterior', 10, 2);
            $table->decimal('cambio_devuelto_anterior', 10, 2);
            $table->text('motivo');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pago_orden_correcciones');
    }
};
