<?php

namespace App\Http\Controllers;

use App\Events\CajaActualizadaEvent;
use App\Events\ServicioFichaActualizadaEvent;
use App\Models\Orden;
use App\Models\PagoOrden;
use App\Models\PagoOrdenCorreccion;
use App\Models\Caja;
use App\Models\CobroDeliveryOffline;
use App\Models\User;
use App\Services\TableroDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PagoOrdenController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = PagoOrden::with('orden', 'caja', 'usuario:id,name,username', 'correcciones.usuario:id,name,username');

        if ($request->has('id_orden')) {
            $query->where('id_orden', $request->input('id_orden'));
        }

        $pagos = $query->orderBy('fecha_pago', 'desc')->get();

        return response()->json($pagos, 200);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        return $this->registrarPago($request);
    }

    public function storeDelivery(Request $request, int $orden, TableroDeliveryService $delivery)
    {
        $delivery->verificarMesero($request->user('api'));
        $request->validate([
            'saldo_esperado' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'monto_recibido' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999.99'],
            'tipo_pago' => ['prohibited'],
        ]);
        abort_if($request->input('metodo_pago') === 'qr', 422, 'Anota el QR para que caja verifique el ingreso.');
        $request->merge(['id_orden' => $orden, 'tipo_pago' => 'pago']);

        return $this->registrarPago($request, $delivery);
    }

    public function guardarCobroDeliveryOffline(Request $request, TableroDeliveryService $delivery)
    {
        $mesero = $request->user('api');
        $delivery->verificarMesero($mesero);
        $datos = $request->validate([
            'id' => ['required', 'uuid'],
            'orden_id' => ['required', 'integer', 'min:1'],
            'metodo_pago' => ['required', 'in:efectivo,qr'],
            'saldo_esperado' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999.99'],
            'monto_recibido' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999.99'],
            'referencia' => ['nullable', 'string', 'max:80'],
        ]);
        $datos['orden_id'] = (int) $datos['orden_id'];
        $datos['saldo_esperado'] = round((float) $datos['saldo_esperado'], 2);
        $datos['monto_recibido'] = round((float) $datos['monto_recibido'], 2);
        $datos['referencia'] = $datos['metodo_pago'] === 'qr' ? ($datos['referencia'] ?? null) : null;
        abort_if($datos['metodo_pago'] === 'qr' && $datos['monto_recibido'] > $datos['saldo_esperado'], 422,
            'El monto del QR supera el saldo que se guardó en el celular.');
        $huella = hash('sha256', json_encode($datos, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $delivery, $mesero, $datos, $huella) {
            $actual = User::query()->lockForUpdate()->findOrFail($mesero->id);
            $delivery->verificarMesero($actual);
            $anterior = CobroDeliveryOffline::query()->whereKey($datos['id'])->lockForUpdate()->first();
            if ($anterior) {
                abort_unless((int) $anterior->mesero_id === (int) $actual->id && hash_equals($anterior->huella, $huella),
                    409, 'Ese identificador ya pertenece a otro registro de cobro.');
                return $this->reciboCobroOffline($anterior);
            }

            $orden = Orden::query()->lockForUpdate()->findOrFail($datos['orden_id']);
            $delivery->verificarPedido($orden, $actual);
            $cobro = CobroDeliveryOffline::create([
                ...$datos,
                'mesero_id' => $actual->id,
                'numero_orden' => $orden->numero_orden,
                'cambio_devuelto' => $datos['metodo_pago'] === 'efectivo'
                    ? max(0, round($datos['monto_recibido'] - $datos['saldo_esperado'], 2)) : 0,
                'estado' => 'por_verificar',
                'huella' => $huella,
            ]);

            return $datos['metodo_pago'] === 'efectivo'
                ? $this->conciliarCobroOffline($request, $delivery, $cobro)
                : $this->reciboCobroOffline($cobro);
        }, 3);
    }

    public function listarQrDelivery()
    {
        $cobros = CobroDeliveryOffline::query()->where('metodo_pago', 'qr')
            ->whereIn('estado', ['por_verificar', 'por_revisar'])
            ->with('mesero:id,name')->orderByDesc('created_at')->get()
            ->map(fn (CobroDeliveryOffline $cobro) => [
                ...$cobro->resumen(), 'mesero' => $cobro->mesero?->name, 'anotado_en' => $cobro->created_at,
            ]);

        return response()->json($cobros)->header('Cache-Control', 'no-store');
    }

    public function resolverQrDeliveryOffline(Request $request, string $cobro, TableroDeliveryService $delivery)
    {
        // Estas acciones pertenecen a Caja y Administración, que pueden comprobar el abono.
        $accion = $request->validate(['accion' => ['required', 'in:verificar,descartar']])['accion'];

        return DB::transaction(function () use ($request, $delivery, $cobro, $accion) {
            $pendiente = CobroDeliveryOffline::query()->where('metodo_pago', 'qr')->lockForUpdate()->findOrFail($cobro);
            if ($pendiente->estado !== 'por_verificar') return $this->reciboCobroOffline($pendiente);
            if ($accion === 'descartar') {
                $pendiente->update(['estado' => 'descartado']);
                return $this->reciboCobroOffline($pendiente);
            }

            return $this->conciliarCobroOffline($request, $delivery, $pendiente, desdeCaja: true);
        }, 3);
    }

    private function conciliarCobroOffline(Request $request, TableroDeliveryService $delivery, CobroDeliveryOffline $cobro, bool $desdeCaja = false)
    {
        if ($cobro->orden_id === null) {
            return $this->marcarCobroParaRevision($cobro, 'El pedido ya no está disponible.');
        }

        $request->merge([
            'id_orden' => $cobro->orden_id,
            'tipo_pago' => 'pago',
            'metodo_pago' => $cobro->metodo_pago,
            'saldo_esperado' => $cobro->saldo_esperado,
            'monto_recibido' => $cobro->monto_recibido,
        ]);
        try {
            $pago = $this->registrarPago($request, $delivery, $desdeCaja);
        } catch (HttpExceptionInterface $error) {
            if (!in_array($error->getStatusCode(), [403, 404, 409, 422], true)) throw $error;

            return $this->marcarCobroParaRevision($cobro, $error->getMessage() ?: 'Revisa el cobro con caja.');
        }
        $recibo = $pago->getData(true);
        if ($pago->getStatusCode() !== 201) {
            return $this->marcarCobroParaRevision($cobro, $recibo['error'] ?? 'Revisa el cobro con caja.');
        }

        $cobro->update(['estado' => 'registrado', 'pago_id' => $recibo['pago']['id']]);

        return $this->reciboCobroOffline($cobro);
    }

    private function marcarCobroParaRevision(CobroDeliveryOffline $cobro, string $motivo)
    {
        $cobro->update(['estado' => 'por_revisar', 'motivo' => $motivo]);

        return $this->reciboCobroOffline($cobro);
    }

    private function reciboCobroOffline(CobroDeliveryOffline $cobro)
    {
        $saldo = $cobro->estado === 'registrado'
            ? Orden::query()->find($cobro->orden_id)?->saldo_pendiente : null;

        return response()->json([
            'cobro' => $cobro->resumen(),
            'saldo_pendiente' => $saldo === null ? null : round((float) $saldo, 2),
        ])->header('Cache-Control', 'no-store');
    }

    private function registrarPago(Request $request, ?TableroDeliveryService $delivery = null, bool $qrVerificadoEnCaja = false)
    {
        $request->validate([
            'id_orden'       => 'required|exists:ordenes,id',
            'monto_recibido' => 'required|numeric|min:0.01',
            'metodo_pago'    => 'required|in:efectivo,qr',
            'tipo_pago'      => 'required|in:pago,devolucion',
            'monto_pagado'   => 'nullable|numeric',
            'cambio_devuelto' => 'nullable|numeric',
        ]);

        return DB::transaction(function () use ($request, $delivery, $qrVerificadoEnCaja) {

            $orden = Orden::lockForUpdate()->findOrFail($request->id_orden);
            if (!$qrVerificadoEnCaja) $delivery?->verificarPedido($orden, $request->user('api'));
            abort_if($orden->estado === 'cancelado', 422,
                'No se pueden registrar pagos en una orden cancelada.');
            $cajaId = null;

            // Solo el efectivo entra a la caja. Para cobrar efectivo debe existir
            // una caja física abierta a la que el cajero está autorizado.
            if ($request->metodo_pago === 'efectivo') {
                $usuarioId = auth('api')->id();
                $caja = $delivery ? $delivery->cajaEfectivo(true) : Caja::where(function ($query) use ($usuarioId) {
                        $query->where('user_id', $usuarioId)
                            ->orWhereHas('usuarios', fn ($usuarios) => $usuarios->where('users.id', $usuarioId));
                    })
                    ->where('estado', 'abierta')
                    ->lockForUpdate()
                    ->first();

                if (!$caja) {
                    return response()->json([
                        'error' => $delivery ? 'La caja configurada para delivery no está disponible. Consulta con Administración.'
                            : 'No tienes acceso a una caja abierta para registrar pagos en efectivo.'
                    ], 422);
                }

                $cajaId = $caja->id;
            }

            $pagosAnteriores = PagoOrden::where('id_orden', $orden->id)
                ->sum('monto_pagado');

            $saldoActual = (float) $orden->total - (float) $pagosAnteriores;
            $montoRecibido = (float) $request->monto_recibido;
            if ($delivery) {
                $saldoActual = round($saldoActual, 2);
                $this->verificarSaldoDelivery($request, $saldoActual);
                abort_if($request->metodo_pago === 'qr' && $montoRecibido > $saldoActual, 422, 'El monto QR supera el saldo pendiente.');
            }
            $tipoPago = $request->tipo_pago;

            $totalPagado = PagoOrden::where('id_orden', $orden->id)
            ->where('tipo_pago', '!=', 'devolucion')
            ->sum('monto_pagado');

            $totalDevuelto = abs(
                PagoOrden::where('id_orden', $orden->id)
                    ->where('tipo_pago', 'devolucion')
                    ->sum('monto_pagado')
            );

            if ($tipoPago === 'devolucion') {
                $saldoDisponibleParaDevolver = $totalPagado - $totalDevuelto - (float) $orden->total;
                $montoDevolucionMaxima = max(0, (float) $pagosAnteriores - (float) $orden->total);

                // if ($montoDevolucionMaxima <= 0) {
                //     return response()->json([
                //         'error' => 'No hay saldo para devolver en esta orden.'
                //     ], 422);
                // }
                if ($saldoDisponibleParaDevolver <= 0) {
                    return response()->json([
                        'error' => 'No existe un monto disponible para devolver.'
                    ], 422);
                }

                // Si el frontend proporciona monto_pagado y cambio_devuelto, usarlos
                // De lo contrario, calcularlos
                if ($request->has('monto_pagado') && $request->has('cambio_devuelto')) {
                    $montoPagado = -(float) $request->monto_pagado;
                    $cambioDevuelto = -(float) $request->cambio_devuelto;
                    $montoRecibidoNegativo = -$montoRecibido;
                } else {
                    // Interpretamos $montoRecibido como la cantidad en efectivo que el cajero entrega al cliente
                    // Ej: debe devolverse 45 pero el cajero entrega 50 por falta de cambio.
                    // Guardamos:
                    // - 'monto_recibido' => negativo del efectivo entregado (ej -50)
                    // - 'monto_pagado' => negativo del monto aplicado a la devolución (ej -45)
                    // - 'cambio_devuelto' => negativo del excedente entregado al cliente (ej -5)

                    $montoEntregado = $montoRecibido; // positivo tal como viene del frontend
                    $montoAplicado = min($montoEntregado, $montoDevolucionMaxima);
                    $excedente = max(0, $montoEntregado - $montoAplicado);

                    $montoPagado = -$montoAplicado; // lo que se resta de lo abonado al pedido
                    $cambioDevuelto = $excedente > 0 ? -$excedente : 0;
                    $montoRecibidoNegativo = -$montoEntregado;
                }

                $montoRecibido = $montoRecibidoNegativo;
                $montoAbonado = $montoPagado;
            } else {
                if ($saldoActual <= 0) {
                    return response()->json([
                        'error' => 'La orden ya se encuentra completamente pagada.'
                    ], 422);
                }

                $montoAbonado = min($montoRecibido, $saldoActual);
                $cambioDevuelto = 0;

                if ($montoRecibido > $saldoActual) {
                    $cambioDevuelto = $montoRecibido - $saldoActual;
                }
            }

            $pago = PagoOrden::create([
                'id_orden'        => $orden->id,
                'caja_id'          => $cajaId,
                'user_id'          => auth('api')->id(),
                'monto_recibido'  => $montoRecibido,
                'monto_pagado'    => $montoAbonado,
                'cambio_devuelto' => $cambioDevuelto,
                'metodo_pago'     => $request->metodo_pago,
                'tipo_pago'       => $tipoPago,
                'fecha_pago'      => now(),
            ]);

            $pagosTotales = PagoOrden::where('id_orden', $orden->id)->sum('monto_pagado');
            $orden->estado_pago = $pagosTotales <= 0
                ? 'pendiente'
                : ($pagosTotales < (float) $orden->total ? 'parcial' : 'completado');
            if ($orden->tipo_orden === 'delivery') {
                $orden->delivery_monto_esperado = null;
                $orden->delivery_cambio_preparado = false;
                $orden->delivery_cambio_preparado_por = null;
                $orden->delivery_cambio_preparado_en = null;
            }
            $orden->save();

            $saldoPendiente = max(0, (float) $orden->total - (float) $pagosTotales);

            $eventoCaja = new CajaActualizadaEvent(
                (int) ($cajaId ?? 0),
                $tipoPago === 'devolucion' ? 'devolucion_registrada' : 'pago_registrado'
            );
            if ($delivery) {
                DB::afterCommit(fn () => rescue(fn () => event($eventoCaja)));
            } else {
                event($eventoCaja);
            }
            DB::afterCommit(fn () => $delivery
                ? rescue(fn () => event(ServicioFichaActualizadaEvent::desdeOrden($orden, 'pago_delivery')))
                : event(ServicioFichaActualizadaEvent::desdeOrden($orden, 'pago_delivery')));

            return response()->json([
                'mensaje'         => 'Pago procesado correctamente.',
                'pago'            => $pago->load('usuario:id,name,username'),
                'monto_recibido'  => $montoRecibido,
                'monto_abonado'   => $montoAbonado,
                'cambio_devuelto' => round($cambioDevuelto, 2),
                'saldo_pendiente' => round($saldoPendiente, 2),
            ], 201);
        });
    }

    public function storeDividido(Request $request)
    {
        return $this->registrarDividido($request);
    }

    public function storeDeliveryDividido(Request $request, int $orden, TableroDeliveryService $delivery)
    {
        $delivery->verificarMesero($request->user('api'));
        $request->validate([
            'saldo_esperado' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'pagos.*.monto_aplicado' => ['numeric', 'decimal:0,2', 'max:99999999.99'],
            'pagos.*.monto_recibido' => ['nullable', 'numeric', 'decimal:0,2', 'max:99999999.99'],
        ]);
        $request->merge(['id_orden' => $orden]);

        return $this->registrarDividido($request, $delivery);
    }

    private function registrarDividido(Request $request, ?TableroDeliveryService $delivery = null)
    {
        $data = $request->validate([
            'id_orden' => ['required', 'exists:ordenes,id'],
            'pagos' => ['required', 'array', 'min:2', 'max:10'],
            'pagos.*.metodo_pago' => ['required', 'in:efectivo,qr'],
            'pagos.*.monto_aplicado' => ['required', 'numeric', 'min:0.01'],
            'pagos.*.monto_recibido' => ['nullable', 'numeric', 'min:0.01'],
        ]);

        if ($delivery) {
            abort_if(collect($data['pagos'])->contains('metodo_pago', 'qr'), 422,
                'Anota el QR por separado para que caja verifique el ingreso.');
        }

        return DB::transaction(function () use ($data, $request, $delivery) {
            $orden = Orden::lockForUpdate()->findOrFail($data['id_orden']);
            $delivery?->verificarPedido($orden, $request->user('api'));
            abort_if($orden->estado === 'cancelado', 422, 'No se pueden registrar pagos en una orden cancelada.');

            $pagosAnteriores = round((float) PagoOrden::where('id_orden', $orden->id)->sum('monto_pagado'), 2);
            $saldoActual = round(max(0, (float) $orden->total - $pagosAnteriores), 2);
            if ($delivery) $this->verificarSaldoDelivery($request, $saldoActual);
            abort_if($saldoActual <= 0, 422, 'La orden ya se encuentra completamente pagada.');

            $partes = collect($data['pagos'])->map(function (array $pago) {
                $aplicado = round((float) $pago['monto_aplicado'], 2);
                $recibido = $pago['metodo_pago'] === 'qr'
                    ? $aplicado
                    : round((float) ($pago['monto_recibido'] ?? $aplicado), 2);
                abort_if($recibido < $aplicado, 422, 'En efectivo, el monto recibido no puede ser menor al monto aplicado.');
                return [
                    'metodo_pago' => $pago['metodo_pago'],
                    'monto_aplicado' => $aplicado,
                    'monto_recibido' => $recibido,
                ];
            });

            $totalAplicado = round((float) $partes->sum('monto_aplicado'), 2);
            abort_if($totalAplicado > $saldoActual, 422, 'Los pagos divididos superan el saldo pendiente.');

            $cajaId = null;
            if ($partes->contains(fn ($pago) => $pago['metodo_pago'] === 'efectivo')) {
                $usuarioId = auth('api')->id();
                $caja = $delivery ? $delivery->cajaEfectivo(true) : Caja::where(function ($query) use ($usuarioId) {
                        $query->where('user_id', $usuarioId)
                            ->orWhereHas('usuarios', fn ($usuarios) => $usuarios->where('users.id', $usuarioId));
                    })
                    ->where('estado', 'abierta')
                    ->lockForUpdate()
                    ->first();
                abort_unless($caja, 422, $delivery ? 'La caja configurada para delivery no está disponible. Consulta con Administración.'
                    : 'No tienes acceso a una caja abierta para registrar pagos en efectivo.');
                $cajaId = $caja->id;
            }

            $pagos = $partes->map(fn (array $parte) => PagoOrden::create([
                'id_orden' => $orden->id,
                'caja_id' => $parte['metodo_pago'] === 'efectivo' ? $cajaId : null,
                'user_id' => auth('api')->id(),
                'monto_recibido' => $parte['monto_recibido'],
                'monto_pagado' => $parte['monto_aplicado'],
                'cambio_devuelto' => round($parte['monto_recibido'] - $parte['monto_aplicado'], 2),
                'metodo_pago' => $parte['metodo_pago'],
                'tipo_pago' => 'pago',
                'fecha_pago' => now(),
            ]));

            $pagadoTotal = round($pagosAnteriores + $totalAplicado, 2);
            $saldoPendiente = round(max(0, (float) $orden->total - $pagadoTotal), 2);
            $orden->estado_pago = $saldoPendiente <= 0 ? 'completado' : 'parcial';
            if ($orden->tipo_orden === 'delivery') {
                $orden->delivery_monto_esperado = null;
                $orden->delivery_cambio_preparado = false;
                $orden->delivery_cambio_preparado_por = null;
                $orden->delivery_cambio_preparado_en = null;
            }
            $orden->save();

            DB::afterCommit(function () use ($orden, $cajaId, $delivery) {
                $cajaActualizada = fn () => event(new CajaActualizadaEvent((int) ($cajaId ?? 0), 'pago_dividido_registrado'));
                $fichaActualizada = fn () => event(ServicioFichaActualizadaEvent::desdeOrden($orden, 'pago_delivery'));
                if ($delivery) {
                    rescue($cajaActualizada);
                    rescue($fichaActualizada);
                } else {
                    $cajaActualizada();
                    $fichaActualizada();
                }
            });

            return response()->json([
                'mensaje' => 'Pagos divididos procesados correctamente.',
                'pagos' => $pagos->map->load('usuario:id,name,username')->values(),
                'total_aplicado' => $totalAplicado,
                'saldo_pendiente' => $saldoPendiente,
            ], 201);
        });
    }

    private function verificarSaldoDelivery(Request $request, float $saldoActual): void
    {
        abort_unless(round((float) $request->input('saldo_esperado'), 2) === $saldoActual, 409,
            'El saldo cambió. Vuelve a abrir el cobro y revisa el nuevo importe.');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $pago = PagoOrden::with('orden')->findOrFail($id);

        return response()->json($pago, 200);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        return response()->json([
            'error' => 'No está permitido modificar un pago registrado.'
        ], 403);
    }

    /**
     * Corrige únicamente el medio de cobro, sin alterar el importe aplicado.
     * El movimiento original queda trazable mediante pago_orden_correcciones.
     */
    public function corregirMetodo(Request $request, PagoOrden $pago)
    {
        $usuario = auth('api')->user();
        $rol = mb_strtolower(trim($usuario?->role?->nombre ?? ''));
        abort_unless(in_array($rol, ['cajero', 'caja'], true), 403,
            'Solo un cajero puede corregir el método de pago.');

        $data = $request->validate([
            'metodo_pago' => ['required', 'in:efectivo,qr'],
            'motivo' => ['required', 'string', 'min:4', 'max:500'],
        ]);

        $resultado = DB::transaction(function () use ($pago, $data, $usuario) {
            $pago = PagoOrden::with('caja')->lockForUpdate()->findOrFail($pago->id);
            abort_unless($pago->tipo_pago === 'pago', 422,
                'Las devoluciones no se corrigen desde el historial de pagos.');
            abort_if($pago->metodo_pago === $data['metodo_pago'], 422,
                'Selecciona un método diferente al registrado.');

            $cajaAnteriorId = $pago->caja_id;
            $montoRecibidoAnterior = $pago->monto_recibido;
            $cambioDevueltoAnterior = $pago->cambio_devuelto;
            $cajaNuevaId = null;

            if ($pago->metodo_pago === 'efectivo') {
                abort_unless(
                    $pago->caja
                    && $pago->caja->estado === 'abierta'
                    && $pago->caja->estaDisponiblePara((int) $usuario->id),
                    422,
                    'La caja de este pago ya está cerrada o no te pertenece; no se puede cambiar su método.'
                );
            }

            if ($data['metodo_pago'] === 'efectivo') {
                $caja = Caja::where(function ($query) use ($usuario) {
                        $query->where('user_id', $usuario->id)
                            ->orWhereHas('usuarios', fn ($usuarios) => $usuarios->where('users.id', $usuario->id));
                    })
                    ->where('estado', 'abierta')
                    ->lockForUpdate()
                    ->first();
                abort_unless($caja, 422,
                    'Necesitas una caja abierta para corregir este pago a efectivo.');
                $cajaNuevaId = $caja->id;
            }

            PagoOrdenCorreccion::create([
                'pago_orden_id' => $pago->id,
                'user_id' => $usuario->id,
                'metodo_anterior' => $pago->metodo_pago,
                'metodo_nuevo' => $data['metodo_pago'],
                'caja_anterior_id' => $cajaAnteriorId,
                'caja_nueva_id' => $cajaNuevaId,
                'monto_recibido_anterior' => $montoRecibidoAnterior,
                'cambio_devuelto_anterior' => $cambioDevueltoAnterior,
                'motivo' => trim($data['motivo']),
            ]);

            $pago->metodo_pago = $data['metodo_pago'];
            $pago->caja_id = $cajaNuevaId;
            if ($data['metodo_pago'] === 'qr') {
                $pago->monto_recibido = $pago->monto_pagado;
                $pago->cambio_devuelto = 0;
            }
            $pago->save();

            return [
                'pago' => $pago->fresh(['caja', 'usuario:id,name,username', 'correcciones.usuario:id,name,username']),
                'cajas' => collect([$cajaAnteriorId, $cajaNuevaId])->filter()->unique()->values()->all(),
            ];
        });

        foreach ($resultado['cajas'] as $cajaId) {
            event(new CajaActualizadaEvent((int) $cajaId, 'metodo_pago_corregido'));
        }

        return response()->json([
            'message' => 'Método de pago corregido correctamente.',
            'pago' => $resultado['pago'],
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        return response()->json([
            'error' => 'No está permitido eliminar registros de pago.'
        ], 403);
    }
}
