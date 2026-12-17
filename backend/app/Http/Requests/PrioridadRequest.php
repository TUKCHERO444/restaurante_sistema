<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PrioridadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'prioridad' => 'required|integer|in:0,1',
        ];
    }

    public function messages(): array
    {
        return [
            'prioridad.required' => 'La prioridad es obligatoria.',
            'prioridad.in' => 'La prioridad debe ser 0 (normal) o 1 (urgente).',
        ];
    }
}
