<?php

namespace App\Http\Controllers;

use App\Events\StockActualizadoEvent;
use App\Events\StockPreparadoActualizadoEvent;
use App\Models\AjusteStock;
use App\Models\Producto;
use App\Models\ModificadorOpcion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class AjusteStockController extends Controller
{
    public function index()
    {
        $ajustes = AjusteStock::with([
                'producto:id,nombre',
                'modificadorOpcion:id,nombre',
                'usuario:id,name,username',
            ])->latest()->get();
        $ajustes->each(function (AjusteStock $ajuste) {
            $ajuste->elemento_nombre = ($ajuste->producto?->nombre ?? $ajuste->modificadorOpcion?->nombre) . ($ajuste->campo_stock === 'stock_preparado' ? ' · Pescados ya cortados' : '');
            $ajuste->es_compra_costeada = $ajuste->costo_compra_unitario !== null;
        });
        return response()->json(['ajustes' => $ajustes]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'producto_id' => 'nullable|required_without:modificador_opcion_id|exists:productos,id',
            'modificador_opcion_id' => 'nullable|required_without:producto_id|exists:modificador_opciones,id',
            'tipo' => ['required', Rule::in(['ENTRADA', 'SALIDA', 'CORRECCION'])],
            'cantidad' => 'required|integer|min:0',
            'motivo' => 'nullable|string|max:255',
            'campo_stock' => 'sometimes|in:stock,stock_preparado',
            'stock_esperado' => 'sometimes|required|integer|min:-2147483648|max:2147483647',
            'stock_preparado_final' => 'sometimes|required|integer|min:0|max:2147483647',
            'stock_preparado_esperado' => 'required_with:stock_preparado_final|integer|min:0',
        ]);

        $rol = mb_strtolower(trim($request->user('api')?->role?->nombre ?? ''));
        $esAdministrador = in_array($rol, ['admin', 'administrador', 'gerente'], true);
        $campo = $data['campo_stock'] ?? 'stock';
        abort_if(array_key_exists('stock_preparado_final', $data) && !$esAdministrador, 403, 'Solo administración puede corregir pescados cortados.');
        abort_if($campo === 'stock_preparado' && !$esAdministrador, 403, 'Solo administración puede corregir pescados cortados.');
        abort_if($campo === 'stock_preparado' && $data['tipo'] !== 'CORRECCION', 422, 'Para pescados cortados indique la cantidad final contada.');
        abort_if(!$esAdministrador && $data['tipo'] !== 'ENTRADA', 403, 'El cajero solo puede registrar entradas de stock desde POS.');
        $campoEsperado = $campo === 'stock_preparado' ? 'stock_preparado_esperado' : 'stock_esperado';
        abort_if($data['tipo'] === 'CORRECCION' && !isset($data[$campoEsperado]), 422,
            'Actualiza Toñito y revisa las existencias antes de guardar el conteo.');

        return DB::transaction(function () use ($data, $campo) {
            if ($data['tipo'] !== 'CORRECCION' && (int) $data['cantidad'] < 1) {
                return response()->json(['message' => 'La cantidad debe ser mayor que cero.'], 422);
            }

            if (!empty($data['producto_id']) && !empty($data['modificador_opcion_id'])) {
                return response()->json(['message' => 'Selecciona un producto o una opción, no ambos.'], 422);
            }
            $inventariable = !empty($data['producto_id'])
                ? Producto::whereKey($data['producto_id'])->lockForUpdate()->firstOrFail()
                : ModificadorOpcion::whereKey($data['modificador_opcion_id'])->lockForUpdate()->firstOrFail();

            if (!$inventariable->maneja_stock || $inventariable->stock === null) return response()->json(['message' => 'El elemento no tiene gestión de stock activa.'], 422);
            $conPreparado = array_key_exists('stock_preparado_final', $data);
            if ($conPreparado && ($campo !== 'stock' || !($inventariable instanceof Producto) || !$inventariable->maneja_stock_preparado)) return response()->json(['message' => 'Este producto no admite el ajuste conjunto de pescados cortados.'], 422);
            if ($campo === 'stock_preparado' && (!($inventariable instanceof Producto) || !$inventariable->maneja_stock_preparado)) return response()->json(['message' => 'El producto no controla pescados cortados.'], 422);

            $stockActual = (int) $inventariable->stock;
            $preparadoAnterior = (int) ($inventariable->stock_preparado ?? 0);
            $validaPreparado = $conPreparado || $campo === 'stock_preparado';
            $cambioTotal = $campo === 'stock' && $data['tipo'] === 'CORRECCION'
                && $stockActual !== (int) $data['stock_esperado'];
            $cambioPreparado = $validaPreparado && $preparadoAnterior !== (int) $data['stock_preparado_esperado'];
            if ($cambioTotal || $cambioPreparado) {
                return response()->json([
                    'message' => 'Las existencias cambiaron mientras editabas. Revisa el conteo antes de guardar.',
                    'stock_actual' => $stockActual,
                    'stock_preparado_actual' => $validaPreparado ? $preparadoAnterior : null,
                ], 409);
            }

            $preparadoFinal = $conPreparado ? (int) $data['stock_preparado_final'] : $preparadoAnterior;
            $anterior = (int) $inventariable->{$campo};
            $final = $this->stockFinal($data['tipo'], $anterior, (int) $data['cantidad']);

            if ($final < 0) {
                return response()->json(['message' => 'La salida no puede dejar el stock por debajo de cero.'], 422);
            }

            if ($inventariable instanceof Producto && $inventariable->maneja_stock_preparado && ($campo === 'stock_preparado' ? $final > (int) $inventariable->stock : $final < $preparadoFinal)) return response()->json(['message' => 'Los pescados cortados no pueden superar el stock total final.'], 422);
            $inventariable->update([$campo => $final, ...($conPreparado ? ['stock_preparado' => $preparadoFinal] : [])]);
            if ($conPreparado && $preparadoAnterior !== $preparadoFinal) {
                AjusteStock::create([
                    'producto_id' => $inventariable->id, 'campo_stock' => 'stock_preparado', 'tipo' => 'CORRECCION',
                    'cantidad' => $preparadoFinal, 'stock_anterior' => $preparadoAnterior, 'stock_final' => $preparadoFinal,
                    'motivo' => trim($data['motivo'] ?? '') ?: 'Conteo de pescados ya cortados junto al stock total', 'usuario_id' => auth('api')->id(),
                ]);
            }
            $ajuste = AjusteStock::create([
                'producto_id' => $data['producto_id'] ?? null,
                'modificador_opcion_id' => $data['modificador_opcion_id'] ?? null,
                'tipo' => $data['tipo'],
                'campo_stock' => $campo,
                'cantidad' => $data['cantidad'],
                'stock_anterior' => $anterior,
                'stock_final' => $final,
                'motivo' => trim($data['motivo'] ?? '') ?: 'Sin motivo especificado',
                'usuario_id' => auth('api')->id(),
            ])->load(['producto:id,nombre', 'modificadorOpcion:id,nombre', 'usuario:id,name,username']);

            if ($campo === 'stock_preparado') \App\Events\StockPreparadoActualizadoEvent::dispatch($inventariable->id);
            elseif (!empty($data['producto_id'])) StockActualizadoEvent::dispatch($inventariable->id, $final);
            if ($conPreparado) \App\Events\StockPreparadoActualizadoEvent::dispatch($inventariable->id);

            return response()->json([
                'message' => 'Ajuste de stock registrado correctamente.',
                'ajuste' => $ajuste,
                'inventariable' => $inventariable->fresh(),
            ], 201);
        });
    }

    public function storeBulk(Request $request)
    {
        $data = $request->validate([
            'tipo' => ['required', Rule::in(['ENTRADA', 'SALIDA', 'CORRECCION'])],
            'motivo' => 'nullable|string|max:255',
            'items' => 'required|array|min:1|max:500',
            'items.*.elemento' => 'required|in:producto,opcion',
            'items.*.id' => 'required|integer|min:1',
            'items.*.cantidad' => 'required_without:items.*.cantidad_preparada|integer|min:'.($request->input('tipo') === 'CORRECCION' ? 0 : 1).'|max:2147483647',
            'items.*.cantidad_preparada' => 'sometimes|required|integer|min:'.($request->input('tipo') === 'CORRECCION' ? 0 : 1).'|max:2147483647',
            'items.*.stock_preparado_esperado' => 'required_with:items.*.cantidad_preparada|integer|min:0|max:2147483647',
            'items.*.stock_esperado' => 'required|integer|min:-2147483648|max:2147483647',
        ]);

        $items = collect($data['items']);
        abort_if($items->duplicates(fn ($item) => $item['elemento'].':'.(int) $item['id'])->isNotEmpty(), 422, 'Hay elementos repetidos en el lote.');
        $tipo = $data['tipo'];
        $motivo = trim($data['motivo'] ?? '') ?: 'Ajuste masivo de stock';
        $usuarioId = $request->user('api')->id;

        $movimientos = DB::transaction(function () use ($items, $tipo, $motivo, $usuarioId) {
            $productos = Producto::whereIn('id', $items->where('elemento', 'producto')->pluck('id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $opciones = ModificadorOpcion::whereIn('id', $items->where('elemento', 'opcion')->pluck('id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $movimientos = [];

            foreach ($items as $item) {
                $esProducto = $item['elemento'] === 'producto';
                $elemento = ($esProducto ? $productos : $opciones)->get($item['id']);
                abort_if(!$elemento || !$elemento->maneja_stock || $elemento->stock === null, 422,
                    'Un elemento del lote ya no existe o dejó de controlar stock. Recarga las existencias.');
                $anterior = (int) $elemento->stock;
                abort_if($anterior !== (int) $item['stock_esperado'], 409,
                    "El stock de «{$elemento->nombre}» cambió. Recarga las existencias y revisa el lote.");

                $conPreparado = isset($item['cantidad_preparada']);
                $controlaPreparado = $esProducto && $elemento->maneja_stock_preparado;
                abort_if($conPreparado && !$controlaPreparado, 422, "«{$elemento->nombre}» no controla pescados cortados.");
                $preparadoAnterior = $controlaPreparado ? (int) $elemento->stock_preparado : 0;
                abort_if($conPreparado && $preparadoAnterior !== (int) $item['stock_preparado_esperado'], 409,
                    "El stock de pescados cortados de «{$elemento->nombre}» cambió. Recarga las existencias y revisa el lote.");

                $final = isset($item['cantidad']) ? $this->stockFinal($tipo, $anterior, (int) $item['cantidad']) : $anterior;
                $preparadoFinal = $conPreparado ? $this->stockFinal($tipo, $preparadoAnterior, (int) $item['cantidad_preparada']) : $preparadoAnterior;
                abort_if($final < 0 || $final > 2147483647, 422, "El stock final de «{$elemento->nombre}» está fuera del rango permitido.");
                abort_if($conPreparado && $preparadoFinal < 0, 422, "El stock de pescados cortados de «{$elemento->nombre}» no puede ser negativo.");
                abort_if($controlaPreparado && $final < $preparadoFinal,
                    422, "El stock final de «{$elemento->nombre}» no puede quedar por debajo de los pescados ya cortados.");
                $cambios = [];
                foreach ([
                    'stock' => [$anterior, $final, $item['cantidad'] ?? null],
                    'stock_preparado' => [$preparadoAnterior, $preparadoFinal, $item['cantidad_preparada'] ?? null],
                ] as $campo => [$valorAnterior, $valorFinal, $cantidad]) {
                    if ($valorAnterior === $valorFinal) continue;
                    $cambios[$campo] = $valorFinal;
                    DB::afterCommit(fn () => app(\App\Services\DiagnosticoOperativo::class)->registrar($esProducto ? 'productos' : 'modificadores', [
                        'id' => $elemento->id, 'nombre' => $elemento->nombre,
                        'campo' => $campo, 'anterior' => $valorAnterior, 'actual' => $valorFinal,
                        'operacion' => 'api/ajustes-stock/masivo',
                    ]));
                    $movimientos[] = AjusteStock::create([
                        'producto_id' => $esProducto ? $elemento->id : null,
                        'modificador_opcion_id' => $esProducto ? null : $elemento->id,
                        'tipo' => $tipo,
                        'campo_stock' => $campo,
                        'cantidad' => $cantidad,
                        'stock_anterior' => $valorAnterior,
                        'stock_final' => $valorFinal,
                        'motivo' => $motivo,
                        'usuario_id' => $usuarioId,
                    ]);
                }
                if ($cambios) $elemento->updateQuietly($cambios);
            }

            return $movimientos;
        }, 3);

        foreach ($movimientos as $movimiento) {
            try {
                if ($movimiento->campo_stock === 'stock_preparado') {
                    StockPreparadoActualizadoEvent::dispatch($movimiento->producto_id);
                } else {
                    StockActualizadoEvent::dispatch($movimiento->producto_id, $movimiento->stock_final, $movimiento->modificador_opcion_id);
                }
            } catch (\Throwable $error) {
                Log::warning('No se pudo notificar un ajuste masivo de stock.', ['ajuste_id' => $movimiento->id, 'error' => $error->getMessage()]);
            }
        }

        return response()->json(['ajustados' => count($movimientos)], 201);
    }

    private function stockFinal(string $tipo, int $anterior, int $cantidad): int
    {
        return match ($tipo) {
            'ENTRADA' => $anterior + $cantidad,
            'SALIDA' => $anterior - $cantidad,
            'CORRECCION' => $cantidad,
        };
    }

    public function storeBatch(Request $request)
    {
        $data = $request->validate([
            'producto_id' => 'required|exists:productos,id',
            'items' => 'required|array|min:1|max:100',
            'items.*.modificador_opcion_id' => 'required|integer|distinct|exists:modificador_opciones,id',
            'items.*.cantidad' => 'required|integer|min:1',
            'motivo' => 'nullable|string|max:255',
        ]);

        return DB::transaction(function () use ($data) {
            $optionIds = collect($data['items'])->pluck('modificador_opcion_id')->map(fn ($id) => (int) $id);
            $assignedOptionIds = Producto::findOrFail($data['producto_id'])->opciones()
                ->whereIn('modificador_opciones.id', $optionIds)
                ->pluck('modificador_opciones.id');

            if ($assignedOptionIds->count() !== $optionIds->count()) {
                return response()->json(['message' => 'Una de las opciones no pertenece a este producto.'], 422);
            }

            $options = ModificadorOpcion::whereIn('id', $optionIds)->lockForUpdate()->get()->keyBy('id');
            $ajustes = collect();
            $motivo = trim($data['motivo'] ?? '') ?: 'Reabastecimiento de opciones desde POS';

            foreach ($options as $option) {
                if (!$option->maneja_stock || $option->stock === null) {
                    return response()->json(['message' => "La opción {$option->nombre} no tiene gestión de stock activa."], 422);
                }
            }

            foreach ($data['items'] as $item) {
                $option = $options->get((int) $item['modificador_opcion_id']);
                $previousStock = (int) $option->stock;
                $finalStock = $previousStock + (int) $item['cantidad'];
                $option->update(['stock' => $finalStock]);
                $ajustes->push(AjusteStock::create([
                    'producto_id' => null,
                    'modificador_opcion_id' => $option->id,
                    'tipo' => 'ENTRADA',
                    'cantidad' => $item['cantidad'],
                    'stock_anterior' => $previousStock,
                    'stock_final' => $finalStock,
                    'motivo' => $motivo,
                    'usuario_id' => auth('api')->id(),
                ]));

            }

            return response()->json([
                'message' => 'Reabastecimiento registrado correctamente.',
                'ajustes' => AjusteStock::with(['modificadorOpcion:id,nombre', 'usuario:id,name,username'])
                    ->whereKey($ajustes->pluck('id'))
                    ->get(),
            ], 201);
        });
    }

    public function revertir(AjusteStock $ajuste)
    {
        return DB::transaction(function () use ($ajuste) {
            $ajuste = AjusteStock::whereKey($ajuste->id)->lockForUpdate()->firstOrFail();
            abort_if($ajuste->costo_compra_unitario !== null, 422, 'Esta entrada pertenece a una compra con costo. Corrige el stock y su costo desde Administración.');
            abort_if($ajuste->pedido_compra_id || $ajuste->operacion_costo_id, 422, "Corrige la recepción desde Compras.");
            if ($ajuste->revertido_por_ajuste_id) {
                return response()->json(['message' => 'Este ajuste ya fue revertido.'], 422);
            }

            $diferencia = (int) $ajuste->stock_final - (int) $ajuste->stock_anterior;
            if ($diferencia === 0) {
                return response()->json(['message' => 'Este ajuste no modificó el stock y no requiere reversión.'], 422);
            }

            $inventariable = $ajuste->producto_id
                ? Producto::whereKey($ajuste->producto_id)->lockForUpdate()->firstOrFail()
                : ModificadorOpcion::whereKey($ajuste->modificador_opcion_id)->lockForUpdate()->firstOrFail();
            $campo = $ajuste->campo_stock ?? 'stock';
            if ($campo === 'stock_preparado' && (!($inventariable instanceof Producto) || !$inventariable->maneja_stock_preparado)) return response()->json(['message' => 'El producto ya no controla pescados cortados.'], 422);
            $anterior = (int) $inventariable->{$campo};
            $final = $anterior - $diferencia;
            if ($final < 0) {
                return response()->json(['message' => 'No se puede revertir porque el stock actual no es suficiente.'], 422);
            }

            $tipo = $diferencia > 0 ? 'SALIDA' : 'ENTRADA';
            if ($inventariable instanceof Producto && $inventariable->maneja_stock_preparado && ($campo === 'stock_preparado' ? $final > (int) $inventariable->stock : $final < (int) $inventariable->stock_preparado)) return response()->json(['message' => 'No se puede revertir: los pescados cortados superarían el stock total.'], 422);
            $reversion = AjusteStock::create([
                'producto_id' => $ajuste->producto_id,
                'modificador_opcion_id' => $ajuste->modificador_opcion_id,
                'tipo' => $tipo,
                'campo_stock' => $campo,
                'cantidad' => abs($diferencia),
                'stock_anterior' => $anterior,
                'stock_final' => $final,
                'motivo' => 'Reversión del ajuste #' . $ajuste->id,
                'usuario_id' => auth('api')->id(),
            ]);

            $inventariable->update([$campo => $final]);
            $ajuste->update(['revertido_por_ajuste_id' => $reversion->id]);
            if ($campo === 'stock_preparado') \App\Events\StockPreparadoActualizadoEvent::dispatch($inventariable->id);
            elseif ($ajuste->producto_id) StockActualizadoEvent::dispatch($inventariable->id, $final);

            return response()->json([
                'message' => 'Ajuste revertido correctamente.',
                'ajuste' => $ajuste->fresh()->load(['producto:id,nombre', 'modificadorOpcion:id,nombre', 'usuario:id,name,username', 'reversion']),
                'reversion' => $reversion->load(['producto:id,nombre', 'modificadorOpcion:id,nombre', 'usuario:id,name,username']),
            ]);
        });
    }
}
