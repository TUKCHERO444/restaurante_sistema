<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductoFormRequest;
use App\Models\Producto;
use App\Services\Cloudinary\CloudinaryImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Productos de inventario (insumos).
 *
 * La imagen se recibe como archivo (`multipart/form-data`) y se sube a
 * Cloudinary. El campo `imagen` guarda la secure URL devuelta por el servicio.
 * Las reglas compartidas viven en ProductoFormRequest.
 */
class ProductoController extends Controller
{
    public function __construct(private CloudinaryImageService $cloudinary) {}

    public function index(): JsonResponse
    {
        return response()->json(Producto::with('categoria')->orderBy('nombre')->paginate(15));
    }

    public function store(ProductoFormRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $datos['vendible'] = false;
        $datos['activo'] = $request->boolean('activo', true);
        $datos['recomendado_chef'] = false;
        $datos['nuevo'] = false;

        if ($request->hasFile('imagen')) {
            $datos['imagen'] = $this->cloudinary->subir($request->file('imagen'), 'restaurante_productos');
        }

        $producto = Producto::create($datos);

        return response()->json($producto->load('categoria'), 201);
    }

    public function show(Producto $producto): JsonResponse
    {
        return response()->json($producto->load('categoria'));
    }

    public function update(ProductoFormRequest $request, Producto $producto): JsonResponse
    {
        $datos = $request->validated();
        $datos['vendible'] = false;

        if ($request->has('activo')) {
            $datos['activo'] = $request->boolean('activo');
        }

        if ($request->hasFile('imagen')) {
            if ($producto->imagen) {
                $this->cloudinary->eliminar($producto->imagen);
            }

            $datos['imagen'] = $this->cloudinary->subir($request->file('imagen'), 'restaurante_productos');
        }

        $producto->update($datos);

        return response()->json($producto->load('categoria'));
    }

    public function destroy(Producto $producto): JsonResponse
    {
        if ($producto->detalles()->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar: el producto tiene pedidos asociados.',
            ], 422);
        }

        if ($producto->movimientos()->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar: el producto tiene movimientos de inventario.',
            ], 422);
        }

        if ($producto->imagen) {
            $this->cloudinary->eliminar($producto->imagen);
        }

        $producto->delete();

        return response()->json(null, 204);
    }

    /** Alterna la visibilidad del insumo. */
    public function toggle(Producto $producto): JsonResponse
    {
        $producto->update(['activo' => ! $producto->activo]);

        return response()->json($producto);
    }

    /** Ajuste manual de stock con registro en el kardex. */
    public function adjust(Request $request, Producto $producto): JsonResponse
    {
        $datos = $request->validate([
            'tipo' => 'required|in:entrada,salida',
            'cantidad' => 'required|integer|min:1',
            'nota' => 'nullable|string|max:255',
        ]);

        $cantidad = $datos['tipo'] === 'salida' ? -$datos['cantidad'] : $datos['cantidad'];
        $stockAnterior = (int) ($producto->stock ?? 0);
        $stockNuevo = $stockAnterior + $cantidad;

        if ($stockNuevo < 0) {
            return response()->json([
                'message' => 'Stock insuficiente para la salida.',
            ], 422);
        }

        $producto->update(['stock' => $stockNuevo]);

        $producto->movimientos()->create([
            'usuario_id' => $request->user()->id,
            'tipo' => $datos['tipo'] === 'entrada' ? 'compra' : 'venta',
            'cantidad' => $cantidad,
            'stock_anterior' => $stockAnterior,
            'stock_nuevo' => $stockNuevo,
            'nota' => $datos['nota'] ?? null,
        ]);

        return response()->json($producto->fresh());
    }
}
