<?php

namespace App\Http\Controllers;

use App\Models\{Producto, Categoria, EstacionTrabajo, AjusteStock};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Cache, Validator, Storage, Log};
use Illuminate\Validation\ValidationException;

class ProductoImportController extends Controller
{
    private const FIELDS = ['nombre', 'descripcion', 'categoria_id', 'estacion_id', 'precio', 'activo', 'maneja_stock', 'stock_minimo'];

    public function catalogo()
    {
        return response()->json([
            'productos' => Producto::orderBy('id')->get()->map(fn ($p) => $p->only(['id', 'sku', ...self::FIELDS, 'stock', 'updated_at'])),
            'categorias' => Categoria::whereDoesntHave('children')->get(['id', 'nombre', 'parent_id']),
            'estaciones' => EstacionTrabajo::where('activa', true)->get(['id', 'nombre']),
        ]);
    }

    public function preview(Request $request)
    {
        // Remove abandoned image previews; active previews expire after 15 minutes.
        foreach (Storage::files('imports') as $path) {
            if (Storage::lastModified($path) < now()->subDay()->timestamp) Storage::delete($path);
        }
        if (is_string($request->input('filas'))) {
            $request->merge(['filas' => json_decode($request->input('filas'), true)]);
        }
        $input = $request->validate([
            'modo' => 'required|in:productos,precios', 'filas' => 'required|array|min:1|max:500',
            'filas.*' => 'required|array', 'imagenes' => 'sometimes|array|max:50',
            'imagenes.*' => 'file|image|mimes:jpg,jpeg,png,webp|max:2048|dimensions:max_width=8000,max_height=8000',
        ]);
        $plans = []; $errors = []; $seen = []; $names = [];
        foreach ($request->file('imagenes', []) as $file) {
            $name = $file->getClientOriginalName();
            if (isset($names[$name])) throw ValidationException::withMessages(['imagenes' => "Imagen repetida: $name"]);
            $names[$name] = $file;
        }
        foreach ($input['filas'] as $i => $row) {
            try {
                $plan = $this->plan($row, $input['modo']);
                $key = $plan['id'] ? 'id:'.$plan['id'] : 'sku:'.$plan['data']['sku'];
                if (isset($seen[$key])) throw ValidationException::withMessages(['fila' => 'Producto repetido en el archivo.']);
                $seen[$key] = true;
                $image = trim((string) ($row['imagen_archivo'] ?? ''));
                if ($image !== '' && $input['modo'] === 'productos') {
                    if (!isset($names[$image])) throw ValidationException::withMessages(['imagen_archivo' => "Adjunte la imagen $image."]);
                    $plan['image_name'] = $image;
                }
                $plans[] = $plan;
            } catch (ValidationException $e) {
                $errors[] = ['fila' => $i + 2, 'errores' => $e->errors()];
            }
        }
        if ($errors) return response()->json(['message' => 'Corrija las filas indicadas. No se guardó ningún cambio.', 'errores' => $errors], 422);
        $stored = [];
        try {
            foreach ($plans as &$plan) {
                if (isset($plan['image_name'])) {
                    $plan['image_temp'] = $names[$plan['image_name']]->store('imports');
                    $stored[] = $plan['image_temp'];
                }
            }
            unset($plan);
            $token = (string) \Illuminate\Support\Str::uuid();
            Cache::put('product-import:'.$token, ['usuario' => auth('api')->id(), 'plans' => $plans], now()->addMinutes(15));
        } catch (\Throwable $e) {
            Storage::delete($stored); throw $e;
        }
        return response()->json(['token' => $token, 'filas' => array_map(fn ($p) => [
            'id' => $p['id'], 'accion' => $p['id'] ? 'Actualizar' : 'Crear', 'nombre' => $p['data']['nombre'] ?? $p['nombre'],
            'anterior' => $p['anterior'], 'cambios' => $p['data'], 'imagen' => $p['image_name'] ?? null,
        ], $plans)]);
    }

