<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('ajustes_stock', fn(Blueprint $table) => $table->string('campo_stock', 24)->default('stock')); }
    public function down(): void { Schema::table('ajustes_stock', fn(Blueprint $table) => $table->dropColumn('campo_stock')); }
};
