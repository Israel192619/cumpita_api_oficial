<?php

namespace App\Services;

use App\Events\StockActualizadoEvent;
use App\Models\AjusteStock;
use App\Models\ModificadorOpcion;
use App\Models\OrdenDetalle;
use App\Models\PedidoCompra;
use App\Models\Producto;
use App\Models\ReservaStock;
use App\Models\ReservaStockModificador;
use Illuminate\Support\Facades\DB;

class DiarioCosto
{
    public static function clave($item): string
    {
        return ($item instanceof Producto ? 'p' : 'o').$item->id;
    }

    public static function registrar(string $clave, string $tipo, array $datos, ?int $posicion = null): int
    {
        return DB::table('diario_costos')->insertGetId(compact('clave', 'tipo', 'posicion') + ['datos' => json_encode($datos, JSON_THROW_ON_ERROR)]);
    }

    public static function venta($item, $valor, bool $heredaCosto = false): ?int
    {
        return $valor === null ? null : self::registrar(self::clave($item), 'venta', ['valor' => $valor, 'hereda_costo' => $heredaCosto]);
    }

    public static function valor(array $parte): ?float
    {
        if (empty($parte['registro'])) {
            return $parte['costo'] ?? null;
        }
        $fila = DB::table('diario_costos')->find($parte['registro']);
        abort_unless($fila, 409, 'Falta la valoración de una venta.');

        return json_decode($fila->datos, true)['valor'];
    }

    public static function vincular(OrdenDetalle $detalle): void
    {
        $partes = $detalle->costo_partes;
        $ids = array_filter([$partes['registro'] ?? null, ...array_column($partes['opciones'] ?? [], 'registro')]);
        if (! $detalle->wasRecentlyCreated) {
            DB::table('diario_costos')->where('detalle_id', $detalle->id)->update(['detalle_id' => null]);
        }
        if ($ids) {
            DB::table('diario_costos')->whereIn('id', $ids)->update(['detalle_id' => $detalle->id]);
        }
        if (! $detalle->wasRecentlyCreated) {
            self::revisarVenta($detalle);
        }
    }

    private static function revisarVenta(OrdenDetalle $detalle): void
    {
        $partes = $detalle->costo_partes;
        $valor = null;
        if ($detalle->costo_unitario !== null && $partes) {
            if ($partes['metodo'] === 'opciones') {
                $valor = empty($partes['opciones']) ? ($partes['base'] ?? null) :
                    collect($partes['opciones'])->sum(fn ($p) => ! empty($p['hereda_costo']) ? $p['costo'] : self::valor($p));
            } elseif ($partes['metodo'] === 'promedio') {
                $valor = self::valor(CosteoProductoService::costoInventario($partes));
            }
        }
        DB::table('orden_detalles')->where('id', $detalle->id)->update(['costo_revisado' => $valor]);
    }

