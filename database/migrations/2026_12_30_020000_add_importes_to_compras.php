<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ajustes_stock', function (Blueprint $table) {
            $table->decimal('subtotal_compra', 16, 2)->nullable();
            $table->foreignId('producto_comprado_id')->nullable()->constrained('productos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ajustes_stock', function (Blueprint $table) {
            $table->dropConstrainedForeignId('producto_comprado_id');
            $table->dropColumn('subtotal_compra');
        });
    }
};
