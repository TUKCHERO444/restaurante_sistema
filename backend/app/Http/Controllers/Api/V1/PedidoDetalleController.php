<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\LineaPedidoActualizada;
use App\Http\Controllers\Controller;
use App\Models\PedidoDetalle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** CRUD base de líneas de pedido (cola de cocina). */
class PedidoDetalleController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(PedidoDetalle::with(['pedido', 'plato'])->paginate(15));
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglas());
        $detalle = PedidoDetalle::create($datos);

        LineaPedidoActualizada::dispatch(
            $detalle->pedido_id,
            $detalle->id,
            null,
            $detalle->estado,
            'creada',
        );

        return response()->json($detalle, 201);
    }

    public function show(PedidoDetalle $detalle): JsonResponse
    {
        return response()->json($detalle->load(['pedido', 'plato']));
    }

    public function update(Request $request, PedidoDetalle $detalle): JsonResponse
    {
        $datos = $request->validate($this->reglas(true));
        $detalle->update($datos);

        LineaPedidoActualizada::dispatch(
            $detalle->pedido_id,
            $detalle->id,
            $detalle->estado,
            $detalle->estado,
            'actualizada',
        );

        return response()->json($detalle);
    }

    public function destroy(PedidoDetalle $detalle): JsonResponse
    {
        $pedidoId = $detalle->pedido_id;
        $detalleId = $detalle->id;
        $estadoAnterior = $detalle->estado;
        $detalle->delete();

        LineaPedidoActualizada::dispatch(
            $pedidoId,
            $detalleId,
            $estadoAnterior,
            null,
            'eliminada',
        );

        return response()->json(null, 204);
    }

    protected function reglas(bool $parcial = false): array
    {
        $opcional = $parcial ? 'sometimes|' : '';

        return [
            'pedido_id' => "{$opcional}required|exists:pedidos,id",
            'plato_id' => "{$opcional}required|exists:platos,id",
            'cantidad' => "{$opcional}nullable|integer|min:1",
            'precio' => "{$opcional}required|numeric|min:0",
            'nota' => "{$opcional}nullable|string|max:255",
        ];
    }
}
