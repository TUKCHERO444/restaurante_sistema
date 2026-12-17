<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restringe una ruta a los roles indicados.
 *
 * Uso: Route::middleware('rol:cocina,administrador')
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $usuario = $request->user();

        if (! $usuario || ! in_array($usuario->rol, $roles, true)) {
            return response()->json([
                'message' => 'No tiene permiso para realizar esta acción.',
            ], 403);
        }

        return $next($request);
    }
}
