<?php

namespace App\Http\Requests\Api\Venta;

use Illuminate\Foundation\Http\FormRequest;

class AjustarAnticipoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'anticipo' => ['required', 'numeric', 'min:0'],
            'anticipo_pagado' => ['required', 'numeric', 'min:0', 'lte:anticipo'],
            'letras_pagadas' => ['nullable', 'integer', 'min:0'],
            'motivo' => ['required', 'string', 'max:500'],
            'simular' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'anticipo_pagado.lte' => 'Lo pagado del anticipo no puede ser mayor al anticipo.',
            'motivo.required' => 'Escribe el motivo del ajuste; queda en las observaciones del predio.',
        ];
    }
}
