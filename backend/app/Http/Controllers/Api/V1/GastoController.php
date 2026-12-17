<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\GastoFormRequest;
use App\Models\Caja;
use App\Models\Gasto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Gastos operativos.
 *
 * El usuario y la caja se derivan del contexto autenticado: el cliente sólo
 * envía concepto y monto. Ver docs/CONTRATO_API_FRONTEND.md.
 */
class GastoController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Gasto::with(['usuario', 'caja'])->paginate(15));
    }

    /**
     * Registra un gasto en la caja abierta del usuario autenticado.
     *
     * Payload esperado: { concepto, monto }.
     */
    public function store(GastoFormRequest $request): JsonResponse
    {
        $usuarioId = $request->user()->id;

        $cajaAbierta = Caja::where('usuario_id', $usuarioId)
            ->where('estado', 'abierta')
            ->first();

        if (! $cajaAbierta) {
            return response()->json([
                'message' => 'Debe tener una caja abierta para registrar gastos.',
            ], 422);
        }

        $gasto = Gasto::create([
            'concepto' => $request->validated('concepto'),
            'monto' => $request->validated('monto'),
            'usuario_id' => $usuarioId,
            'caja_id' => $cajaAbierta->id,
        ]);

        return response()->json($gasto->load(['usuario', 'caja']), 201);
    }

    public function show(Gasto $gasto): JsonResponse
    {
        return response()->json($gasto->load(['usuario', 'caja']));
    }

    public function update(Request $request, Gasto $gasto): JsonResponse
    {
        $datos = $request->validate($this->reglas(true));
        $gasto->update($datos);

        return response()->json($gasto);
    }

    public function destroy(Gasto $gasto): JsonResponse
    {
        $gasto->delete();

        return response()->json(null, 204);
    }

    /** Reglas del CRUD genérico (sin campos derivados del usuario). */
    protected function reglas(bool $parcial = false): array
    {
        $opcional = $parcial ? 'sometimes|' : '';

        return [
            'concepto' => "{$opcional}string|max:255",
            'monto' => "{$opcional}numeric|min:0",
            'caja_id' => "{$opcional}nullable|exists:cajas,id",
        ];
    }
}
