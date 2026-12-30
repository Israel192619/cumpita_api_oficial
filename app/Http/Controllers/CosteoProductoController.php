<?php

namespace App\Http\Controllers;

use App\Models\AjusteStock;
use App\Models\ModificadorOpcion;
use App\Models\Producto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CosteoProductoController extends Controller
{
    public function index()
    {
        $productos = Producto::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'sku', 'maneja_stock', 'stock', 'imagen', 'metodo_costo', 'costo_unitario', 'receta_costos']);
        $compras = AjusteStock::with(['producto:id,nombre', 'modificadorOpcion:id,nombre'])->whereNotNull('operacion_costo_id')->latest('id')->limit(20)->get();

        return response()->json([
            'productos' => $productos->map(fn (Producto $producto) => $this->producto($producto) + ['sku' => $producto->sku]),
            'compras' => $compras->map(fn (AjusteStock $ajuste) => [
                'id' => $ajuste->id, 'nombre' => $ajuste->producto?->nombre ?? $ajuste->modificadorOpcion?->nombre,
                'cantidad' => $ajuste->cantidad, 'costo' => $ajuste->costo_compra_unitario, 'subtotal' => $ajuste->subtotal_compra,
                'promedio' => $ajuste->costo_promedio_resultante, 'fecha' => $ajuste->created_at, 'motivo' => $ajuste->motivo,
            ]),
        ]);
    }

    public function show(Producto $producto)
    {
        $base = $producto->metodo_costo === 'opciones' ? $producto->costo_unitario : null;

        return response()->json($this->producto($producto) + [
            'precio' => $producto->precio,
            'calculo' => $producto->calculo_costos,
            'version_costos' => $this->versionCostos($producto),
            'opciones' => $producto->opciones()->with('modificador:id,nombre')->where('modificador_opciones.maneja_stock', true)
                ->where('modificador_opciones.activo', true)->get()->map(fn (ModificadorOpcion $opcion) => [
                    'id' => $opcion->id, 'nombre' => $opcion->nombre, 'grupo' => $opcion->modificador?->nombre,
                    'stock' => $opcion->stock, 'costo_unitario' => $opcion->costo_unitario,
                    'hereda_costo' => $opcion->heredaCosto($base),
                    'costo_efectivo' => $opcion->heredaCosto($base) ? $base : $opcion->costo_unitario,
                ]),
        ]);
    }

    private function versionCostos(Producto $producto): string
    {
        return hash('sha256', json_encode([
            $producto->id, $producto->precio, $producto->metodo_costo, $producto->costo_unitario,
            $producto->receta_costos, $producto->calculo_costos,
        ], JSON_THROW_ON_ERROR));
    }

    public function calculo(Request $request, Producto $producto)
    {
        $data = $request->validate([
            'accion' => 'required|in:guardar,aplicar,quitar',
            'version' => 'required|string|size:64',
            'calculo' => 'exclude_if:accion,quitar|required|array:tipo,rinde,merma,ml,envase,partes',
            'calculo.tipo' => 'required_with:calculo|in:unidad,plato,bebida',
            'calculo.rinde' => 'required_with:calculo|numeric|min:0.0001|max:1000000|decimal:0,4',
            'calculo.merma' => 'required_with:calculo|numeric|min:0|lt:calculo.rinde|decimal:0,4',
            'calculo.ml' => 'required_with:calculo|integer|min:1|max:1000000',
            'calculo.envase' => 'required_with:calculo|numeric|min:0|max:10000000|decimal:0,4',
            'calculo.partes' => 'required_with:calculo|array|list|min:1|max:30',
            'calculo.partes.*' => 'required|array:nombre,precio,compra,uso,unidad',
            'calculo.partes.*.nombre' => 'required|string|max:90',
            'calculo.partes.*.precio' => 'required|numeric|min:0|max:10000000|decimal:0,4',
            'calculo.partes.*.compra' => 'required|numeric|min:0.0001|max:10000000|decimal:0,4',
            'calculo.partes.*.uso' => 'required|numeric|min:0.0001|max:10000000|decimal:0,4',
            'calculo.partes.*.unidad' => 'required|in:ud,g,kg,ml,L,porción',
        ]);

        DB::transaction(function () use ($producto, $data) {
            $actual = Producto::lockForUpdate()->findOrFail($producto->id);
            abort_if($data['version'] !== $this->versionCostos($actual), 409,
                'Otro usuario actualizó el producto. Vuelve a abrirlo antes de guardar.');
            if ($data['accion'] === 'quitar') {
                $actual->calculo_costos = null;
                $actual->save();
                return;
            }

            $calculo = $data['calculo'];
            $vendible = round($calculo['rinde'] - $calculo['merma'], 4);
            if ($calculo['tipo'] === 'bebida') {
                abort_if($calculo['ml'] > $vendible * 1000 + 0.00001, 422, 'La presentación supera el volumen disponible.');
                $vendible = $vendible * 1000 / $calculo['ml'];
            } else {
                abort_if(floor($calculo['rinde']) != $calculo['rinde'] || floor($calculo['merma']) != $calculo['merma'],
                    422, 'Usa cantidades enteras para las unidades y platos.');
            }
            $total = collect($calculo['partes'])->sum(fn ($parte) => $parte['precio'] * $parte['uso'] / $parte['compra']);
            $costo = round($total / $vendible + $calculo['envase'], 4);
            abort_if($costo > 10000000, 422, 'El costo unitario supera el límite permitido.');
            $actual->calculo_costos = $calculo;
            if ($data['accion'] === 'aplicar') {
                abort_unless(in_array($actual->metodo_costo, [null, 'receta'], true), 422,
                    'El promedio se actualiza al registrar una compra.');
                abort_if($costo <= 0, 422, 'El costo debe ser mayor a cero.');
                $actual->metodo_costo = 'receta';
                $actual->receta_costos = [['nombre' => 'Costo calculado', 'costo' => $costo, 'porciones' => 1]];
                $actual->costo_unitario = $costo;
            }
            $actual->save();
        });

        return $this->show($producto->fresh());
    }

    public function configurar(Request $request, Producto $producto)
    {
        $data = $request->validate([
            'version' => 'sometimes|string|size:64',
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
            abort_if(isset($data['version']) && $data['version'] !== $this->versionCostos($producto), 409,
                'Los costos cambiaron. Vuelve a abrir el producto.');
            $metodo = $data['metodo'];
            abort_if($metodo === 'promedio' && (!$producto->maneja_stock || $producto->stock === null), 422, 'Activa el control de stock del producto para usar costo promedio.');
            abort_if($metodo === 'opciones' && !$producto->opciones()->where('modificador_opciones.maneja_stock', true)->where('modificador_opciones.activo', true)->exists(), 422, 'Este producto no tiene opciones activas con stock.');
            $receta = $metodo === 'receta' ? array_values($data['receta']) : null;
            $costo = match ($metodo) {
                'receta' => round(collect($receta)->sum(fn ($fila) => $fila['costo'] / $fila['porciones']), 4),
                'promedio' => $data['costo_unitario'] ?? null,
                'opciones' => array_key_exists('costo_unitario', $data) ? $data['costo_unitario'] :
                    ($producto->metodo_costo === 'opciones' ? $producto->costo_unitario : null),
            };
            abort_if($costo > 10000000, 422, 'El costo por porción supera el límite permitido. Revisa el rendimiento.');
            $producto->forceFill(['metodo_costo' => $metodo, 'receta_costos' => $receta, 'costo_unitario' => $costo])->save();
        });

        return $this->show($producto->fresh());
    }

    public function configurarOpcion(Request $request, Producto $producto, ModificadorOpcion $opcion)
    {
        $data = $this->validarCostoOpcion($request);
        DB::transaction(function () use ($producto, $opcion, $data) {
            $producto = Producto::lockForUpdate()->findOrFail($producto->id);
            $opcion = $this->opcionInventariable($producto, $opcion->id);
            $this->guardarCostoOpcion($opcion, $data);
        });

        return $this->show($producto);
    }

    public function configurarCostoModificador(Request $request, ModificadorOpcion $opcion)
    {
        $data = $this->validarCostoOpcion($request);
        return DB::transaction(function () use ($opcion, $data) {
            $opcion = ModificadorOpcion::lockForUpdate()->findOrFail($opcion->id);
            abort_unless($opcion->maneja_stock && $opcion->stock !== null, 422, 'Activa el stock de la variante para configurar su costo.');
            $this->guardarCostoOpcion($opcion, $data);

            return response()->json($opcion->only(['hereda_costo', 'costo_unitario']));
        });
    }

    private function validarCostoOpcion(Request $request): array
    {
        return $request->validate([
            'hereda_costo' => 'sometimes|boolean',
            'costo_unitario' => [Rule::requiredIf(fn () => ! $request->boolean('hereda_costo')), 'nullable', 'numeric', 'min:0', 'max:10000000', 'decimal:0,4'],
        ]);
    }

    private function guardarCostoOpcion(ModificadorOpcion $opcion, array $data): void
    {
        $hereda = (bool) ($data['hereda_costo'] ?? false);
        // Preserve the option's stock valuation while it inherits its sales cost.
        $opcion->forceFill(['hereda_costo' => $hereda] + ($hereda ? [] : ['costo_unitario' => $data['costo_unitario']]))->save();
    }

    public function recibir(Request $request, Producto $producto)
    {
        $data = $request->validate([
            'operacion_id' => 'required|uuid', 'opcion_id' => 'nullable|integer|min:1',
            'cantidad' => 'required|integer|min:1|max:1000000', 'costo_unitario' => 'required|numeric|min:0|max:10000000|decimal:0,4',
            'subtotal' => 'nullable|numeric|min:0|max:10000000000000|decimal:0,2',
            'proveedor_id' => 'nullable|integer|exists:proveedores,id',
            'referencia' => 'nullable|string|max:180',
        ]);
        $linea = array_intersect_key($data, array_flip(['opcion_id','cantidad','costo_unitario','subtotal']));
        $request->merge(['id'=>$data['operacion_id'],'estado'=>'recibido','lineas'=>[$linea+['producto_id'=>$producto->id]]]);
        app(CompraController::class)->crear($request);

        return $this->show($producto->fresh());
    }

    private function opcionInventariable(Producto $producto, int $id, bool $bloquear = true): ModificadorOpcion
    {
        abort_if($producto->metodo_costo !== 'opciones', 422, 'Configura el producto para costear por opción.');
        $opcion = ModificadorOpcion::query()->when($bloquear, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        abort_unless($opcion->activo && $opcion->maneja_stock && $opcion->stock !== null && $producto->opciones()->whereKey($id)->exists(), 422, 'La opción no pertenece al producto o no tiene stock activo.');
        return $opcion;
    }

    private function producto(Producto $producto): array
    {
        return ['id' => $producto->id, 'nombre' => $producto->nombre, 'imagen_url' => $producto->imagen_url, 'maneja_stock' => $producto->maneja_stock, 'stock' => $producto->stock,
            'metodo' => $producto->metodo_costo, 'costo_unitario' => $producto->costo_unitario, 'receta' => $producto->receta_costos ?? []];
    }
}
