<?php

namespace App\Http\Controllers;

use App\Models\Proveedor;
use App\Models\AjusteStock;
use App\Models\PedidoCompra;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProveedorController extends Controller
{
    public function index()
    {
        return response()->json(Proveedor::query()->orderBy('nombre')->get());
    }

    public function productos(Proveedor $proveedor)
    {
        $ids = AjusteStock::query()->whereNull('pedido_compra_id')
            ->where('proveedor_id', $proveedor->id)
            ->whereNotNull('operacion_costo_id')
            ->where(fn ($query) => $query->whereNotNull('producto_comprado_id')->orWhereNotNull('producto_id'))
            ->selectRaw('DISTINCT COALESCE(producto_comprado_id, producto_id) AS producto')
            ->pluck('producto')->map(fn ($id) => (int) $id);

        $pedidos = PedidoCompra::where('estado','recibido')->where('proveedor_id',$proveedor->id)->get(['lineas']);
        return response()->json($ids->merge($pedidos->flatMap(fn($p)=>array_column($p->lineas,'producto_id')))->unique()->values());
    }

    public function store(Request $request)
    {
        return response()->json($this->guardar($request, new Proveedor), 201);
    }

    public function update(Request $request, Proveedor $proveedor)
    {
        return response()->json($this->guardar($request, $proveedor));
    }

    private function guardar(Request $request, Proveedor $proveedor): Proveedor
    {
        $nombreUnico = Rule::unique('proveedores', 'nombre');
        if ($proveedor->exists) $nombreUnico->ignore($proveedor->id);
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:120', $nombreUnico],
            'contacto' => 'nullable|string|max:120',
            'telefono' => 'nullable|string|max:40',
            'correo' => 'nullable|email:rfc|max:160',
        ], ['nombre.unique' => 'Ya existe un proveedor con este nombre.']);
        try {
            $proveedor->fill($data)->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['nombre' => 'Ya existe un proveedor con este nombre.']);
        }

        return $proveedor;
    }
}
