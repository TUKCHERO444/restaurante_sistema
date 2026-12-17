<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\PlatoFormRequest;
use App\Models\Plato;
use App\Services\Cloudinary\CloudinaryImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Platos que se venden en el restaurante. */
class PlatoController extends Controller
{
    public function __construct(private CloudinaryImageService $cloudinary) {}

    public function index(): JsonResponse
    {
        return response()->json(
            Plato::with('categoria')->orderBy('nombre')->paginate(15),
        );
    }

    public function store(PlatoFormRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $datos['activo'] = $request->boolean('activo', true);

        if ($request->hasFile('imagen')) {
            $datos['imagen'] = $this->cloudinary->subir($request->file('imagen'), 'restaurante_platos');
        }

        $plato = Plato::create($datos);

        return response()->json($plato->load('categoria'), 201);
    }

    public function show(Plato $plato): JsonResponse
    {
        return response()->json($plato->load(['categoria', 'ingredientes']));
    }

    public function update(PlatoFormRequest $request, Plato $plato): JsonResponse
    {
        $datos = $request->validated();

        if ($request->has('activo')) {
            $datos['activo'] = $request->boolean('activo');
        }

        if ($request->hasFile('imagen')) {
            if ($plato->imagen) {
                $this->cloudinary->eliminar($plato->imagen);
            }

            $datos['imagen'] = $this->cloudinary->subir($request->file('imagen'), 'restaurante_platos');
        }

        $plato->update($datos);

        return response()->json($plato->load('categoria'));
    }

    public function destroy(Plato $plato): JsonResponse
    {
        if ($plato->detalles()->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar: el plato tiene pedidos asociados.',
            ], 422);
        }

        if ($plato->imagen) {
            $this->cloudinary->eliminar($plato->imagen);
        }

        $plato->delete();

        return response()->json(null, 204);
    }

    /** Alterna la disponibilidad del plato en el POS. */
    public function toggle(Plato $plato): JsonResponse
    {
        $plato->update(['activo' => ! $plato->activo]);

        return response()->json($plato);
    }

    /** Sincroniza los insumos de la receta del plato. */
    public function syncIngredientes(Request $request, Plato $plato): JsonResponse
    {
        $datos = $request->validate([
            'ingredientes' => 'nullable|array',
            'ingredientes.*.id' => 'exists:productos,id',
            'ingredientes.*.cantidad' => 'numeric|min:0.01',
        ]);

        $sync = [];
        foreach ($datos['ingredientes'] ?? [] as $ingrediente) {
            $sync[$ingrediente['id']] = ['cantidad' => $ingrediente['cantidad']];
        }

        $plato->ingredientes()->sync($sync);

        return response()->json($plato->load('ingredientes'));
    }
}
