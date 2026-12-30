<?php

namespace App\Http\Controllers;

use App\Events\CajaActualizadaEvent;
use App\Events\StockActualizadoEvent;
use App\Models\AjusteStock;
use App\Models\Caja;
use App\Models\MovimientoCaja;
use App\Models\PedidoCompra;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\ReservaStock;
use App\Models\ReservaStockModificador;
use App\Services\DiarioCosto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CompraController extends Controller
{
    public function index(Request $request)
    {
        $d = $request->validate([
            'estado' => 'nullable|in:todos,pendiente,recibido,cancelado', 'q' => 'nullable|string|max:180',
            'pago' => 'nullable|in:pagado,parcial,sin_pagar,favor', 'desde' => 'nullable|date_format:Y-m-d', 'hasta' => 'nullable|date_format:Y-m-d',
        ]);
        $q = PedidoCompra::query();
        if (! empty($d['desde'])) {
            $q->whereDate('created_at', '>=', $d['desde']);
        }
        if (! empty($d['hasta'])) {
            $q->whereDate('created_at', '<=', $d['hasta']);
        }
        if (isset($d['q'])) {
            $texto = '%'.mb_strtolower(ltrim($d['q'], '#')).'%';
            $q->where(fn ($f) => $f->where('id', 'like', $texto)->orWhere('busqueda', 'like', $texto)
                ->orWhereRaw('LOWER(proveedor_nombre) LIKE ?', [$texto])->orWhereRaw('LOWER(referencia) LIKE ?', [$texto]));
        }
        $resumen = (clone $q)->selectRaw("COALESCE(SUM(CASE WHEN estado='recibido' THEN total ELSE 0 END),0) comprado,
            COALESCE(SUM(CASE WHEN estado!='cancelado' AND total>pagado THEN total-pagado ELSE 0 END),0) saldo,
            COUNT(CASE WHEN estado='pendiente' THEN 1 END) pendientes, COUNT(CASE WHEN estado='recibido' THEN 1 END) recibidos")->toBase()->first();
        if (($d['estado'] ?? 'todos') !== 'todos') {
            $q->where('estado', $d['estado']);
        }
        if (! empty($d['pago'])) {
            if ($d['pago'] === 'favor') {
                $q->whereRaw("pagado > CASE WHEN estado='cancelado' THEN 0 ELSE total END");
            } else {
                $q->where('estado', '!=', 'cancelado');
                match ($d['pago']) {
                    'sin_pagar' => $q->where('pagado', 0)->where('total', '>', 0),
                    'parcial' => $q->where('pagado', '>', 0)->whereColumn('pagado', '<', 'total'),
                    'pagado' => $q->whereColumn('pagado', 'total'),
                };
            }
        }

        return response()->json($q->latest()->orderByDesc('id')->paginate(20)->toArray() + ['resumen' => $resumen]);
    }

    private function formulario(Request $r): array
    {
        $d = $r->validate([
            'proveedor_id' => 'nullable|integer|exists:proveedores,id', 'referencia' => 'nullable|string|max:180',
            'lineas' => 'required|array|list|min:1|max:50', 'lineas.*' => 'required|array:producto_id,opcion_id,cantidad,costo_unitario,subtotal',
            'lineas.*.producto_id' => 'required|integer|exists:productos,id', 'lineas.*.opcion_id' => 'nullable|integer|min:1',
            'lineas.*.cantidad' => 'required|integer|min:1|max:1000000', 'lineas.*.subtotal' => 'nullable|numeric|min:0|max:10000000000000|decimal:0,2',
            'lineas.*.costo_unitario' => 'required|numeric|min:0|max:10000000|decimal:0,4',
        ]);
        $lineas = collect($d['lineas'])->map(function ($l) {
            $p = Producto::findOrFail($l['producto_id']);
            $id = isset($l['opcion_id']) ? (int) $l['opcion_id'] : null;
            $o = $id ? $p->opciones()->whereKey($id)->first() : null;
            abort_unless($p->activo && ($id ? $p->metodo_costo === 'opciones' && $o?->activo && $o->maneja_stock :
                $p->metodo_costo === 'promedio' && $p->maneja_stock), 422, 'Revisa la configuración del producto o variante.');
            $cantidad = (int) $l['cantidad'];
            $subtotal = isset($l['subtotal']) ? (float) $l['subtotal'] : null;
            $costo = $subtotal === null ? (float) $l['costo_unitario'] : $subtotal / $cantidad;
            abort_if($costo > 10000000, 422, 'El costo unitario supera el límite.');

            return ['producto_id' => $p->id, 'opcion_id' => $id, 'nombre' => $p->nombre.($o ? ' · '.$o->nombre : ''), 'cantidad' => $cantidad,
                'costo_unitario' => round($costo, 4), 'subtotal' => $subtotal, 'operacion_id' => (string) Str::uuid()];
        });
        abort_if($lineas->duplicates(fn ($l) => $l['opcion_id'] ? 'o'.$l['opcion_id'] : 'p'.$l['producto_id'])->isNotEmpty(), 422, 'Agrupa los productos repetidos.');
        $proveedor = Proveedor::find($d['proveedor_id'] ?? null);

        return ['proveedor_id' => $proveedor?->id, 'proveedor_nombre' => $proveedor?->nombre, 'referencia' => $d['referencia'] ?? null,
            'lineas' => $lineas->all(), 'busqueda' => mb_strtolower($lineas->pluck('nombre')->implode(' ')),
            'total' => round($lineas->sum(fn ($l) => $l['subtotal'] ?? round($l['cantidad'] * $l['costo_unitario'], 2)), 2)];
    }

    private function firma(Request $r): string
    {
        return hash('sha256', json_encode([$r->user('api')->id, $r->path(), $r->except(['huella'])], JSON_THROW_ON_ERROR));
    }

    public function crear(Request $r)
    {
        $r->validate(['id' => 'required|uuid', 'operacion' => 'prohibited', 'motivo' => 'prohibited', 'estado' => 'sometimes|in:pendiente,recibido']);

        return DB::transaction(function () use ($r) {
            $firma = $this->firma($r);
            $p = PedidoCompra::firstOrCreate(['id' => $r->input('id')], fn () => $this->formulario($r) + ['estado' => 'pendiente', 'firma' => $firma, 'version' => 1, 'pagado' => 0]);
            abort_unless($p->firma === $firma, 409, 'El identificador ya corresponde a otra compra.');
            if ($p->wasRecentlyCreated) {
                abort_if(AjusteStock::where('operacion_costo_id', $p->id)->exists(), 409, 'Esta entrada ya existe en el historial anterior.');
                $cambios = [];
                if ($r->input('estado') === 'recibido') {
                    $p->estado = 'recibido';
                    $p->recibido_en = now();
                    $cambios = app(DiarioCosto::class)->aplicar($p, [], $p->lineas, true);
                    $p->save();
                }
                $this->registrar($p, $r, $p->recibido_en ? 'Compra recibida' : 'Pedido creado', ['ahora' => $p->lineas, 'cambios' => $cambios]);
            }

            return response()->json($p);
        }, 3);
    }

    public function historial(PedidoCompra $pedido)
    {
        return DB::table('historial_compras as h')->join('users as u', 'u.id', '=', 'h.usuario_id')
            ->where('pedido_id', $pedido->id)->orderByDesc('h.id')
            ->get(['h.accion', 'h.fecha', 'h.motivo', 'h.metodo', 'h.monto', 'h.datos', 'u.name as usuario'])
            ->map(function ($h) {
                $h->datos = json_decode($h->datos);

                return $h;
            });
    }

    private function registrar($p, $r, $accion, $datos, $monto = null, $movimiento = null): void
    {
        DB::table('historial_compras')->insert([
            'pedido_id' => $p->id, 'usuario_id' => $r->user('api')->id, 'operacion' => $r->input('operacion', (string) Str::uuid()),
            'firma' => $this->firma($r), 'accion' => $accion, 'fecha' => now(), 'motivo' => $r->input('motivo'),
            'datos' => json_encode($datos, JSON_THROW_ON_ERROR), 'monto' => $monto, 'metodo' => $monto ? $r->input('metodo') : null,
            'movimiento_id' => $movimiento,
        ]);
    }

    private function repetida($r, $p): bool
    {
        if (! $r->filled('operacion')) {
            return false;
        }
        $fila = DB::table('historial_compras')->where('operacion', $r->input('operacion'))->lockForUpdate()->first();
        if (! $fila) {
            return false;
        }
        abort_unless($fila->pedido_id === $p->id && $fila->firma === $this->firma($r), 409, 'Operación ya utilizada.');

        return true;
    }

    public function simular(Request $r, PedidoCompra $pedido)
    {
        return $this->cambiar($r, $pedido, false);
    }

    public function actualizar(Request $r, PedidoCompra $pedido)
    {
        return $this->cambiar($r, $pedido, true);
    }

    private function cambiar(Request $r, PedidoCompra $pedido, bool $guardar)
    {
        $r->validate(['estado' => 'required|in:pendiente,recibido,cancelado', 'version' => 'sometimes|integer|min:1',
            'operacion' => 'sometimes|uuid', 'motivo' => 'nullable|string|max:240', 'huella' => 'sometimes|string|size:64',
            'resolucion' => 'sometimes|in:favor,reembolso_pendiente']);

        return DB::transaction(function () use ($r, $pedido, $guardar) {
            $p = PedidoCompra::lockForUpdate()->findOrFail($pedido->id);
            if ($guardar && $this->repetida($r, $p)) {
                return response()->json($p);
            }
            $estado = $r->input('estado');
            $editar = $r->has('lineas');
            if (! $editar && $estado === $p->estado && $guardar && ! $r->has('version')) {
                return response()->json($p);
            }
            abort_if(! $editar && $estado === $p->estado, 409, 'El pedido ya está en ese estado.');
            abort_unless($p->editable, 409, $p->estado === 'cancelado' ? 'Pedido anulado.' : (! $p->secuencia ? 'Recepción sin historial verificable.' : 'Han pasado 30 días desde la recepción. No puedes editar ni anular esta compra.'));
            $recibido = $p->estado === 'recibido';
            abort_if($recibido && $estado === 'pendiente', 409, 'No se puede volver a pendiente.');
            abort_if($editar && $estado === 'cancelado', 422, 'Anula sin editar productos.');
            abort_if(($recibido || $editar || $p->version > 1 || $p->pagado > 0) && ! $r->filled('version'), 409, 'Actualiza la compra antes de continuar.');
            abort_if($r->filled('version') && $r->integer('version') !== $p->version, 409, 'Otra persona modificó la compra. Actualiza la lista.');
            if ($recibido || $estado === 'cancelado') {
                $r->validate(['motivo' => 'required|string|max:240']);
            }
            abort_if(collect($p->lineas)->sum('devueltos') > 0, 409, 'Esta compra tiene devoluciones físicas. No puedes sustituir ni anular la recepción original.');
            $antes = $p->only(['estado', 'referencia', 'proveedor_nombre', 'total', 'lineas']);
            if ($editar) {
                $datos = $this->formulario($r);
                abort_if($p->pagado > 0 && $datos['proveedor_id'] != $p->proveedor_id, 422, 'No puedes cambiar de proveedor con pagos registrados.');
                $p->fill($datos);
            }
            $p->estado = $estado;
            $p->resolucion = $p->favor ? $r->input('resolucion', 'reembolso_pendiente') : null;
            abort_if($p->resolucion === 'favor' && ! $p->proveedor_id, 422, 'El saldo a favor requiere proveedor.');
            $cambios = [];
            if ($recibido || $estado === 'recibido') {
                $cambios = app(DiarioCosto::class)->aplicar($p, $recibido ? $antes['lineas'] : [], $estado === 'cancelado' ? [] : $p->lineas, $guardar);
                if (! $recibido) {
                    $p->recibido_en = now();
                }
            }
            $comparacion = fn ($filas) => array_map(fn ($l) => array_intersect_key($l, array_flip(['producto_id', 'opcion_id', 'nombre', 'cantidad', 'costo_unitario', 'subtotal'])), $filas);
            $vista = ['antes' => $comparacion($antes['lineas']), 'despues' => $estado === 'cancelado' ? [] : $comparacion($p->lineas), 'cambios' => $cambios, 'total' => $p->total, 'favor' => $p->favor, 'saldo' => $p->saldo, 'version' => $p->version];
            $huella = hash('sha256', json_encode([$vista, $r->except('huella')]));
            if (! $guardar) {
                return response()->json($vista + compact('huella'));
            }
            abort_if(($recibido || $editar || $r->has('huella')) && $r->input('huella') !== $huella, 409, 'Los datos cambiaron. Revisa de nuevo la comparación.');
            $p->version++;
            $p->save();
            $accion = $estado === 'cancelado' ? 'Pedido anulado' : ($estado === 'recibido' && ! $recibido ? 'Compra recibida' : 'Pedido editado');
            $this->registrar($p, $r, $accion, ['antes' => $antes, 'ahora' => $p->lineas, 'resolucion' => $p->resolucion] + $vista);

            return response()->json($p);
        }, 3);
    }

    public function devolver(Request $r, PedidoCompra $pedido)
    {
        $d = $r->validate(['operacion' => 'required|uuid', 'version' => 'required|integer', 'indice' => 'required|integer|min:0',
            'cantidad' => 'required|integer|min:1', 'motivo' => 'required|string|max:240', 'resolucion' => 'required|in:favor,reembolso_pendiente']);

        return DB::transaction(function () use ($r, $pedido, $d) {
            $p = PedidoCompra::lockForUpdate()->findOrFail($pedido->id);
            if ($this->repetida($r, $p)) {
                return response()->json($p);
            }
            abort_unless($p->estado === 'recibido' && $p->editable && (int) $d['version'] === $p->version, 409, 'Compra vencida o modificada. Actualiza la lista.');
            $lineas = $p->lineas;
            $l = $lineas[$d['indice']] ?? null;
            $cantidad = (int) $d['cantidad'];
            $prev = $l['devueltos'] ?? 0;
            abort_unless($l && $cantidad + $prev <= $l['cantidad'], 422, 'Supera la cantidad recibida disponible para devolver.');
            $importe = $l['subtotal'] ?? round($l['cantidad'] * $l['costo_unitario'], 2);
            $abono = round($importe * ($prev + $cantidad) / $l['cantidad'], 2) - round($importe * $prev / $l['cantidad'], 2);
            $producto = Producto::lockForUpdate()->findOrFail($l['producto_id']);
            abort_unless($l['opcion_id'] ? $producto->metodo_costo === 'opciones' : $producto->metodo_costo === 'promedio', 409, 'Cambió el método de costo del producto.');
            $items = $producto->maneja_stock ? [$producto] : [];
            if ($l['opcion_id']) {
                $items[] = $producto->opciones()->whereKey($l['opcion_id'])->lockForUpdate()->firstOrFail();
            }
            abort_unless($items, 422, 'Revisa el control de stock.');
            foreach ($items as $item) {
                $general = $item instanceof Producto;
                $reservas = $general ? ReservaStock::where('producto_id', $item->id) : ReservaStockModificador::where('modificador_opcion_id', $item->id);
                $antes = $item->stock;
                $final = $antes - $cantidad;
                abort_if(! $item->maneja_stock || $final < $reservas->activas()->lockForUpdate()->get(['cantidad'])->sum('cantidad') || ($general && $item->maneja_stock_preparado && $final < $item->stock_preparado),
                    422, 'Stock insuficiente, reservado o preparado.');
                $item->stock = $final;
                $item->saveQuietly();
                AjusteStock::create(['producto_id' => $general ? $item->id : null, 'modificador_opcion_id' => $general ? null : $item->id,
                    'pedido_compra_id' => $p->id, 'tipo' => 'SALIDA', 'stock_anterior' => $antes, 'stock_final' => $final, 'cantidad' => $cantidad,
                    'usuario_id' => $r->user('api')->id, 'motivo' => 'Devolución a proveedor · '.substr($p->id, 0, 8), 'campo_stock' => 'stock']);
                DB::afterCommit(fn () => StockActualizadoEvent::dispatch($general ? $item->id : null, $final, $general ? null : $item->id));
            }
            $lineas[$d['indice']]['devueltos'] = $prev + $cantidad;
            $p->lineas = $lineas;
            $p->total = round($p->total - $abono, 2);
            $p->resolucion = $p->favor ? ($p->proveedor_id ? $d['resolucion'] : 'reembolso_pendiente') : null;
            $p->version++;
            $p->save();
            $this->registrar($p, $r, 'Devolución a proveedor', ['producto' => $l['nombre'], 'cantidad' => $cantidad, 'abono' => round($abono, 2), 'saldo' => $p->saldo]);

            return response()->json($p);
        }, 3);
    }

    private function abiertas(int $usuario)
    {
        return Caja::where('estado', 'abierta')->where(fn ($q) => $q->where('user_id', $usuario)
            ->orWhereHas('usuarios', fn ($u) => $u->where('users.id', $usuario)));
    }

    public function cajas(Request $r)
    {
        return $this->abiertas($r->user('api')->id)->with('user:id,name')->get()->map(fn ($c) => ['id' => $c->id, 'nombre' => $c->user->name]);
    }

    public function creditos(PedidoCompra $pedido)
    {
        if (! $pedido->proveedor_id) {
            return [];
        }

        return PedidoCompra::where('proveedor_id', $pedido->proveedor_id)->where('resolucion', 'favor')
            ->where('id', '!=', $pedido->id)->get()->filter(fn ($p) => $p->favor > 0)
            ->map(fn ($p) => ['id' => $p->id, 'favor' => $p->favor])->values();
    }

    public function pagar(Request $r, PedidoCompra $pedido)
    {
        $d = $r->validate(['operacion' => 'required|uuid', 'version' => 'required|integer', 'tipo' => 'required|in:pago,reembolso',
            'origen' => 'required_if:metodo,credito|nullable|uuid', 'metodo' => 'required|in:caja,externo,transferencia,qr,credito', 'caja_id' => 'required_if:metodo,caja|nullable|integer',
            'monto' => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99', 'motivo' => 'nullable|string|max:240']);

        return DB::transaction(function () use ($r, $pedido, $d) {
            $p = PedidoCompra::lockForUpdate()->findOrFail($pedido->id);
            if ($this->repetida($r, $p)) {
                return response()->json($p);
            }
            abort_if($p->version !== (int) $d['version'], 409, 'Actualiza la compra antes de pagar.');
            $pago = $d['tipo'] === 'pago';
            $monto = (float) $d['monto'];
            abort_if($monto > ($pago ? $p->saldo : $p->favor), 422, 'El importe supera el saldo disponible.');
            $movimiento = null;
            $usuario = $r->user('api')->id;
            if ($d['metodo'] === 'credito') {
                $origen = PedidoCompra::lockForUpdate()->findOrFail($d['origen']);
                abort_unless($pago && $p->proveedor_id && $p->proveedor_id === $origen->proveedor_id && $origen->id !== $p->id &&
                    $origen->resolucion === 'favor' && $origen->favor >= $monto, 422, 'El crédito del proveedor ya no está disponible.');
                $origen->pagado = round($origen->pagado - $monto, 2);
                if (! $origen->favor) {
                    $origen->resolucion = null;
                }
                $origen->version++;
                $origen->save();
                $traspaso = clone $r;
                $traspaso->setJson(clone $r->json());
                $traspaso->merge(['operacion' => (string) Str::uuid()]);
                $this->registrar($origen, $traspaso, 'Crédito aplicado a #'.substr($p->id, 0, 8), ['destino' => $p->id], $monto);
            }
            if ($d['metodo'] === 'caja') {
                $caja = $this->abiertas($usuario)->whereKey($d['caja_id'])->lockForUpdate()->first();
                abort_unless($caja, 422, 'La caja está cerrada o no tienes acceso.');
                if ($pago) {
                    $disponible = $caja->monto_apertura + $caja->pagos()->where('metodo_pago', 'efectivo')->sum('monto_pagado')
                        + $caja->movimientos()->where('estado', 'ACTIVO')->where('tipo', 'INGRESO')->sum('monto')
                        - $caja->movimientos()->where('estado', 'ACTIVO')->where('tipo', 'RETIRO')->sum('monto')
                        - $caja->gastos()->where('estado', 'ACTIVO')->sum('monto');
                    abort_if($monto > round($disponible, 2), 422, 'No hay suficiente efectivo en la caja.');
                }
                $movimiento = MovimientoCaja::create(['caja_id' => $caja->id, 'usuario_id' => $usuario, 'estado' => 'ACTIVO',
                    'tipo' => $pago ? 'RETIRO' : 'INGRESO', 'monto' => $monto, 'motivo' => ($pago ? 'Pago' : 'Reembolso').' compra '.substr($p->id, 0, 8).' · '.$p->proveedor_nombre])->id;
                DB::afterCommit(fn () => event(new CajaActualizadaEvent($caja->id,'movimiento_registrado')));
            }
            $p->pagado = round($p->pagado + ($pago ? $monto : -$monto),2);
            if (! $p->favor) {
                $p->resolucion = null;
            }
            $p->version++;
            $p->save();
            $this->registrar($p,$r,$pago ? 'Pago registrado' : 'Reembolso recibido',['saldo' => $p->saldo, 'favor' => $p->favor, 'origen' => $d['origen'] ?? null],$monto,$movimiento);

            return response()->json($p);
        }, 3);
    }
}
