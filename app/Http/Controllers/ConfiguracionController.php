<?php

namespace App\Http\Controllers;

use App\Events\ConfiguracionActualizada;
use App\Models\User;
use App\Services\ConfiguracionService;
use App\Services\TableroDeliveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConfiguracionController extends Controller
{
    private const ROLES_CAJA = ['admin', 'administrador', 'gerente', 'caja', 'cajero'];

    public function show(ConfiguracionService $configuracion)
    {
        $rol = mb_strtolower(trim(auth('api')->user()?->role?->nombre ?? ''));
        $opcionesCaja = [];
        if (in_array($rol, ['admin', 'administrador', 'gerente'], true)) {
            $delivery = app(TableroDeliveryService::class);
            $estado = $delivery->estadoCajaEfectivo();
            $opcionesCaja = [
                'caja_delivery_responsable_id' => $delivery->responsableCajaId(),
                'responsables_caja_delivery' => User::query()
                    ->whereHas('role', fn ($q) => $q->whereIn(DB::raw('LOWER(TRIM(nombre))'), self::ROLES_CAJA))
                    ->orderBy('name')->get(['id', 'name']),
                'caja_delivery_efectivo_id' => $estado['caja']?->id,
                'cajas_delivery_abiertas' => $estado['cajas']->load('user:id,name')->map(fn ($caja) => [
                    'id' => (int) $caja->id,
                    'responsable' => $caja->user?->name,
                ])->values(),
            ];
        }

        return response()->json([
            'pos' => ['editar_fecha_trabajo' => $configuracion->permiteFechaTrabajo()],
            'parrilla' => ['voz_habilitada' => $configuracion->vozParrillaHabilitada()],
            'restaurante' => $configuracion->ubicacionRestaurante(),
            'servicio' => [
                ...$opcionesCaja,
                'modo_logros' => $configuracion->modoLogrosHabilitado(),
                'meseros_delivery' => User::query()
                    ->whereHas('role', fn ($query) => $query->whereRaw('LOWER(nombre) = ?', ['mesero']))
                    ->orderBy('name')
                    ->get(['id', 'name', 'asignacion_delivery_automatica', 'asignacion_mesa_automatica',
                        'asignacion_llevar_automatica', 'acceso_tablero_delivery'])
                    ->map(fn (User $mesero) => [
                        'id' => (int) $mesero->id,
                        'nombre' => $mesero->name,
                        'seleccionado' => $mesero->recibeDestinoAutomaticamente('delivery'),
                        'mesa' => $mesero->recibeDestinoAutomaticamente('mesa'),
                        'llevar' => $mesero->recibeDestinoAutomaticamente('llevar'),
                        'tablero_delivery' => (bool) $mesero->acceso_tablero_delivery,
                    ])->values(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, ConfiguracionService $configuracion)
    {
        $data = $request->validate([
            'pos.editar_fecha_trabajo' => 'sometimes|required|boolean',
            'parrilla.voz_habilitada' => 'sometimes|required|boolean',
            'restaurante' => 'sometimes|required|array',
            'restaurante.latitud' => 'required_with:restaurante|numeric|between:-90,90',
            'restaurante.longitud' => 'required_with:restaurante|numeric|between:-180,180',
            'servicio.modo_logros' => 'sometimes|required|boolean',
            'servicio.meseros_delivery_ids' => 'sometimes|required|array',
            'servicio.meseros_delivery_ids.*' => 'integer|distinct|exists:users,id',
            'servicio.asignaciones_meseros' => 'sometimes|required|array|list',
            'servicio.asignaciones_meseros.*' => 'required|array:id,mesa,llevar,delivery,tablero_delivery',
            'servicio.asignaciones_meseros.*.id' => 'required|integer|distinct|exists:users,id',
            'servicio.asignaciones_meseros.*.mesa' => 'required|boolean',
            'servicio.asignaciones_meseros.*.llevar' => 'required|boolean',
            'servicio.asignaciones_meseros.*.delivery' => 'required|boolean',
            'servicio.asignaciones_meseros.*.tablero_delivery' => 'required|boolean',
            'servicio.caja_delivery_responsable_id' => 'sometimes|nullable|integer|exists:users,id|prohibits:servicio.caja_delivery_efectivo_id',
            'servicio.caja_delivery_efectivo_id' => 'sometimes|required|integer|min:1',
        ]);
        $cajaResponsable = $data['servicio']['caja_delivery_responsable_id'] ?? null;
        abort_if($cajaResponsable !== null && !User::whereKey($cajaResponsable)->whereHas('role',
            fn ($q) => $q->whereIn(DB::raw('LOWER(TRIM(nombre))'), self::ROLES_CAJA))->exists(),
            422, 'Selecciona un responsable autorizado de Caja.');
        if (isset($data['pos'])) {
            DB::table('configuraciones')->updateOrInsert(
                ['clave' => 'pos.editar_fecha_trabajo'],
                ['valor' => $data['pos']['editar_fecha_trabajo']]
            );
        }
        if (isset($data['parrilla']['voz_habilitada'])) {
            DB::table('configuraciones')->updateOrInsert(
                ['clave' => 'parrilla.voz_habilitada'],
                ['valor' => $data['parrilla']['voz_habilitada']]
            );
        }
        if (isset($data['restaurante'])) {
            DB::table('ubicacion_restaurante')->updateOrInsert(
                ['id' => 1],
                ['latitud' => $data['restaurante']['latitud'], 'longitud' => $data['restaurante']['longitud'], 'updated_at' => now(), 'created_at' => now()]
            );
        }
        if (array_key_exists('meseros_delivery_ids', $data['servicio'] ?? [])) {
            $ids = collect($data['servicio']['meseros_delivery_ids'] ?? [])->map(fn ($id) => (int) $id);
            $meseros = User::query()
                ->whereHas('role', fn ($query) => $query->whereRaw('LOWER(nombre) = ?', ['mesero']));
            $idsMeseros = (clone $meseros)->pluck('id');
            abort_if($ids->diff($idsMeseros)->isNotEmpty(), 422, 'Solo se pueden seleccionar usuarios con rol Mesero.');
            DB::transaction(function () use ($ids, $meseros) {
                (clone $meseros)->whereNotIn('id', $ids)->update(['asignacion_delivery_automatica' => false]);
                $meseros->whereIn('id', $ids)->update(['asignacion_delivery_automatica' => true]);
            });
        }
        if (isset($data['servicio']['asignaciones_meseros'])) {
            $asignaciones = collect($data['servicio']['asignaciones_meseros'])->keyBy('id');
            DB::transaction(function () use ($asignaciones) {
                $meseros = User::query()->whereIn('id', $asignaciones->keys())
                    ->whereHas('role', fn ($query) => $query->whereRaw('LOWER(nombre) = ?', ['mesero']))
                    ->orderBy('id')->lockForUpdate()->get();
                abort_if($meseros->count() !== $asignaciones->count(), 422, 'Solo se pueden seleccionar usuarios con rol Mesero.');
                foreach ($meseros as $mesero) {
                    $opciones = $asignaciones->get($mesero->id);
                    $mesero->forceFill([
                        'asignacion_mesa_automatica' => $opciones['mesa'],
                        'asignacion_llevar_automatica' => $opciones['llevar'],
                        'asignacion_delivery_automatica' => $opciones['delivery'],
                        // Delivery automático ya concede acceso por sí mismo.
                        'acceso_tablero_delivery' => $opciones['tablero_delivery'],
                    ])->save();
                }
            }, 3);
        }
        if (isset($data['servicio']['caja_delivery_efectivo_id'])) {
            app(TableroDeliveryService::class)->seleccionarCajaEfectivo((int) $data['servicio']['caja_delivery_efectivo_id']);
        } elseif (array_key_exists('caja_delivery_responsable_id', $data['servicio'] ?? [])) {
            DB::table('servicio_delivery_configuracion')->where('id', 1)->update([
                'caja_responsable_id' => $cajaResponsable,
                'caja_efectivo_id' => null,
            ]);
        }
        if (array_key_exists('modo_logros', $data['servicio'] ?? [])) {
            DB::table('configuraciones')->updateOrInsert(['clave' => 'servicio.modo_logros'], ['valor' => $data['servicio']['modo_logros']]);
            \Illuminate\Support\Facades\Cache::forget('servicio:modo_logros:v1');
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
