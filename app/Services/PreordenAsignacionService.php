<?php

namespace App\Services;

use App\Events\PreordenActualizadaEvent;
use App\Models\{HistorialCambioOrden, Orden, OrdenServicioAsignacion, User};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Log};

class PreordenAsignacionService
{
    /** La responsabilidad futura se equilibra aparte de las dos fichas operativas. */
    public function asignarPendientes(?int $soloOrdenId = null): Collection
    {
        $presencia = app(ServicioAsignacionAutomaticaService::class);
        $idsActivos = $presencia->meserosConSesionActiva();
        // La mayoría de las consultas de Servicio no necesitan volver a bloquear ni repartir.
        $necesitaAsignacion = Orden::where('tipo_flujo', 'preorden')->where('estado_preorden', 'programada')->where('estado', '!=', 'cancelado')
            ->whereDate('fecha_programada', '>=', now()->toDateString())
            ->where(fn ($q) => $q->whereNull('estado_solicitud')->orWhere('estado_solicitud', 'aceptada'))
            ->when($soloOrdenId, fn ($q) => $q->whereKey($soloOrdenId))
            ->where(fn ($q) => $q->whereNull('mesero_id')
                ->orWhereNotIn('mesero_id', $idsActivos)
                ->orWhereDoesntHave('mesero.role', fn ($r) => $r->whereRaw('LOWER(nombre) = ?', ['mesero'])))
            ->exists();
        if (!$necesitaAsignacion) return collect();
        $asignadas = DB::transaction(function () use ($soloOrdenId, $idsActivos, $presencia) {
            $meseros = User::whereHas('role', fn ($q) => $q->whereRaw('LOWER(nombre) = ?', ['mesero']))
                ->orderBy('id')->lockForUpdate()->get();
            if ($meseros->isEmpty()) return collect();
            $pendientes = Orden::where('tipo_flujo', 'preorden')->where('estado_preorden', 'programada')
                ->whereDate('fecha_programada', '>=', now()->toDateString())
                ->where('estado', '!=', 'cancelado')
                ->where(fn ($q) => $q->whereNull('estado_solicitud')->orWhere('estado_solicitud', 'aceptada'))
                ->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
            $cargas = array_fill_keys($meseros->modelKeys(), 0);
            foreach ($pendientes as $orden) if (isset($cargas[$orden->mesero_id])) $cargas[$orden->mesero_id]++;
            $asignadas = collect();
            $destinos = app(OrdenDestinoService::class);
            foreach ($pendientes as $orden) {
                if ($soloOrdenId && $orden->id !== $soloOrdenId) continue;
                if ($orden->mesero_id && $idsActivos->contains($orden->mesero_id)
                    && $meseros->contains('id', $orden->mesero_id)) continue;

                $destino = $destinos->destinoPredeterminado($orden);
                $candidatos = $meseros->filter(fn (User $m) => $idsActivos->contains($m->id)
                    && $m->recibeDestinoAutomaticamente($destino));
                $antes = $orden->mesero_id;
                if (isset($cargas[$antes])) $cargas[$antes]--;
                $mesero = $candidatos->reject(fn ($m) => $presencia->enPausaDeAsignacion($m->id))
                    ->sortBy(fn ($m) => sprintf('%08d-%010d', $cargas[$m->id], $m->id))->first();
                if (!$mesero && !$antes) continue;
                $orden->update(['mesero_id' => $mesero?->id, 'tomada_en' => $mesero ? now() : null]);
                HistorialCambioOrden::create([
                    'orden_id' => $orden->id, 'user_id' => $mesero?->id ?? $antes, 'tipo_cambio' => 'estado_cambiado',
                    'datos_anterior' => ['mesero_id' => $antes],
                    'datos_nuevo' => ['mesero_id' => $mesero?->id, 'accion' => $mesero ? 'asignacion_preorden' : 'liberacion_preorden_sin_sesion', 'estado_preorden' => 'programada'],
                ]);
                if ($mesero) $cargas[$mesero->id]++;
                $asignadas->push($orden);
            }
            return $asignadas;
        }, 3);
        foreach ($asignadas as $orden) {
            try { event(new PreordenActualizadaEvent($orden, 'preorden_asignada')); }
            catch (\Throwable $e) { Log::warning('Preorden asignada sin aviso en tiempo real.', ['orden_id' => $orden->id, 'error' => $e->getMessage()]); }
        }
        return $asignadas;
    }

    /** La creación ya está confirmada; un aviso o fallo temporal no debe invalidar la venta. */
    public function asegurarAsignacion(?int $ordenId = null): void
    {
        try { $this->asignarPendientes($ordenId); }
        catch (\Throwable $e) { Log::warning('Asignación de preorden pendiente de reintento.', ['orden_id' => $ordenId, 'error' => $e->getMessage()]); }
    }

    /** Una preorden mixta conserva responsable para sus fichas virtuales al activarse. */
    public function conservarResponsableAlActivar(Orden $orden): void
    {
        if (!$orden->mesero_id) return;
        $mesero = User::whereKey($orden->mesero_id)
            ->whereIn('id', app(ServicioAsignacionAutomaticaService::class)->meserosConSesionActiva())
            ->whereHas('role', fn ($q) => $q->whereRaw('LOWER(nombre) = ?', ['mesero']))->first();
        if (!$mesero) { $orden->update(['mesero_id' => null, 'tomada_en' => null]); return; }
        $destinos = app(OrdenDestinoService::class)->destinosActuales($orden);
        if ($destinos->count() <= 1) return;
        foreach ($destinos as $destino) {
            if (!$mesero->recibeDestinoAutomaticamente($destino)) continue;
            OrdenServicioAsignacion::firstOrCreate(['orden_id' => $orden->id, 'destino_entrega' => $destino], ['mesero_id' => $mesero->id, 'tomada_en' => now()]);
        }
        $orden->update(['mesero_id' => null, 'tomada_en' => null]);
    }
}
