<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UnirMesasRequest;
use App\Models\Mesa;
use App\Services\Salon\UnionMesasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** CRUD base de mesas (incluye posición en el plano). */
class MesaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // Permite a los listados sin paginación de UI (p. ej. el diseñador de
        // salón) solicitar todos los registros mediante ?per_page=.
        $porPagina = max(1, min($request->integer('per_page', 15), 500));

        return response()->json(
            Mesa::with([
                'area',
                'principal:id,nombre',
                'unidas:id,nombre,mesa_principal_id,estado',
            ])->paginate($porPagina)
        );
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglas());

        return response()->json(Mesa::create($datos), 201);
    }

    public function show(Mesa $mesa): JsonResponse
    {
        return response()->json($mesa->load([
            'area',
            'pedidos',
            'principal:id,nombre',
            'unidas:id,nombre,mesa_principal_id,estado',
        ]));
    }

    public function update(Request $request, Mesa $mesa): JsonResponse
    {
        $datos = $request->validate($this->reglas(true));

        $cambiaArea = array_key_exists('area_id', $datos)
            && (int) $datos['area_id'] !== $mesa->area_id;

        if ($cambiaArea && ($mesa->mesa_principal_id !== null || $mesa->unidas()->exists())) {
            throw ValidationException::withMessages([
                'area_id' => 'No puede cambiar de área una mesa que pertenece a un grupo. Separe las mesas primero.',
            ]);
        }

        $mesa->update($datos);

        return response()->json($mesa->fresh(['area', 'principal', 'unidas']));
    }

    public function destroy(Mesa $mesa): JsonResponse
    {
        if ($mesa->pedidos()->where('estado', 'pendiente')->exists()) {
            throw ValidationException::withMessages([
                'mesa' => 'No puede eliminar una mesa con un pedido pendiente.',
            ]);
        }

        DB::transaction(function () use ($mesa): void {
            Mesa::where('mesa_principal_id', $mesa->id)->update([
                'mesa_principal_id' => null,
                'unida_en' => null,
                'unida_por_id' => null,
                'estado' => 'libre',
            ]);

            $mesa->delete();
        });

        return response()->json(null, 204);
    }

    public function unir(UnirMesasRequest $request, UnionMesasService $union): JsonResponse
    {
        $principal = Mesa::findOrFail($request->integer('mesa_principal_id'));
        $usuario = $request->user();

        $principal = $union->unir($principal, $request->input('mesa_ids', []), $usuario);

        return response()->json([
            'message' => 'Mesas unidas correctamente.',
            'mesa_principal' => $principal,
            'mesas_grupo' => $union->mesasDelGrupo($principal),
        ]);
    }

    public function separar(Request $request, Mesa $mesa, UnionMesasService $union): JsonResponse
    {
        $principal = $union->separar($mesa, $request->user());

        return response()->json([
            'message' => 'Mesas separadas correctamente.',
            'mesa_principal' => $principal,
            'mesas_grupo' => $union->mesasDelGrupo($principal),
        ]);
    }

    /**
     * Actualiza las posiciones de múltiples mesas en una sola petición.
     * Recibe: { posiciones: [{ id, x, y }, ...] }
     */
    public function updatePositions(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'posiciones' => 'required|array',
            'posiciones.*.id' => 'required|integer|exists:mesas,id',
            'posiciones.*.x' => 'required|integer',
            'posiciones.*.y' => 'required|integer',
        ]);

        foreach ($datos['posiciones'] as $pos) {
            Mesa::where('id', $pos['id'])->update([
                'pos_x' => $pos['x'],
                'pos_y' => $pos['y'],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Posiciones actualizadas correctamente',
        ]);
    }

    protected function reglas(bool $parcial = false): array
    {
        $opcional = $parcial ? 'sometimes|' : '';

        return [
            'area_id' => "{$opcional}required|exists:areas,id",
            'nombre' => "{$opcional}required|string|max:255",
            'asientos' => "{$opcional}nullable|integer|min:1",
            'estado' => "{$opcional}nullable|in:libre,ocupada,reservada",
            'pos_x' => "{$opcional}nullable|integer",
            'pos_y' => "{$opcional}nullable|integer",
        ];
    }
}
