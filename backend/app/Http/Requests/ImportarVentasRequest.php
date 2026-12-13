<?php

namespace App\Http\Requests;

use App\Services\ImportadorVentasService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportarVentasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Solo admin: controlado por el middleware CheckRole
    }

    public function rules(): array
    {
        return [
            'archivo' => ['required', 'file', 'mimes:csv,txt,xlsx,xls', 'max:5120'],
            'modo' => ['nullable', Rule::in([ImportadorVentasService::MODO_REEMPLAZAR, ImportadorVentasService::MODO_SUMAR])],
            'simular' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'archivo.required' => 'Seleccione el archivo de ventas (CSV o Excel).',
            'archivo.mimes' => 'El archivo debe ser CSV, TXT, XLSX o XLS.',
            'archivo.max' => 'El archivo no puede superar los 5 MB.',
            'modo.in' => 'El modo debe ser "reemplazar" o "sumar".',
        ];
    }
}
