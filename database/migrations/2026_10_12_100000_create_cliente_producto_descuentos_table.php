<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cliente_producto_descuentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cliente_id')->constrained('clientes')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->enum('tipo', ['porcentaje', 'monto']);
            $table->decimal('valor', 10, 2);
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['cliente_id', 'producto_id']);
        });

        Schema::table('orden_detalles', function (Blueprint $table) {
            $table->enum('descuento_tipo', ['porcentaje', 'monto'])->nullable()->after('precio_unitario');
            $table->decimal('descuento_valor', 10, 2)->nullable()->after('descuento_tipo');
            $table->decimal('descuento_unitario', 10, 2)->default(0)->after('descuento_valor');
        });
    }

    public function down(): void
    {
        Schema::table('orden_detalles', fn (Blueprint $table) => $table->dropColumn([
            'descuento_tipo', 'descuento_valor', 'descuento_unitario',
        ]));
        Schema::dropIfExists('cliente_producto_descuentos');
    }
};
