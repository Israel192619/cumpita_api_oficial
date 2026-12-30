<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modificador_opciones', fn (Blueprint $table) => $table->boolean('hereda_costo')->nullable());
        DB::table('modificador_opciones')->whereNotNull('costo_unitario')->update(['hereda_costo' => false]);
    }

    public function down(): void
    {
        Schema::table('modificador_opciones', fn (Blueprint $table) => $table->dropColumn('hereda_costo'));
    }
};
