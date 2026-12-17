<?php

namespace App\Services\Cocina;

use App\Events\LineaPedidoActualizada;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Usuario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Máquina de estados de una línea de pedido.
 *
 * El cliente sólo envía la acción; el servidor deriva el estado, las fechas
 * y el usuario. Toda transición es atómica, idempotente y auditada.
 */
class LineaEstadoService
{
    public const ACCIONES = [
        'iniciar' => [
            'desde' => ['pendiente', 'en_cocina'],
            'hacia' => 'en_cocina',
            'roles' => ['cocina', 'administrador'],
        ],
        'preparado' => [
            'desde' => ['en_cocina', 'preparado'],
            'hacia' => 'preparado',
            'roles' => ['cocina', 'administrador'],
        ],
        'entregar' => [
            'desde' => ['preparado', 'servido'],
            'hacia' => 'servido',
            'roles' => ['mozo', 'administrador'],
        ],
    ];

    public function iniciar(PedidoDetalle $detalle, Usuario $usuario, string $origen = 'kds'): PedidoDetalle
    {
        return $this->transicionar($detalle, 'iniciar', $usuario, $origen);
    }

    public function marcarPreparado(PedidoDetalle $detalle, Usuario $usuario, string $origen = 'kds'): PedidoDetalle
    {
        return $this->transicionar($detalle, 'preparado', $usuario, $origen);
    }

    public function entregar(PedidoDetalle $detalle, Usuario $usuario, string $origen = 'pos'): PedidoDetalle
    {
        return $this->transicionar($detalle, 'entregar', $usuario, $origen);
    }

    public function transicionar(
        PedidoDetalle $detalle,
        string $accion,
        Usuario $usuario,
        string $origen = 'kds',
        ?string $motivo = null,
    ): PedidoDetalle {
        $regla = self::ACCIONES[$accion] ?? null;

        if (! $regla) {
            throw new \InvalidArgumentException("Acción de cocina desconocida: {$accion}");
        }

        return DB::transaction(function () use ($detalle, $accion, $regla, $usuario, $origen, $motivo): PedidoDetalle {
            $linea = PedidoDetalle::with('plato:id,nombre')
                ->whereKey($detalle->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($usuario->rol, $regla['roles'], true)) {
                abort(403, 'No tiene permiso para realizar esta acción.');
            }

            if (! in_array($linea->estado, $regla['desde'], true)) {
                abort(422, $this->mensajeTransicionInvalida($accion, $linea->estado));
            }

            // Idempotencia: repetir la misma acción no duplica eventos.
            if ($linea->estado === $regla['hacia']) {
                return $linea;
            }

            $anterior = $linea->estado;
            $cambios = ['estado' => $regla['hacia']];

            switch ($regla['hacia']) {
                case 'en_cocina':
                    $cambios['inicio_en'] = $linea->inicio_en ?? now();
                    break;
                case 'preparado':
                    $cambios['preparado_en'] = $linea->preparado_en ?? now();
                    $cambios['preparado_por_id'] = $linea->preparado_por_id ?? $usuario->id;
                    break;
                case 'servido':
                    $cambios['servido_en'] = $linea->servido_en ?? now();
                    $cambios['servido_por_id'] = $linea->servido_por_id ?? $usuario->id;
                    break;
            }

            $linea->update($cambios);

            $linea->eventos()->create([
                'estado_anterior' => $anterior,
                'estado_nuevo' => $regla['hacia'],
                'usuario_id' => $usuario->id,
                'origen' => $origen,
                'motivo' => $motivo,
            ]);

            LineaPedidoActualizada::dispatch(
                $linea->pedido_id,
                $linea->id,
                $anterior,
                $regla['hacia'],
                'estado',
            );

            return $linea->fresh(['plato:id,nombre']);
        });
    }

    /**
     * Aplica una acción a todas las líneas elegibles de un pedido.
     *
     * Las líneas en estado destino o no elegibles se omiten sin romper el lote.
     *
     * @return array{actualizados: int, omitidos: int}
     */
    public function transicionarPedido(
        Pedido $pedido,
        string $accion,
        Usuario $usuario,
        string $origen = 'kds',
    ): array {
        $actualizados = 0;
        $omitidos = 0;

        foreach ($pedido->detalles()->get() as $linea) {
            try {
                $antes = $linea->estado;
                $despues = $this->transicionar($linea, $accion, $usuario, $origen);

                if ($antes !== $despues->estado) {
                    $actualizados++;
                } else {
                    $omitidos++;
                }
            } catch (HttpExceptionInterface) {
                $omitidos++;
            }
        }

        return [
            'actualizados' => $actualizados,
            'omitidos' => $omitidos,
        ];
    }

    /**
     * Líneas del pedido que todavía no fueron entregadas.
     */
    public function detallesSinServir(Pedido $pedido): Collection
    {
        return $pedido->detalles()
            ->with('plato:id,nombre')
            ->where('estado', '!=', 'servido')
            ->get()
            ->map(fn (PedidoDetalle $linea) => [
                'linea_id' => $linea->id,
                'plato' => $linea->plato?->nombre,
                'cantidad' => $linea->cantidad,
                'estado' => $linea->estado,
            ]);
    }

    public function puedeCobrarse(Pedido $pedido): bool
    {
        return ! $pedido->detalles()->where('estado', '!=', 'servido')->exists();
    }

    protected function mensajeTransicionInvalida(string $accion, string $estado): string
    {
        if ($estado === 'servido') {
            return 'La línea ya fue entregada.';
        }

        return match ($accion) {
            'iniciar' => 'El plato ya está preparado.',
            'preparado' => 'Primero debe iniciarse la preparación.',
            'entregar' => 'El plato aún no está preparado.',
            default => 'Transición de estado no permitida.',
        };
    }
}
