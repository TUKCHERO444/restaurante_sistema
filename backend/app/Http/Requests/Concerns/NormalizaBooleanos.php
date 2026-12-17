<?php

namespace App\Http\Requests\Concerns;

/**
 * Normaliza los booleanos que llegan como texto desde FormData.
 *
 * `FormData.append('activo', String(true))` envía la cadena "true", que la
 * regla `boolean` de Laravel no acepta (solo true/false reales, 1, 0, "1",
 * "0"). Este trait convierte "true"/"false" antes de validar.
 */
trait NormalizaBooleanos
{
    protected function normalizarBooleanos(array $campos): void
    {
        $normalizados = [];

        foreach ($campos as $campo) {
            $valor = $this->input($campo);

            if ($valor === 'true' || $valor === 'false') {
                $normalizados[$campo] = $valor === 'true';
            }
        }

        if ($normalizados !== []) {
            $this->merge($normalizados);
        }
    }
}
