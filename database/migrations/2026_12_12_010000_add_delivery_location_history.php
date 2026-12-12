<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servicio_delivery_ubicacion_versiones', function (Blueprint $table) {
            $table->foreignId('ubicacion_id')->constrained('servicio_delivery_ubicaciones')->cascadeOnDelete();
            $table->date('fecha');
            $table->string('nombre', 60);
            $table->boolean('archivada')->default(false);
            $table->primary(['ubicacion_id', 'fecha']);
        });
        DB::table('servicio_delivery_ubicacion_versiones')->insertUsing(
            ['ubicacion_id', 'fecha', 'nombre'],
            DB::table('servicio_delivery_ubicaciones')->selectRaw("id, '1000-01-01', nombre")
        );
        Schema::table('servicio_delivery_tarjetas', function (Blueprint $table) {
            $table->boolean('ubicacion_manual')->default(false);
            $table->unsignedBigInteger('ubicacion_recordada_id')->nullable();
            $table->unsignedInteger('posicion_recordada')->nullable();
            $table->timestamp('ubicacion_recordada_en', 6)->nullable();
        });
        DB::table('servicio_delivery_tarjetas')->whereNotNull('ubicacion_id')->update([
            'ubicacion_manual' => true,
            'ubicacion_recordada_id' => DB::raw('ubicacion_id'),
            'posicion_recordada' => DB::raw('posicion'),
            'ubicacion_recordada_en' => DB::raw('updated_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('servicio_delivery_tarjetas', fn (Blueprint $table) => $table->dropColumn([
            'ubicacion_manual', 'ubicacion_recordada_id', 'posicion_recordada', 'ubicacion_recordada_en',
        ]));
        Schema::dropIfExists('servicio_delivery_ubicacion_versiones');
    }
};
