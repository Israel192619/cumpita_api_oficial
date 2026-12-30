<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proveedores', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 120)->unique();
            $table->string('contacto', 120)->nullable();
            $table->string('telefono', 40)->nullable();
            $table->string('correo', 160)->nullable();
            $table->timestamps();
        });

        Schema::table('pedidos_compra', function (Blueprint $table) {
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
            $table->string('proveedor_nombre', 120)->nullable();
        });

        Schema::table('ajustes_stock', function (Blueprint $table) {
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ajustes_stock', fn (Blueprint $table) => $table->dropConstrainedForeignId('proveedor_id'));
        Schema::table('pedidos_compra', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proveedor_id');
            $table->dropColumn('proveedor_nombre');
        });
        Schema::dropIfExists('proveedores');
    }
};
