<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UnirMesasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $principalId = $this->input('mesa_principal_id');

        return [
            'mesa_principal_id' => ['required', 'integer', 'exists:mesas,id'],
            'mesa_ids' => ['required', 'array', 'min:1'],
            'mesa_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:mesas,id',
                Rule::notIn([$principalId]),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'mesa_principal_id.required' => 'Debe seleccionar la mesa principal.',
            'mesa_principal_id.exists' => 'La mesa principal seleccionada no existe.',
            'mesa_ids.required' => 'Debe seleccionar al menos una mesa para unir.',
            'mesa_ids.min' => 'Debe seleccionar al menos una mesa para unir.',
            'mesa_ids.*.exists' => 'Una de las mesas seleccionadas no existe.',
            'mesa_ids.*.distinct' => 'No puede seleccionar la misma mesa dos veces.',
            'mesa_ids.*.not_in' => 'La mesa principal no puede seleccionarse como mesa secundaria.',
        ];
    }

    public function attributes(): array
    {
        return [
            'mesa_principal_id' => 'mesa principal',
            'mesa_ids' => 'mesas a unir',
        ];
    }
}
