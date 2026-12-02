<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AgregarAdicionalOrdenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return mb_strtolower($this->user()?->role?->nombre ?? '') === 'mesero';
    }

    public function rules(): array
    {
        return [
            'producto_id' => ['required', 'integer', 'exists:productos,id'],
            'reserva_sesion' => ['nullable', 'uuid'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:20'],
            'nota' => ['nullable', 'string', 'max:255'],
            'destino_entrega' => ['nullable', 'in:mesa,llevar,delivery'],
            'modificador_opcion_ids' => ['nullable', 'array'],
            // Los IDs repetidos representan dos unidades de la misma pieza (p. ej. Ala + Ala).
            'modificador_opcion_ids.*' => ['integer', 'exists:modificador_opciones,id'],
        ];
    }
}
