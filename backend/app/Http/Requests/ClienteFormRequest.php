<?php

namespace App\Http\Requests;

use App\Models\Cliente;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ClienteFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $cliente = $this->route('cliente');
        if (! $cliente instanceof Cliente) {
            $cliente = $cliente ? Cliente::find($cliente) : null;
        }

        $tipo = $this->input('tipo_documento', $cliente?->tipo_documento);

        $documento = match ($tipo) {
            'DNI' => 'regex:/^\d{8}$/',
            'RUC', 'CE', 'PASAPORTE' => 'regex:/^\d{11}$/',
            default => 'max:20',
        };

        $unico = Rule::unique('clientes', 'numero_documento');
        if ($cliente) {
            $unico->ignore($cliente->id);
        }

        $reglas = [
            'nombre' => ['required', 'string', 'regex:/^[\pL\s]+$/u', 'max:255'],
            'tipo_documento' => ['required', 'in:DNI,RUC,CE,PASAPORTE'],
            'numero_documento' => ['required', 'string', $documento, $unico],
            'correo' => ['nullable', 'email', 'max:255'],
            'telefono' => ['nullable', 'string', 'regex:/^9\d{8}$/'],
            'direccion' => ['nullable', 'string', 'max:500'],
        ];

        if ($this->isMethod('put') || $this->isMethod('patch')) {
            $reglas = array_map(
                fn (array $regla) => array_merge(['sometimes'], $regla),
                $reglas,
            );
        }

        return $reglas;
    }

    public function messages(): array
    {
        return [
            'nombre.required' => 'El nombre del cliente es obligatorio.',
            'nombre.regex' => 'El nombre solo debe contener letras y espacios.',
            'tipo_documento.required' => 'El tipo de documento es obligatorio.',
            'tipo_documento.in' => 'Tipo inválido. Use: DNI, RUC, CE o PASAPORTE.',
            'numero_documento.required' => 'El número de documento es obligatorio.',
            'numero_documento.regex' => 'El número de documento no tiene el formato correcto para el tipo seleccionado.',
            'numero_documento.unique' => 'Este número de documento ya está registrado.',
            'correo.email' => 'Ingrese un correo válido.',
            'telefono.regex' => 'El teléfono debe tener 9 dígitos numéricos y empezar con 9.',
        ];
    }
}
