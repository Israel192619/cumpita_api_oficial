<?php

namespace App\Services;

use App\Events\OrdenCreadaEvent;
use App\Events\PreordenActualizadaEvent;
use App\Jobs\SendGrillOrderPush;
use App\Models\Orden;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PreordenActivationService
{
    public function activar(int $ordenId, ?int $usuarioId = null): Orden
    {
        $orden = DB::transaction(function () use ($ordenId, $usuarioId) {
            // Mismo orden de bloqueos que el reparto: primero meseros, luego la orden.
            \App\Models\User::whereHas('role', fn ($q) => $q->whereRaw('LOWER(nombre) = ?', ['mesero']))->orderBy('id')->lockForUpdate()->get(['id']);
            $orden = Orden::with([
                'detalles.opciones.modificadorOpcion.modificador',
                'detalles.estadosEstacion',
            ])->lockForUpdate()->findOrFail($ordenId);

            abort_unless($orden->tipo_flujo === 'preorden', 422, 'La orden seleccionada no es una preorden.');
            abort_if($orden->estado === 'cancelado', 422, 'Una preorden cancelada no puede activarse.');
            abort_if($orden->estado_preorden === 'activada', 409, 'La preorden ya fue activada.');
            abort_if($orden->estado_solicitud === 'pendiente', 422, 'La solicitud debe ser aceptada antes de activar la preorden.');
            abort_if($orden->estado_preorden === 'cancelada', 422, 'Una preorden cancelada no puede activarse.');

            $orden->update([
                'estado_preorden' => 'activada',
                'preorden_activada_en' => now(),
                'preorden_activada_por' => $usuarioId,
                'fecha_orden' => now(),
                'estado' => 'pendiente',
            ]);

            app(PreordenAsignacionService::class)->conservarResponsableAlActivar($orden);

            $kds = app(KdsEstacionService::class);
            foreach ($orden->detalles as $detalle) {
                $detalle->unsetRelation('estadosEstacion');
                $kds->sincronizarDetalle($detalle);
            }

            return $orden->fresh(['cliente', 'mesa', 'detalles.producto', 'detalles.estadosEstacion']);
        }, 3);

        $this->publicarActivacion($orden);
        return $orden;
    }

    /** Corrige solo la llegada: nunca revierte productos, inventario o cobros. */
    public function corregirLlegada(int $ordenId, int $usuarioId): Orden
    {
        $orden = DB::transaction(function () use ($ordenId, $usuarioId) {
            \App\Models\User::whereHas('role', fn ($q) => $q->whereRaw('LOWER(nombre) = ?', ['mesero']))->orderBy('id')->lockForUpdate()->get(['id']);
            $orden = Orden::with('detalles.historialCambios.user')->lockForUpdate()->findOrFail($ordenId);
            abort_unless($orden->tipo_flujo === 'preorden' && $orden->tipo_orden !== 'delivery', 422, 'Solo se corrige la llegada de preórdenes para mesa o llevar.');
            abort_if(in_array($orden->estado, ['cancelado','entregado'], true), 422, 'No se puede corregir una ficha entregada o cancelada.');
            abort_unless($orden->estado_preorden === 'activada', 409, 'La preorden ya está esperando al cliente.');
            foreach ($orden->detalles as $detalle) {
                $estado = app(ServicioColaboracionService::class)->estado($detalle);
                abort_if($estado['entregado_por_id'] || $estado['llevando_por_id'], 422, 'Hay productos entregados o en camino. Revisa la ficha con el mesero antes de corregir su llegada.');
            }
            $anterior = $orden->only(['estado_preorden','preorden_activada_en','preorden_activada_por','fecha_orden','estado']);
            $orden->update(['estado_preorden'=>'programada','preorden_activada_en'=>null,'preorden_activada_por'=>null,'estado'=>'pendiente']);
            \App\Models\HistorialCambioOrden::create(['orden_id'=>$orden->id,'user_id'=>$usuarioId,'tipo_cambio'=>'estado_cambiado','datos_anterior'=>$anterior,'datos_nuevo'=>['origen'=>'preorden_llegada','accion'=>'cliente_no_llego','estado_preorden'=>'programada']]);
            return $orden->fresh();
        }, 3);
        try { event(new PreordenActualizadaEvent($orden, 'preorden_llegada_corregida')); }
        catch (\Throwable $e) { Log::warning('Llegada corregida sin aviso en tiempo real.', ['orden_id'=>$orden->id]); }
        return $orden;
    }

    /** Activa deliveries al entrar en su ventana operativa de tres minutos. */
    public function activarDeliveriesProximos(): void
    {
        $ids = Orden::query()
            ->where('tipo_flujo', 'preorden')
            ->where('estado_preorden', 'programada')
            ->where('estado', '!=', 'cancelado')
            ->where('tipo_orden', 'delivery')
            ->where(fn ($query) => $query->whereNull('estado_solicitud')->orWhere('estado_solicitud', 'aceptada'))
            ->whereNotNull('fecha_programada')
            ->where('fecha_programada', '<=', now()->addMinutes(3))
            ->whereDate('fecha_programada', now()->toDateString())
            ->pluck('id');

        foreach ($ids as $id) {
            try {
                $this->activar((int) $id);
            } catch (\Throwable $e) {
                Log::warning('No se pudo activar automáticamente la preorden delivery.', [
                    'orden_id' => (int) $id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function publicarActivacion(Orden $orden): void
    {
        try {
            event(new PreordenActualizadaEvent($orden, 'preorden_activada'));
            event(new OrdenCreadaEvent($orden));
            SendGrillOrderPush::dispatch($orden->id)->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('La preorden fue activada, pero no se pudo publicar el aviso.', [
                'orden_id' => $orden->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
