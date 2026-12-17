<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CajaCierreFormRequest;
use App\Http\Requests\CajaFormRequest;
use App\Models\Caja;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Turnos de caja.
 *
 * Apertura y cierre aplican la misma lógica de negocio que el controlador
 * web: el usuario y las fechas se derivan del contexto autenticado, nunca
 * del payload del cliente. Ver docs/CONTRATO_API_FRONTEND.md.
 */
class CajaController extends Controller
{
    public function index(): JsonResponse
    {
        // La caja abierta (turno actual) debe aparecer primero para que la UI
        // pueda ofrecer su cierre sin quedar oculta por la paginación.
        return response()->json(
            Caja::with('usuario')
                ->orderByDesc('apertura_en')
                ->orderByDesc('id')
                ->paginate(15)
        );
    }

    /**
     * Abre un turno de caja para el usuario autenticado.
     *
     * Payload esperado: { monto_apertura, notas? }.
     */
    public function store(CajaFormRequest $request): JsonResponse
    {
        $usuarioId = $request->user()->id;

        // Integridad: no permitir doble apertura del mismo usuario.
        $cajaAbierta = Caja::where('usuario_id', $usuarioId)
            ->where('estado', 'abierta')
            ->exists();

        if ($cajaAbierta) {
            return response()->json([
                'message' => 'Ya tiene una caja abierta. Ciérrela antes de abrir otra.',
            ], 422);
        }

        $caja = Caja::create([
            'usuario_id' => $usuarioId,
            'apertura_en' => now(),
            'monto_apertura' => $request->validated('monto_apertura'),
            'estado' => 'abierta',
            'notas' => $request->validated('notas'),
        ]);

        return response()->json($caja->load('usuario'), 201);
    }

    public function show(Caja $caja): JsonResponse
    {
        return response()->json($caja->load(['usuario', 'pedidos', 'gastos']));
    }

    public function update(Request $request, Caja $caja): JsonResponse
    {
        // El dueño del turno no se reasigna desde la API.
        $datos = $request->validate($this->reglas(true));
        $caja->update($datos);

        return response()->json($caja);
    }

    public function destroy(Caja $caja): JsonResponse
    {
        $caja->delete();

        return response()->json(null, 204);
    }

    /**
     * Cierra el turno y calcula monto esperado y diferencia.
     *
     * Esperado = monto de apertura + ventas en efectivo - gastos.
     *
     * Payload esperado: { monto_cierre, notas? }.
     */
    public function cerrar(CajaCierreFormRequest $request, Caja $caja): JsonResponse
    {
        if ($caja->estado === 'cerrada') {
            return response()->json([
                'message' => 'La caja ya está cerrada.',
            ], 422);
        }

        $ventasEfectivo = (float) $caja->pedidos()
            ->where('estado', 'completada')
            ->where('metodo_pago', 'efectivo')
            ->sum('total');

        $gastos = (float) $caja->gastos()->sum('monto');

        $montoEsperado = round((float) $caja->monto_apertura + $ventasEfectivo - $gastos, 2);
        $montoCierre = (float) $request->validated('monto_cierre');

        $caja->update([
            'cierre_en' => now(),
            'monto_cierre' => $montoCierre,
            'monto_esperado' => $montoEsperado,
            'diferencia' => round($montoCierre - $montoEsperado, 2),
            'estado' => 'cerrada',
            'notas' => $request->validated('notas'),
        ]);

        return response()->json($caja->fresh(['usuario']));
    }

    /** Reglas del CRUD genérico (sin campos derivados del usuario). */
    protected function reglas(bool $parcial = false): array
    {
        $opcional = $parcial ? 'sometimes|' : '';

        return [
            'apertura_en' => "{$opcional}date",
            'cierre_en' => "{$opcional}nullable|date",
            'monto_apertura' => "{$opcional}numeric|min:0",
            'monto_cierre' => "{$opcional}nullable|numeric|min:0",
            'estado' => "{$opcional}nullable|in:abierta,cerrada",
            'notas' => "{$opcional}nullable|string",
        ];
    }
}
