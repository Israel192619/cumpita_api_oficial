<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos_compra', function (Blueprint $t) {
            $t->timestamp('recibido_en')->nullable();
            $t->unsignedBigInteger('secuencia')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->decimal('total', 18, 2)->default(0);
            $t->decimal('pagado', 18, 2)->default(0);
            $t->string('resolucion')->nullable();
            $t->string('firma', 64)->nullable();
            $t->text('busqueda')->nullable();
        });
        DB::table('pedidos_compra')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $p) {
                $lines = collect(json_decode($p->lineas, true));
                DB::table('pedidos_compra')->where('id', $p->id)->update([
                    'total' => $lines->sum(fn ($l) => $l['subtotal'] ?? round($l['cantidad'] * $l['costo_unitario'], 2)),
                    'busqueda' => mb_strtolower($lines->pluck('nombre')->implode(' ')),
                ]);
            }
        });
        Schema::create('historial_compras', function (Blueprint $t) {
            $t->id();
            $t->uuid('pedido_id')->index();
            $t->uuid('operacion')->unique();
            $t->string('firma', 64);
            $t->string('accion');
            $t->unsignedBigInteger('usuario_id');
            $t->string('motivo')->nullable();
            $t->json('datos');
            $t->decimal('monto', 18, 2)->nullable();
            $t->string('metodo')->nullable();
            $t->unsignedBigInteger('movimiento_id')->nullable()->unique();
            $t->timestamp('fecha');
        });
        Schema::create('diario_costos', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 32);
            $t->unsignedBigInteger('posicion')->nullable();
            $t->string('tipo', 24);
            $t->json('datos');
            $t->unsignedBigInteger('detalle_id')->nullable()->index();
            $t->index(['clave', 'id']);
        });
        Schema::table('ajustes_stock', fn (Blueprint $t) => $t->uuid('pedido_compra_id')->nullable()->index());
        Schema::table('orden_detalles', fn (Blueprint $t) => $t->decimal('costo_revisado', 18, 4)->nullable());
    }

    public function down(): void
    {
        Schema::table('orden_detalles', fn (Blueprint $t) => $t->dropColumn('costo_revisado'));
        Schema::table('ajustes_stock', fn (Blueprint $t) => $t->dropIndex(['pedido_compra_id']));
        Schema::table('ajustes_stock', fn (Blueprint $t) => $t->dropColumn('pedido_compra_id'));
        Schema::dropIfExists('diario_costos');
        Schema::dropIfExists('historial_compras');
        Schema::table('pedidos_compra', fn (Blueprint $t) => $t->dropColumn(['recibido_en', 'secuencia', 'version', 'total', 'pagado', 'resolucion', 'firma', 'busqueda']));
    }
};
