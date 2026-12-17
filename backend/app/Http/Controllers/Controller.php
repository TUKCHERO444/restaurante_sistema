<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

abstract class Controller
{
    /**
     * Respuesta 422 cuando un pedido tiene líneas sin entregar.
     */
    protected function respuestaCobroBloqueado(Collection $detalles): JsonResponse
    {
        $cantidad = $detalles->count();

        return response()->json([
            'message' => "No se puede cobrar: quedan {$cantidad} platos sin entregar.",
            'detalles_pendientes' => $detalles->values(),
        ], 422);
    }
}
