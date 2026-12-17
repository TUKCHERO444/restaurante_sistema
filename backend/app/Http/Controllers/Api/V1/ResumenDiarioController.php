<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResumenDiarioFormRequest;
use App\Models\Pedido;
use App\Models\ResumenDiario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Resúmenes diarios (RC) de boletas.
 *
 * Correlativo, identificador y fecha de generación se calculan en el
 * servidor. El cliente sólo envía la fecha de referencia.
 * Ver docs/CONTRATO_API_FRONTEND.md.
 */
class ResumenDiarioController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(ResumenDiario::paginate(15));
    }

    /**
     * Genera el resumen diario de las boletas completadas de una fecha.
     *
     * Payload esperado: { fecha_referencia }.
     */
    public function store(ResumenDiarioFormRequest $request): JsonResponse
    {
        $fechaReferencia = $request->validated('fecha_referencia');

        $boletas = Pedido::where('tipo_comprobante', 'boleta')
            ->where('estado', 'completada')
            ->whereDate('creado_en', $fechaReferencia)
            ->get();

        if ($boletas->isEmpty()) {
            return response()->json([
                'message' => 'No hay boletas para la fecha seleccionada.',
            ], 422);
        }

        $existe = ResumenDiario::whereDate('fecha_referencia', $fechaReferencia)->exists();

        if ($existe) {
            return response()->json([
                'message' => 'Ya existe un resumen diario para esta fecha.',
            ], 422);
        }

        $resumen = DB::transaction(function () use ($fechaReferencia, $boletas, $request) {
            $ultimoCorrelativo = ResumenDiario::whereDate('fecha_referencia', $fechaReferencia)
                ->max('correlativo') ?? 0;
            $correlativo = $ultimoCorrelativo + 1;

            return ResumenDiario::create([
                'fecha_referencia' => $fechaReferencia,
                'fecha_generacion' => now()->toDateString(),
                'correlativo' => $correlativo,
                'identificador' => 'RC-'.date('Ymd', strtotime($fechaReferencia)).'-'.$correlativo,
                'total_documentos' => $boletas->count(),
                'monto_total' => $boletas->sum('total'),
                'estado_sunat' => 'PENDIENTE',
                'usuario_id' => $request->user()->id,
            ]);
        });

        return response()->json($resumen->load('usuario'), 201);
    }

    public function show(ResumenDiario $resumen): JsonResponse
    {
        return response()->json($resumen->load('usuario'));
    }

    public function update(Request $request, ResumenDiario $resumen): JsonResponse
    {
        $datos = $request->validate($this->reglas(true));
        $resumen->update($datos);

        return response()->json($resumen);
    }

    public function destroy(ResumenDiario $resumen): JsonResponse
    {
        if ($resumen->estado_sunat !== 'PENDIENTE') {
            return response()->json([
                'message' => 'No se puede eliminar un resumen enviado.',
            ], 422);
        }

        $resumen->delete();

        return response()->json(null, 204);
    }

    /** Reglas del CRUD genérico (campos calculados los pone el servidor). */
    protected function reglas(bool $parcial = false): array
    {
        $opcional = $parcial ? 'sometimes|' : '';

        return [
            'fecha_referencia' => "{$opcional}date",
            'fecha_generacion' => "{$opcional}date",
            'correlativo' => "{$opcional}integer|min:1",
            'identificador' => "{$opcional}string|max:30",
        ];
    }
}
