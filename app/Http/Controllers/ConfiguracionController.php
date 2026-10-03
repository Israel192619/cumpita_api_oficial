<?php

namespace App\Http\Controllers;

use App\Events\ConfiguracionActualizada;
use App\Models\User;
use App\Services\ConfiguracionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConfiguracionController extends Controller
{
    public function show(ConfiguracionService $configuracion)
    {
        return response()->json([
            'pos' => ['editar_fecha_trabajo' => $configuracion->permiteFechaTrabajo()],
            'restaurante' => $configuracion->ubicacionRestaurante(),
            'servicio' => [
                'meseros_delivery' => User::query()
                    ->whereHas('role', fn ($query) => $query->whereRaw('LOWER(nombre) = ?', ['mesero']))
                    ->orderBy('name')
                    ->get(['id', 'name', 'asignacion_delivery_automatica'])
                    ->map(fn (User $mesero) => [
                        'id' => (int) $mesero->id,
                        'nombre' => $mesero->name,
                        'seleccionado' => (bool) $mesero->asignacion_delivery_automatica,
                    ])->values(),
            ],
        ]);
    }

    public function update(Request $request, ConfiguracionService $configuracion)
    {
        $data = $request->validate([
            'pos.editar_fecha_trabajo' => 'sometimes|required|boolean',
            'restaurante' => 'sometimes|required|array',
            'restaurante.latitud' => 'required_with:restaurante|numeric|between:-90,90',
            'restaurante.longitud' => 'required_with:restaurante|numeric|between:-180,180',
            'servicio.meseros_delivery_ids' => 'sometimes|required|array',
            'servicio.meseros_delivery_ids.*' => 'integer|distinct|exists:users,id',
        ]);
        if (isset($data['pos'])) {
            DB::table('configuraciones')->updateOrInsert(
                ['clave' => 'pos.editar_fecha_trabajo'],
                ['valor' => $data['pos']['editar_fecha_trabajo']]
            );
        }
        if (isset($data['restaurante'])) {
            DB::table('ubicacion_restaurante')->updateOrInsert(
                ['id' => 1],
                ['latitud' => $data['restaurante']['latitud'], 'longitud' => $data['restaurante']['longitud'], 'updated_at' => now(), 'created_at' => now()]
            );
        }
        if (isset($data['servicio'])) {
            $ids = collect($data['servicio']['meseros_delivery_ids'] ?? [])->map(fn ($id) => (int) $id);
            $meseros = User::query()
                ->whereHas('role', fn ($query) => $query->whereRaw('LOWER(nombre) = ?', ['mesero']));
            $idsMeseros = (clone $meseros)->pluck('id');
            abort_if($ids->diff($idsMeseros)->isNotEmpty(), 422, 'Solo se pueden seleccionar usuarios con rol Mesero.');
            $meseros->update(['asignacion_delivery_automatica' => false]);
            if ($ids->isNotEmpty()) {
                User::whereIn('id', $ids)->update(['asignacion_delivery_automatica' => true]);
            }
        }
        try {
            ConfiguracionActualizada::dispatch();
        } catch (\Throwable $exception) {
            // El ajuste ya está guardado; la consulta periódica recuperará el estado.
            report($exception);
        }

        return $this->show($configuracion);
    }
}