    private function plan(array $row, string $modo): array
    {
        foreach ($row as $value) {
            if ($value !== null && !is_scalar($value)) throw ValidationException::withMessages(['fila' => 'Use únicamente texto, números o SI/NO en las celdas.']);
        }
        $allowed = ['id', 'sku', ...self::FIELDS, 'stock', 'updated_at', 'imagen_archivo'];
        if (array_diff(array_keys($row), $allowed)) throw ValidationException::withMessages(['columnas' => 'Hay columnas desconocidas. Descargue la plantilla actual.']);
        $id = $row['id'] ?? null;
        if ($id !== null && $id !== '' && (!ctype_digit((string) $id) || (int) $id < 1)) throw ValidationException::withMessages(['id' => 'ID inválido.']);
        $sku = strtoupper(trim((string) ($row['sku'] ?? '')));
        $p = $id ? Producto::find($id) : ($sku !== '' ? Producto::where('sku', $sku)->first() : null);
        if ($id && !$p) throw ValidationException::withMessages(['id' => 'Producto inexistente.']);
        if ($p && $sku !== '' && $sku !== (string) $p->sku) throw ValidationException::withMessages(['sku' => 'El SKU no coincide con el ID. No se puede cambiar desde Excel.']);
        if (!$p && $modo === 'precios') throw ValidationException::withMessages(['sku' => 'Producto inexistente. Use ID o SKU.']);
        if ($p && !empty($row['updated_at']) && (string) $row['updated_at'] !== $p->updated_at?->toISOString()) throw ValidationException::withMessages(['updated_at' => 'El producto cambió desde la exportación. Exporte nuevamente.']);
        $data = [];
        foreach ($modo === 'precios' ? ['precio'] : self::FIELDS as $field) {
            if (array_key_exists($field, $row) && $row[$field] !== '' && $row[$field] !== null) $data[$field] = $row[$field];
        }
        if (!$p) $data = ['sku' => $sku, 'activo' => true, 'maneja_stock' => false, ...$data];
        foreach (['activo', 'maneja_stock'] as $field) {
            if (array_key_exists($field, $data)) {
                if (is_bool($data[$field])) continue;
                $v = mb_strtoupper(trim((string) $data[$field]));
                if (!in_array($v, ['SI', 'SÍ', 'NO', '1', '0'], true)) throw ValidationException::withMessages([$field => 'Use SI o NO.']);
                $data[$field] = in_array($v, ['SI', 'SÍ', '1'], true);
            }
        }
        $rules = ['nombre' => 'sometimes|string|max:255', 'descripcion' => 'sometimes|string|max:5000',
            'categoria_id' => 'sometimes|integer|exists:categorias,id', 'estacion_id' => 'sometimes|integer|exists:estaciones_trabajo,id',
            'precio' => ['sometimes','regex:/^\d{1,8}([.,]\d{1,2})?$/'], 'stock_minimo' => 'sometimes|integer|min:0|max:2147483647'];
        if (!$p) { $rules['nombre'] = 'required|string|max:255'; $rules['categoria_id'] = 'required|integer|exists:categorias,id'; $rules['precio'][0] = 'required'; $rules['sku'] = 'required|string|max:64|regex:/^[A-Z0-9._-]+$/|unique:productos,sku'; }
        if ($modo === 'precios') $rules['precio'][0] = 'required';
        Validator::make($data, $rules)->validate();
        if (isset($data['precio'])) $data['precio'] = number_format((float) str_replace(',', '.', (string) $data['precio']), 2, '.', '');
        if (isset($data['categoria_id']) && Categoria::where('parent_id', $data['categoria_id'])->exists()) throw ValidationException::withMessages(['categoria_id' => 'Seleccione una categoría sin subcategorías.']);
        if (isset($data['estacion_id']) && !EstacionTrabajo::whereKey($data['estacion_id'])->where('activa', true)->exists()) throw ValidationException::withMessages(['estacion_id' => 'La estación debe estar activa.']);
        if ($p && isset($data['maneja_stock']) && $data['maneja_stock'] !== $p->maneja_stock) throw ValidationException::withMessages(['maneja_stock' => 'Cambie el tipo de inventario desde la edición individual.']);
        // Stock in exported existing rows is reference only: never overwrite live sales.
        if (!$p && $data['maneja_stock']) {
            $data['stock'] = $row['stock'] ?? 0; $data['stock_minimo'] ??= 0;
            Validator::make($data, ['stock' => 'required|integer|min:0|max:2147483647'])->validate();
        }
        return ['id' => $p?->id, 'nombre' => $p?->nombre, 'version' => $p?->getRawOriginal(),
            'anterior' => $p?->only(array_keys($data)), 'data' => $data];
    }

