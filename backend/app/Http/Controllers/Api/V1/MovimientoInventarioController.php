<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\MovimientoInventarioFormRequest;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kardex de inventario.
 *
 * El usuario, el stock anterior y el stock nuevo se calculan en el servidor
 * dentro de una transacción. El cliente sólo envía producto, tipo, cantidad
 * y nota. Ver docs/CONTRATO_API_FRONTEND.md.
 */
class MovimientoInventarioController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(MovimientoInventario::with(['producto', 'usuario'])->paginate(15));
    }

    /**
     * Registra un movimiento y actualiza el stock del producto.
     *
     * Payload esperado: { producto_id, tipo, cantidad, nota? }.
     */
    public function store(MovimientoInventarioFormRequest $request): JsonResponse
    {
        $datos = $request->validated();

        $movimiento = DB::transaction(function () use ($datos, $request) {
            $producto = Producto::lockForUpdate()->findOrFail($datos['producto_id']);

            $stockAnterior = (int) ($producto->stock ?? 0);
            $stockNuevo = $stockAnterior + (int) $datos['cantidad'];

            if ($stockNuevo < 0) {
                throw ValidationException::withMessages([
                    'cantidad' => 'Stock insuficiente para realizar el movimiento.',
                ]);
            }

            $producto->update(['stock' => $stockNuevo]);

            return MovimientoInventario::create([
                'producto_id' => $producto->id,
                'usuario_id' => $request->user()->id,
                'tipo' => $datos['tipo'],
                'cantidad' => $datos['cantidad'],
                'stock_anterior' => $stockAnterior,
                'stock_nuevo' => $stockNuevo,
                'nota' => $datos['nota'] ?? null,
            ]);
        });

        return response()->json($movimiento->load(['producto', 'usuario']), 201);
    }

    public function show(MovimientoInventario $movimiento): JsonResponse
    {
        return response()->json($movimiento->load(['producto', 'usuario']));
    }

    public function update(Request $request, MovimientoInventario $movimiento): JsonResponse
    {
        $datos = $request->validate($this->reglas(true));
        $movimiento->update($datos);

        return response()->json($movimiento);
    }

    public function destroy(MovimientoInventario $movimiento): JsonResponse
    {
        $movimiento->delete();

        return response()->json(null, 204);
    }

    /** Reglas del CRUD genérico (sin campos derivados del usuario). */
    protected function reglas(bool $parcial = false): array
    {
        $opcional = $parcial ? 'sometimes|' : '';

        return [
            'producto_id' => "{$opcional}exists:productos,id",
            'tipo' => "{$opcional}in:venta,compra,ajuste",
            'cantidad' => "{$opcional}integer",
            'stock_anterior' => "{$opcional}nullable|integer",
            'stock_nuevo' => "{$opcional}nullable|integer",
            'nota' => "{$opcional}nullable|string|max:255",
        ];
    }
}
