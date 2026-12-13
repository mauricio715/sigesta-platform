<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegistrarAbastecimientoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.insumo_id' => ['required', 'integer', 'exists:insumos,id'],
            'items.*.cantidad_a_comprar' => ['required', 'numeric', 'gt:0'],
            'items.*.necesidad_total' => ['nullable', 'numeric', 'min:0'],
            'items.*.stock_utilizable' => ['nullable', 'numeric', 'min:0'],
            'items.*.primer_mes' => ['nullable', 'date_format:Y-m'],
            'items.*.temporada_alta' => ['nullable', 'boolean'],
            'items.*.meses_temporada_alta' => ['nullable', 'array'],
            'items.*.meses_temporada_alta.*' => ['string', 'max:7'],
            'resolver_pendientes' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'Indique al menos un insumo a comprar.',
            'items.*.insumo_id.exists' => 'Uno de los insumos no existe.',
            'items.*.cantidad_a_comprar.gt' => 'La cantidad a comprar debe ser mayor a cero.',
        ];
    }
}