    public function confirmar(Request $request)
    {
        $request->validate(['token' => 'required|uuid']);
        $key = 'product-import:'.$request->token;
        return Cache::lock($key.':lock', 60)->block(5, function () use ($key) {
            $batch = Cache::get($key);
            abort_unless($batch && $batch['usuario'] === auth('api')->id(), 409, 'La vista previa expiró o ya se importó. Vuelva a cargar el archivo.');
            $createdFiles = [];
            try {
                DB::transaction(function () use ($batch, &$createdFiles) {
                    foreach ($batch['plans'] as $plan) {
                        $p = $plan['id'] ? Producto::whereKey($plan['id'])->lockForUpdate()->first() : new Producto;
                        if ($plan['id'] && (!$p || $p->getRawOriginal() !== $plan['version'])) abort(409, 'Un producto cambió después de la vista previa. Vuelva a importar.');
                        if (!$plan['id'] && Producto::where('sku', $plan['data']['sku'])->exists()) abort(409, 'Un SKU ya existe. Vuelva a importar.');
                        $data = $plan['data'];
                        if (isset($plan['image_temp'])) {
                            if (!Storage::exists($plan['image_temp'])) abort(409, 'La imagen temporal expiró.');
                            $path = 'productos/'.\Illuminate\Support\Str::uuid().'.'.pathinfo($plan['image_temp'], PATHINFO_EXTENSION);
                            if (!Storage::disk('public')->put($path, Storage::get($plan['image_temp']))) throw new \RuntimeException('No se pudo guardar la imagen.');
                            $createdFiles[] = $path; $data['imagen'] = $path;
                        }
                        $isNew = !$p->exists; $p->fill($data); $p->save();
                        if ($isNew && $p->maneja_stock && $p->stock > 0) AjusteStock::create([
                            'producto_id' => $p->id, 'tipo' => 'ENTRADA', 'cantidad' => $p->stock,
                            'stock_anterior' => 0, 'stock_final' => $p->stock, 'motivo' => 'Stock inicial importado desde Excel', 'usuario_id' => auth('api')->id(),
                        ]);
                        $snapshot = $p->only(['id','nombre','precio','activo','estacion_id','categoria_id']);
                        DB::afterCommit(function () use ($snapshot) {
                            try { event(new \App\Events\ProductoActualizadoEvent($snapshot)); } catch (\Throwable $e) { Log::warning('Notificación de importación pendiente', ['producto_id' => $snapshot['id']]); }
                        });
                    }
                });
            } catch (\Throwable $e) {
                Storage::disk('public')->delete($createdFiles);
                if ($e instanceof \Illuminate\Database\QueryException && in_array((string) $e->getCode(), ['23000', '23505'], true)) abort(409, 'Los datos cambiaron o un SKU ya existe. Vuelva a validar el archivo.');
                throw $e;
            }
            Cache::forget($key);
            Storage::delete(array_values(array_filter(array_column($batch['plans'], 'image_temp'))));
            return response()->json(['message' => 'Importación completada.', 'cantidad' => count($batch['plans'])]);
        });
    }
}
