<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Cambio en una línea de pedido (creada, editada, eliminada, prioridad o
 * transición de cocina). Se emite a cocina, al POS de la mesa y al mapa de
 * mesas para que refresquen sin esperar al polling.
 */
class LineaPedidoActualizada implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $pedidoId,
        public ?int $detalleId,
        public ?string $estadoAnterior,
        public ?string $estadoNuevo,
        public string $accion = 'actualizada',
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('cocina'),
            new PrivateChannel('pedido.'.$this->pedidoId),
            new PrivateChannel('pos'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'linea.actualizada';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'pedido_id' => $this->pedidoId,
            'detalle_id' => $this->detalleId,
            'estado_anterior' => $this->estadoAnterior,
            'estado_nuevo' => $this->estadoNuevo,
            'accion' => $this->accion,
            'servidor_en' => now()->toIso8601String(),
        ];
    }
}
