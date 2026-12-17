<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** CRUD base de clientes. */
class ClienteController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Cliente::paginate(15));
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglas($request), $this->mensajes());

        return response()->json(Cliente::create($datos), 201);
    }

    public function show(Cliente $cliente): JsonResponse
    {
        return response()->json($cliente->load('pedidos'));
    }

    public function update(Request $request, Cliente $cliente): JsonResponse
    {
        $datos = $request->validate($this->reglas($request, $cliente), $this->mensajes());
        $cliente->update($datos);

        return response()->json($cliente);
    }

    public function destroy(Cliente $cliente): JsonResponse
    {
        $cliente->delete();

        return response()->json(null, 204);
    }

    protected function reglas(Request $request, ?Cliente $cliente = null): array
    {
        $tipo = $request->input('tipo_documento', $cliente?->tipo_documento);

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
            'direccion' => ['nullable', 'string', 'max:255'],
        ];

        if ($cliente) {
            $reglas = array_map(
                fn (array $regla) => array_merge(['sometimes'], $regla),
                $reglas,
            );
        }

        return $reglas;
    }

    protected function mensajes(): array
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
