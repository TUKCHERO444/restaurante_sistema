<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Línea de pedido para el KDS. Nunca expone precios, costos ni stock.
 */
class LineaCocinaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'plato' => $this->plato ? [
                'id' => $this->plato->id,
                'nombre' => $this->plato->nombre,
            ] : null,
            'cantidad' => $this->cantidad,
            'nota' => $this->nota,
            'estado' => $this->estado,
            'prioridad' => $this->prioridad,
            'enviado_en' => $this->enviado_en?->toIso8601String(),
            'inicio_en' => $this->inicio_en?->toIso8601String(),
            'preparado_en' => $this->preparado_en?->toIso8601String(),
            'servido_en' => $this->servido_en?->toIso8601String(),
        ];
    }
}
