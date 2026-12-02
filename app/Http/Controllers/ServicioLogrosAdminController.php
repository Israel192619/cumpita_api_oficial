<?php
namespace App\Http\Controllers;

use App\Models\User;
use App\Services\{ConfiguracionService, ServicioLogrosService};
use Illuminate\Http\Request;

class ServicioLogrosAdminController extends Controller
{
    public function index(Request $request, ServicioLogrosService $logros, ConfiguracionService $configuracion)
    {
        $fecha = $request->validate(['fecha' => ['nullable', 'date_format:Y-m-d']])['fecha'] ?? now()->toDateString();
        $meseros = User::whereHas('role', fn ($query) => $query->whereRaw('LOWER(nombre) = ?', ['mesero']))
            ->orderBy('name')->get(['id', 'name']);
        return response()->json([
            'habilitado' => $configuracion->modoLogrosHabilitado(), 'fecha' => $fecha,
            'metas' => ServicioLogrosService::metasParaFecha($fecha),
            'meseros' => $meseros->map(function ($mesero) use ($fecha, $logros) {
                $resumen = $logros->resumen($mesero->id, $fecha);
                $conseguidas = collect($resumen['metas'])->filter(fn ($meta) => $resumen['puntos'] >= $meta['cantidad'])->values();
                return ['id' => $mesero->id, 'nombre' => $mesero->name, 'fichas_cerradas' => $resumen['fichas_cerradas'], 'fichas_ayudadas' => $resumen['fichas_ayudadas'], 'puntos' => $resumen['puntos'], 'insignias' => $conseguidas];
            }),
        ]);
    }
}
