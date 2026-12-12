<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UbicacionesDeliveryService
{
    public function paraFecha(int $mesero, string $fecha): Collection
    {
        $versiones = DB::table('servicio_delivery_ubicacion_versiones')
            ->where('fecha', '<=', $fecha)->groupBy('ubicacion_id')
            ->selectRaw('ubicacion_id, MAX(fecha) as fecha');
        return DB::table('servicio_delivery_ubicaciones as u')
            ->joinSub($versiones, 'ultima', 'ultima.ubicacion_id', '=', 'u.id')
            ->join('servicio_delivery_ubicacion_versiones as v', function ($join) {
                $join->on('v.ubicacion_id', '=', 'u.id')->on('v.fecha', '=', 'ultima.fecha');
            })
            ->where('u.mesero_id', $mesero)->orderBy('u.id')
            ->get(['u.id', 'v.nombre', 'v.archivada'])->keyBy('id');
    }

    public function crear(int $mesero, string $fecha, string $nombre, bool $reutilizar = true): object
    {
        $existente = $this->paraFecha($mesero, $fecha)->first(fn ($item) => mb_strtolower($item->nombre) === mb_strtolower($nombre));
        if ($existente) {
            abort_unless($reutilizar && !$existente->archivada, 422, 'Ya existe una ubicación con ese nombre.');
            return $existente;
        }
        // Conserva el nombre original donde lo permite el índice legado.
        $nombreBase = DB::table('servicio_delivery_ubicaciones')->where('mesero_id', $mesero)
            ->where('nombre', $nombre)->exists() ? (string) Str::uuid() : $nombre;
        $id = DB::table('servicio_delivery_ubicaciones')->insertGetId([
            'mesero_id' => $mesero, 'nombre' => $nombreBase,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->guardarVersion($id, $fecha, $nombre, false);
        return (object) ['id' => $id, 'nombre' => $nombre];
    }

    public function guardarVersion(int $id, string $fecha, string $nombre, bool $archivada): void
    {
        DB::table('servicio_delivery_ubicacion_versiones')->upsert(
            [['ubicacion_id' => $id, 'fecha' => $fecha, 'nombre' => $nombre, 'archivada' => $archivada]],
            ['ubicacion_id', 'fecha'], ['nombre', 'archivada']
        );
    }

    public function recorridosParaFecha(Collection $ubicaciones, string $fecha): Collection
    {
        if ($ubicaciones->isEmpty()) return collect();

        $vigentes = DB::table('servicio_delivery_ubicacion_recorridos')->whereIn('ubicacion_id', $ubicaciones->keys())
            ->where('fecha', '<=', $fecha)->groupBy('ubicacion_id')->selectRaw('ubicacion_id, MAX(fecha) as fecha');
        return DB::table('servicio_delivery_ubicacion_recorridos as r')->joinSub($vigentes, 'vigente', function ($join) {
            $join->on('r.ubicacion_id', '=', 'vigente.ubicacion_id')->on('r.fecha', '=', 'vigente.fecha');
        })->get(['r.ubicacion_id', 'r.fecha', 'r.puntos'])->keyBy('ubicacion_id')->map(fn ($recorrido) => [
            'fecha' => $recorrido->fecha, 'puntos' => json_decode($recorrido->puntos, true, flags: JSON_THROW_ON_ERROR),
        ]);
    }

    public function guardarRecorrido(int $mesero, int $ubicacion, string $fecha, array $puntos): void
    {
        abort_unless($this->paraFecha($mesero, $fecha)->has($ubicacion), 404, 'Ya no existe esa ubicación.');
        abort_if(count($puntos) === 1, 422, 'Marca al menos dos puntos para guardar el recorrido.');
        $coordenadas = array_map(fn (array $punto) => [
            'latitud' => round((float) $punto['latitud'], 6), 'longitud' => round((float) $punto['longitud'], 6),
        ], $puntos);
        if ($puntos[0]['es_origen_restaurante'] ?? false) {
            $coordenadas[0]['es_origen_restaurante'] = true;
        }
        DB::table('servicio_delivery_ubicacion_recorridos')->upsert(
            [['ubicacion_id' => $ubicacion, 'fecha' => $fecha, 'puntos' => json_encode($coordenadas, JSON_THROW_ON_ERROR)]],
            ['ubicacion_id', 'fecha'], ['puntos']
        );
    }

    public function recuerdos(int $mesero, string $fecha, Collection $clientes): Collection
    {
        $clientes = $clientes->filter()->unique()->values();
        if ($clientes->isEmpty()) return collect();

        return DB::table('ordenes as o')
            ->join('servicio_delivery_tarjetas as t', 't.orden_id', '=', 'o.id')
            ->join('servicio_delivery_ubicaciones as u', 'u.id', '=', 't.ubicacion_recordada_id')
            ->where('u.mesero_id', $mesero)->whereIn('o.cliente_id', $clientes)
            ->where('o.estado', '<>', 'cancelado')
            ->whereRaw('DATE(COALESCE(o.preorden_activada_en, o.fecha_orden, o.created_at)) < ?', [$fecha])
            ->orderByRaw('DATE(COALESCE(o.preorden_activada_en, o.fecha_orden, o.created_at)) DESC')
            ->orderByDesc('t.ubicacion_recordada_en')
            ->orderByDesc('o.id')
            ->get(['o.cliente_id', 't.ubicacion_recordada_id as ubicacion_id', 't.posicion_recordada as posicion'])
            ->unique('cliente_id')->keyBy('cliente_id');
    }
}
