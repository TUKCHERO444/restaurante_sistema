<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Cambio a nivel de pedido (creado, movido de mesa, cobrado o eliminado).
 * Permite que el KDS retire comandas y que el mapa de mesas actualice la
 * ocupación en tiempo real.
 */
class PedidoActualizado implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $pedidoId,
        public string $accion,
        public ?int $mesaId = null,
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
        return 'pedido.actualizado';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'pedido_id' => $this->pedidoId,
            'mesa_id' => $this->mesaId,
            'accion' => $this->accion,
            'servidor_en' => now()->toIso8601String(),
        ];
    }
}
