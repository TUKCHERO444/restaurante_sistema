<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CategoriaFormRequest;
use App\Models\Categoria;
use App\Services\Cloudinary\CloudinaryImageService;
use Illuminate\Http\JsonResponse;

/**
 * Categorías del catálogo.
 *
 * La imagen se recibe como archivo (`multipart/form-data`) y se sube a
 * Cloudinary. El campo `imagen` guarda la secure URL devuelta por el servicio.
 * Las reglas compartidas viven en CategoriaFormRequest.
 */
class CategoriaController extends Controller
{
    public function __construct(private CloudinaryImageService $cloudinary) {}

    public function index(): JsonResponse
    {
        return response()->json(Categoria::orderBy('nombre')->paginate(15));
    }

    public function store(CategoriaFormRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $datos['activo'] = $request->boolean('activo', true);

        if ($request->hasFile('imagen')) {
            $datos['imagen'] = $this->cloudinary->subir($request->file('imagen'), 'restaurante_categorias');
        }

        $categoria = Categoria::create($datos);

        return response()->json($categoria, 201);
    }

    public function show(Categoria $categoria): JsonResponse
    {
        return response()->json($categoria->load(['productos', 'platos']));
    }

    public function update(CategoriaFormRequest $request, Categoria $categoria): JsonResponse
    {
        $datos = $request->validated();

        if ($request->has('activo')) {
            $datos['activo'] = $request->boolean('activo');
        }

        if ($request->hasFile('imagen')) {
            if ($categoria->imagen) {
                $this->cloudinary->eliminar($categoria->imagen);
            }
            $datos['imagen'] = $this->cloudinary->subir($request->file('imagen'), 'restaurante_categorias');
        }

        $categoria->update($datos);

        return response()->json($categoria);
    }

    public function destroy(Categoria $categoria): JsonResponse
    {
        if ($categoria->productos()->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar: la categoría tiene productos asociados.',
            ], 422);
        }

        if ($categoria->platos()->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar: la categoría tiene platos asociados.',
            ], 422);
        }

        if ($categoria->imagen) {
            $this->cloudinary->eliminar($categoria->imagen);
        }

        $categoria->delete();

        return response()->json(null, 204);
    }
}
