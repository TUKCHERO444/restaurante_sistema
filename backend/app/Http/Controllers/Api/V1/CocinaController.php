<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\LineaPedidoActualizada;
use App\Http\Controllers\Controller;
use App\Http\Requests\PrioridadRequest;
use App\Http\Resources\LineaCocinaResource;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Services\Cocina\ColaCocinaService;
use App\Services\Cocina\LineaEstadoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pantalla de cocina (KDS).
 *
 * Cocina sólo inicia líneas y las marca preparadas; la entrega en mesa se
 * confirma desde el POS. Toda la lógica de transición vive en el servicio.
 */
class CocinaController extends Controller
{
    public function __construct(
        private readonly LineaEstadoService $lineaEstado,
        private readonly ColaCocinaService $cola,
    ) {}

    public function cola(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'origen' => 'nullable|in:mesa,delivery,mostrador',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $pagina = (int) ($datos['page'] ?? 1);
        $cantidad = (int) ($datos['per_page'] ?? ColaCocinaService::CANTIDAD_POR_PAGINA);

        return response()->json($this->cola->colaPaginada($datos['origen'] ?? null, $pagina, $cantidad));
    }

    public function iniciarLinea(Request $request, PedidoDetalle $detalle): JsonResponse
    {
        $detalle = $this->lineaEstado->iniciar($detalle, $request->user());

        return $this->respuestaLinea($detalle);
    }

    public function marcarPreparado(Request $request, PedidoDetalle $detalle): JsonResponse
    {
        $detalle = $this->lineaEstado->marcarPreparado($detalle, $request->user());

        return $this->respuestaLinea($detalle);
    }

    public function iniciarPedido(Request $request, Pedido $pedido): JsonResponse
    {
        $resultado = $this->lineaEstado->transicionarPedido($pedido, 'iniciar', $request->user());

        return response()->json([
            ...$resultado,
            'resumen' => $this->cola->resumen(),
        ]);
    }

    public function marcarPreparadoPedido(Request $request, Pedido $pedido): JsonResponse
    {
        $resultado = $this->lineaEstado->transicionarPedido($pedido, 'preparado', $request->user());

        return response()->json([
            ...$resultado,
            'resumen' => $this->cola->resumen(),
        ]);
    }

    public function prioridad(PrioridadRequest $request, PedidoDetalle $detalle): JsonResponse
    {
        $detalle->update(['prioridad' => $request->validated('prioridad')]);

        LineaPedidoActualizada::dispatch(
            $detalle->pedido_id,
            $detalle->id,
            $detalle->estado,
            $detalle->estado,
            'prioridad',
        );

        return response()->json(
            new LineaCocinaResource($detalle->fresh('plato:id,nombre')),
        );
    }

    private function respuestaLinea(PedidoDetalle $detalle): JsonResponse
    {
        return response()->json([
            'detalle' => new LineaCocinaResource($detalle),
            'resumen' => $this->cola->resumen(),
        ]);
    }
}
