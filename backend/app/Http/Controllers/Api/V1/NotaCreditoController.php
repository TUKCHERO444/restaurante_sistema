<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\NotaCreditoFormRequest;
use App\Models\NotaCredito;
use App\Models\Pedido;
use App\Models\SerieDocumento;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Notas de crédito.
 *
 * Serie y correlativo se generan en el servidor desde la serie activa del
 * tipo de comprobante original. El cliente sólo envía pedido y motivo.
 * Ver docs/CONTRATO_API_FRONTEND.md.
 */
class NotaCreditoController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(NotaCredito::with('pedido')->paginate(15));
    }

    /**
     * Crea una nota de crédito para un pedido con comprobante electrónico.
     *
     * Payload esperado: { pedido_id, codigo_motivo, descripcion_motivo }.
     */
    public function store(NotaCreditoFormRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $pedido = Pedido::findOrFail($datos['pedido_id']);

        if (! $pedido->serie || ! $pedido->correlativo) {
            return response()->json([
                'message' => 'El pedido no tiene comprobante electrónico.',
            ], 422);
        }

        $tipoNota = $pedido->tipo_comprobante === 'factura'
            ? 'nota_credito_factura'
            : 'nota_credito_boleta';

        $serieDoc = SerieDocumento::where('tipo_documento', $tipoNota)
            ->where('activo', true)
            ->first();

        if (! $serieDoc) {
            return response()->json([
                'message' => 'No hay una serie activa para notas de crédito.',
            ], 422);
        }

        $nota = DB::transaction(function () use ($datos, $pedido, $serieDoc, $request) {
            return NotaCredito::create([
                'pedido_id' => $pedido->id,
                'serie' => $serieDoc->serie,
                'correlativo' => SerieDocumento::siguiente($serieDoc->serie),
                'tipo_documento' => 'nota_credito',
                'codigo_motivo' => $datos['codigo_motivo'],
                'descripcion_motivo' => $datos['descripcion_motivo'],
                'subtotal' => $pedido->subtotal,
                'igv' => $pedido->igv,
                'total' => $pedido->total,
                'usuario_id' => $request->user()->id,
            ]);
        });

        return response()->json($nota->load(['pedido', 'usuario']), 201);
    }

    public function show(NotaCredito $nota): JsonResponse
    {
        return response()->json($nota->load(['pedido', 'usuario']));
    }

    public function update(Request $request, NotaCredito $nota): JsonResponse
    {
        $datos = $request->validate($this->reglas(true));
        $nota->update($datos);

        return response()->json($nota);
    }

    public function destroy(NotaCredito $nota): JsonResponse
    {
        if ($nota->estado_sunat !== 'PENDIENTE') {
            return response()->json([
                'message' => 'No se puede eliminar una nota de crédito enviada.',
            ], 422);
        }

        $nota->delete();

        return response()->json(null, 204);
    }

    /** Reglas del CRUD genérico (serie/correlativo/usuario los pone el servidor). */
    protected function reglas(bool $parcial = false): array
    {
        $opcional = $parcial ? 'sometimes|' : '';

        return [
            'pedido_id' => "{$opcional}exists:pedidos,id",
            'codigo_motivo' => "{$opcional}string|size:2",
            'descripcion_motivo' => "{$opcional}string|max:255",
            'subtotal' => "{$opcional}nullable|numeric|min:0",
            'igv' => "{$opcional}nullable|numeric|min:0",
            'total' => "{$opcional}nullable|numeric|min:0",
        ];
    }
}