    // A receipt occupies a stable position, even when a correction adds another SKU.
    public function aplicar(PedidoCompra $pedido, array $anteriores, array $nuevas, bool $guardar): array
    {
        $items = [];
        $entradas = [];
        $productos = Producto::whereIn('id', array_column([...$anteriores, ...$nuevas], 'producto_id'))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $opciones = ModificadorOpcion::whereIn('id', array_filter(array_column([...$anteriores, ...$nuevas], 'opcion_id')))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ([$anteriores, $nuevas] as $indice => $filas) {
            foreach ($filas as $l) {
                $p = $productos->get($l['producto_id']);
                $o = $l['opcion_id'] ? $opciones->get($l['opcion_id']) : null;
                abort_unless($p?->activo && ($l['opcion_id'] ? $o?->activo && $p->metodo_costo === 'opciones' && $p->opciones()->whereKey($o->id)->exists() :
                    $p->metodo_costo === 'promedio'), 422, 'Revisa el producto o su método de costo.');
                $item = $o ?: $p;
                abort_unless($item->maneja_stock && $item->stock !== null, 422, 'El producto requiere stock activo.');
                $k = self::clave($item);
                $items[$k] = $item;
                if ($indice) {
                    abort_if(isset($entradas[$k]), 422, 'Agrupa la misma opción en una sola línea.');
                    $entradas[$k] = $l + ['costo_base_inicial' => $o?->heredaCosto($p->costo_unitario) ? $p->costo_unitario : null];
                }
                if ($o && $p->maneja_stock) {
                    abort_if($p->stock === null, 422, 'Revisa el stock general del producto.');
                    $key = self::clave($p);
                    $items[$key] = $p;
                    if ($indice) {
                        $entradas[$key] = ['cantidad' => ($entradas[$key]['cantidad'] ?? 0) + $l['cantidad'], 'general' => true];
                    }
                }
            }
        }
        $inicio = ! $pedido->secuencia;
        $pos = $pedido->secuencia ?? ($guardar ? self::registrar('pedido', 'inicio', ['pedido' => $pedido->id]) : PHP_INT_MAX);
        $cambios = [];
        $ventas = [];
        foreach ($items as $clave => $item) {
            $entrada = $entradas[$clave] ?? null;
            $cola = DB::table('diario_costos')->where('clave', $clave)
                ->where('id', '>=', $pos)->whereRaw('COALESCE(posicion,id) >= ?', [$pos])->orderByRaw('COALESCE(posicion,id), id')->lockForUpdate()->get();
            $actual = (int) $item->stock;
            $costo = $item->costo_unitario;
            $primera = $cola->first(fn ($r) => $r->tipo !== 'venta');
            if ($primera) {
                $base = json_decode($primera->datos, true);
                $stock = $base['antes'];
                $valor = $base['base'];
            } else {
                $stock = $actual;
                $valor = $costo;
            }
            $previo = $stock;
            $valorPrevio = $valor;
            $propia = $cola->first(fn ($r) => $r->posicion == $pos);
            if (! $propia) {
                $cola->prepend((object) ['tipo' => 'compra', 'id' => null, 'posicion' => $pos, 'datos' => '{}']);
            }
            $promedio = null;
            $valores = [];
            $ajustes = [];
            foreach ($cola as $r) {
                $d = json_decode($r->datos, true);
                if ($r->tipo === 'venta') {
                    abort_if($valor === null && empty($d['hereda_costo']), 422, 'La corrección dejaría una venta sin costo.');
                    $valores[$r->id] = $valor;
                    if (! self::igual($d['valor'], $valor)) {
                        $ajustes[] = ['registro' => $r->id, 'detalle' => $r->detalle_id, 'antes' => $d['valor'], 'ahora' => $valor];
                        if ($r->detalle_id) {
                            $ventas[$r->detalle_id] = true;
                        }
                    }
                    $d['valor'] = $valor;
                } else {
                    abort_if($r->tipo === 'configuracion', 409, 'Cambió la configuración de costo o inventario desde la recepción.');
                    if ($r->id) {
                        abort_if($previo !== $d['antes'] || ! self::igual($valorPrevio, $d['base']), 409, 'Historial de inventario incompleto.');
                        $previo = $d['despues'];
                        $valorPrevio = $d['final'];
                    }
                    $cantidad = $r->id ? $d['despues'] - $d['antes'] : 0;
                    $d['antes'] = $stock;
                    $d['base'] = $valor;
                    if ($r->tipo === 'compra') {
                        if ($r->posicion == $pos) {
                            if ($entrada !== null && ($d['linea']['producto_id'] ?? null) === ($entrada['producto_id'] ?? null)
                                && array_key_exists('costo_base_inicial', $d['linea'] ?? [])) {
                                $entrada['costo_base_inicial'] = $d['linea']['costo_base_inicial'];
                            }
                            $d['linea'] = $entrada;
                        }
                        $l = $d['linea'];
                        $cantidad = $l['cantidad'] ?? 0;
                        if ($cantidad && empty($l['general'])) {
                            $valor = CosteoProductoService::promedio($stock, $valor ?? ($l['costo_base_inicial'] ?? null), $cantidad, $l['costo_unitario'], $l['subtotal']);
                            abort_if($valor === null, 422, 'Registra el costo del stock actual antes de recibir.');
                        }
                        if ($r->posicion == $pos) {
                            $promedio = $valor;
                        }
                    } elseif ($r->tipo === 'reposicion') {
                        $origen = $d['origen'];
                        $registro = $origen['registro'] ?? 0;
                        $devuelto = array_key_exists($registro, $valores) ? $valores[$registro] : self::valor($origen);
                        if ($devuelto !== null) {
                            $valor = CosteoProductoService::promedio($stock, $valor, $cantidad, $devuelto);
                        }
                    }
                    $stock += $cantidad;
                    abort_if($stock < 0 || $stock > 2147483647, 422, "La corrección deja stock inválido en {$item->nombre}.");
                    $d['despues'] = $stock;
                    $d['final'] = $valor;
                }
                if ($guardar) {
                    if (! $r->id) {
                        self::registrar($clave, 'compra', $d, $pos);
                    } elseif ($d != json_decode($r->datos, true)) {
                        DB::table('diario_costos')->where('id', $r->id)->update(['datos' => json_encode($d)]);
                    }
                }
            }
            abort_if($previo !== $actual || ! self::igual($valorPrevio, $costo), 409, 'El inventario cambió sin historial suficiente para recalcular.');
            $producto = $item instanceof Producto;
            $reservas = $producto ? ReservaStock::where('producto_id', $item->id) : ReservaStockModificador::where('modificador_opcion_id', $item->id);
            abort_if($stock < $reservas->activas()->lockForUpdate()->get(['cantidad'])->sum('cantidad') || ($producto && $item->maneja_stock_preparado && $stock < $item->stock_preparado),
                422, "Hay unidades reservadas o preparadas de {$item->nombre}.");
            $cambios[] = ['nombre' => $item->nombre, 'stock' => $actual, 'nuevo_stock' => $stock, 'costo' => $costo, 'nuevo_costo' => $valor, 'ventas' => $ajustes];
            if (! $guardar) {
                continue;
            }
            $item->aplicandoDiario = true;
            $item->forceFill(['stock' => $stock, 'costo_unitario' => $valor])->saveQuietly();
            $item->aplicandoDiario = false;
            AjusteStock::create([
                'producto_id' => $producto ? $item->id : null, 'modificador_opcion_id' => $producto ? null : $item->id,
                'tipo' => $inicio ? 'ENTRADA' : 'CORRECCION', 'cantidad' => abs($stock - $actual), 'stock_anterior' => $actual, 'stock_final' => $stock,
                'usuario_id' => auth('api')->id(), 'campo_stock' => 'stock', 'pedido_compra_id' => $pedido->id,
                'motivo' => mb_substr(($inicio ? 'Compra ' : 'Corrección ').substr($pedido->id, 0, 8).' · '.$pedido->proveedor_nombre.' · '.$pedido->referencia, 0, 255),
                'proveedor_id' => $pedido->proveedor_id, 'producto_comprado_id' => $entrada['producto_id'] ?? null,
                'operacion_costo_id' => $inicio ? ($entrada['operacion_id'] ?? null) : null,
                'costo_compra_unitario' => $entrada['costo_unitario'] ?? null, 'subtotal_compra' => $entrada['subtotal'] ?? null,
                'costo_promedio_resultante' => $promedio,
            ]);
            if ($stock !== $actual) {
                DB::afterCommit(fn () => StockActualizadoEvent::dispatch($producto ? $item->id : null, $stock, $producto ? null : $item->id));
            }
        }
        if ($guardar) {
            $pedido->secuencia = $pos;
            foreach (OrdenDetalle::whereIn('id', array_keys($ventas))->lockForUpdate()->get() as $detalle) {
                self::revisarVenta($detalle);
            }
        }

        return $cambios;
    }

    private static function igual($a,$b): bool
    {
        return ($a === null) === ($b === null) && (float) $a === (float) $b;
    }
}
