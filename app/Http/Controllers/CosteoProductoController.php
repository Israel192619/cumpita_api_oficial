<?php

namespace App\Http\Controllers;

use App\Events\StockActualizadoEvent;
use App\Models\AjusteStock;
use App\Models\ModificadorOpcion;
use App\Models\Producto;
use App\Services\CosteoProductoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CosteoProductoController extends Controller
{
    public function index()
    {
        $productos = Producto::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'sku', 'maneja_stock', 'stock', 'metodo_costo', 'costo_unitario', 'receta_costos']);
        $compras = AjusteStock::with(['producto:id,nombre', 'modificadorOpcion:id,nombre'])->whereNotNull('operacion_costo_id')->latest('id')->limit(20)->get();

        return response()->json([
            'productos' => $productos->map(fn (Producto $producto) => $this->producto($producto) + ['sku' => $producto->sku]),
            'compras' => $compras->map(fn (AjusteStock $ajuste) => [
                'id' => $ajuste->id, 'nombre' => $ajuste->producto?->nombre ?? $ajuste->modificadorOpcion?->nombre,
                'cantidad' => $ajuste->cantidad, 'costo' => $ajuste->costo_compra_unitario,
                'promedio' => $ajuste->costo_promedio_resultante, 'fecha' => $ajuste->created_at, 'motivo' => $ajuste->motivo,
            ]),
        ]);
    }

    public function show(Producto $producto)
    {
        return response()->json($this->producto($producto) + [
            'opciones' => $producto->opciones()->with('modificador:id,nombre')->where('modificador_opciones.maneja_stock', true)
                ->where('modificador_opciones.activo', true)->get()->map(fn (ModificadorOpcion $opcion) => [
                    'id' => $opcion->id, 'nombre' => $opcion->nombre, 'grupo' => $opcion->modificador?->nombre,
                    'stock' => $opcion->stock, 'costo_unitario' => $opcion->costo_unitario,
                ]),
        ]);
    }

    public function configurar(Request $request, Producto $producto)
    {
        $data = $request->validate([
            'metodo' => 'required|in:promedio,receta,opciones',
            'costo_unitario' => 'nullable|numeric|min:0|max:10000000|decimal:0,4',
            'receta' => 'required_if:metodo,receta|array|min:1|max:30',
            'receta.*' => 'required|array:nombre,costo,porciones',
            'receta.*.nombre' => 'required|string|max:90',
            'receta.*.costo' => 'required|numeric|min:0|max:10000000|decimal:0,4',
            'receta.*.porciones' => 'required|numeric|min:0.0001|max:1000000|decimal:0,4',
        ]);
        DB::transaction(function () use ($producto, $data) {
            $producto = Producto::lockForUpdate()->findOrFail($producto->id);
            $metodo = $data['metodo'];
            abort_if($metodo === 'promedio' && (!$producto->maneja_stock || $producto->stock === null), 422, 'Activa el control de stock del producto para usar costo promedio.');
            abort_if($metodo === 'opciones' && !$producto->opciones()->where('modificador_opciones.maneja_stock', true)->where('modificador_opciones.activo', true)->exists(), 422, 'Este producto no tiene opciones activas con stock.');
            $receta = $metodo === 'receta' ? array_values($data['receta']) : null;
            $costo = match ($metodo) {
                'receta' => round(collect($receta)->sum(fn ($fila) => $fila['costo'] / $fila['porciones']), 4),
                'promedio' => $data['costo_unitario'] ?? null,
                default => null,
            };
            abort_if($costo > 10000000, 422, 'El costo por porción supera el límite permitido. Revisa el rendimiento.');
            $producto->forceFill(['metodo_costo' => $metodo, 'receta_costos' => $receta, 'costo_unitario' => $costo])->save();
        });

        return $this->show($producto->fresh());
    }

    public function configurarOpcion(Request $request, Producto $producto, ModificadorOpcion $opcion)
    {
        $data = $request->validate(['costo_unitario' => 'required|numeric|min:0|max:10000000|decimal:0,4']);
        DB::transaction(function () use ($producto, $opcion, $data) {
            $producto = Producto::lockForUpdate()->findOrFail($producto->id);
            $opcion = $this->opcionInventariable($producto, $opcion->id);
            $opcion->forceFill(['costo_unitario' => $data['costo_unitario']])->save();
        });

        return $this->show($producto);
    }

    public function recibir(Request $request, Producto $producto)
    {
        $data = $request->validate([
            'operacion_id' => 'required|uuid', 'opcion_id' => 'nullable|integer|min:1',
            'cantidad' => 'required|integer|min:1|max:1000000', 'costo_unitario' => 'required|numeric|min:0|max:10000000|decimal:0,4',
            'referencia' => 'nullable|string|max:180',
        ]);
        DB::transaction(function () use ($producto, $data, $request) {
            $producto = Producto::lockForUpdate()->findOrFail($producto->id);
            $opcionId = isset($data['opcion_id']) ? (int) $data['opcion_id'] : null;
            $cantidad = (int) $data['cantidad'];
            $costo = (float) $data['costo_unitario'];
            $previa = AjusteStock::where('operacion_costo_id', $data['operacion_id'])->first();
            if ($previa) {
                abort_unless(($opcionId ? (int) $previa->modificador_opcion_id === $opcionId : (int) $previa->producto_id === $producto->id)
                    && (int) $previa->cantidad === $cantidad && (float) $previa->costo_compra_unitario === $costo, 409, 'Ese identificador ya corresponde a otra compra.');
                return;
            }
            abort_unless($producto->activo, 422, 'El producto está desactivado.');
            $elemento = $opcionId ? $this->opcionInventariable($producto, $opcionId) : $producto;
            abort_if(!$opcionId && ($producto->metodo_costo !== 'promedio' || !$producto->maneja_stock || $producto->stock === null), 422, 'Configura el producto con stock y costo promedio antes de recibir una compra.');

            $stock = (int) $elemento->stock;
            $promedio = CosteoProductoService::promedio($stock, $elemento->costo_unitario, $cantidad, $costo);
            abort_if($promedio === null, 422, 'Registra el costo del stock actual antes de recibir esta compra.');
            $stockFinal = $stock + $cantidad;
            abort_if($stockFinal > 2147483647, 422, 'La cantidad supera el límite de stock.');
            $motivo = 'Compra para '.$producto->nombre.(!empty($data['referencia']) ? ' · '.$data['referencia'] : '');
            $movimiento = ['tipo' => 'ENTRADA', 'cantidad' => $cantidad, 'campo_stock' => 'stock',
                'motivo' => mb_substr($motivo, 0, 255), 'usuario_id' => $request->user('api')->id, 'costo_compra_unitario' => $costo];

            if ($opcionId && $producto->maneja_stock) {
                $stockProducto = (int) $producto->stock;
                abort_if($producto->stock === null || $stockProducto + $cantidad > 2147483647, 422, 'Revisa el stock general del producto.');
                $producto->stock = $stockProducto + $cantidad;
                $producto->save();
                AjusteStock::create($movimiento + ['producto_id' => $producto->id, 'stock_anterior' => $stockProducto, 'stock_final' => $producto->stock]);
                StockActualizadoEvent::dispatch($producto->id, $producto->stock);
            }
            $elemento->forceFill(['stock' => $stockFinal, 'costo_unitario' => $promedio])->save();
            AjusteStock::create($movimiento + [
                'producto_id' => $opcionId ? null : $producto->id, 'modificador_opcion_id' => $opcionId,
                'stock_anterior' => $stock, 'stock_final' => $stockFinal,
                'operacion_costo_id' => $data['operacion_id'], 'costo_promedio_resultante' => $promedio,
            ]);
            if (!$opcionId) StockActualizadoEvent::dispatch($producto->id, $stockFinal);
        }, 3);

        return $this->show($producto->fresh());
    }

    private function opcionInventariable(Producto $producto, int $id): ModificadorOpcion
    {
        abort_if($producto->metodo_costo !== 'opciones', 422, 'Configura el producto para costear por opción.');
        $opcion = ModificadorOpcion::lockForUpdate()->findOrFail($id);
        abort_unless($opcion->activo && $opcion->maneja_stock && $opcion->stock !== null && $producto->opciones()->whereKey($id)->exists(), 422, 'La opción no pertenece al producto o no tiene stock activo.');
        return $opcion;
    }

    private function producto(Producto $producto): array
    {
        return ['id' => $producto->id, 'nombre' => $producto->nombre, 'maneja_stock' => $producto->maneja_stock, 'stock' => $producto->stock,
            'metodo' => $producto->metodo_costo, 'costo_unitario' => $producto->costo_unitario, 'receta' => $producto->receta_costos ?? []];
    }
}
