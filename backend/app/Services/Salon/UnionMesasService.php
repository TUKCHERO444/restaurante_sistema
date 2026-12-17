<?php

namespace App\Services\Salon;

use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Usuario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gestiona la unión de mesas.
 *
 * Una unión tiene una mesa principal (`mesa_principal_id = null`) y una o más
 * mesas secundarias que apuntan a ella. El pedido abierto vive siempre en la
 * mesa principal, por lo que la comanda y la cuenta son únicas por grupo.
 */
class UnionMesasService
{
    public function resolverPrincipal(Mesa $mesa): Mesa
    {
        $actual = $mesa;
        $guard = 0;

        while ($actual->mesa_principal_id !== null && $guard++ < 5) {
            $siguiente = $actual->relationLoaded('principal')
                ? $actual->principal
                : $actual->principal()->first();

            if (! $siguiente || $siguiente->id === $actual->id) {
                break;
            }

            $actual = $siguiente;
        }

        return $actual;
    }

    /**
     * @return Collection<int, Mesa>
     */
    public function mesasDelGrupo(Mesa $mesa): Collection
    {
        $principal = $this->resolverPrincipal($mesa);
        $principal->loadMissing('unidas');

        return collect([$principal])
            ->merge($principal->unidas)
            ->values();
    }

    public function unir(Mesa $principal, array $mesaIds, Usuario $usuario): Mesa
    {
        return DB::transaction(function () use ($principal, $mesaIds, $usuario): Mesa {
            $principal = Mesa::whereKey($principal->id)->lockForUpdate()->firstOrFail();

            if ($principal->mesa_principal_id !== null) {
                throw ValidationException::withMessages([
                    'mesa_principal_id' => 'La mesa seleccionada ya está unida a otra mesa.',
                ]);
            }

            $ids = collect($mesaIds)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->reject(fn (int $id) => $id === $principal->id)
                ->values();

            if ($ids->isEmpty()) {
                throw ValidationException::withMessages([
                    'mesa_ids' => 'Debe seleccionar al menos una mesa adicional.',
                ]);
            }

            $mesas = Mesa::whereIn('id', $ids)->lockForUpdate()->get();

            if ($mesas->count() !== $ids->count()) {
                throw ValidationException::withMessages([
                    'mesa_ids' => 'Una o más mesas no existen.',
                ]);
            }

            if ($this->tieneReservaActiva($principal)) {
                throw ValidationException::withMessages([
                    'mesa_principal_id' => 'La mesa principal tiene una reserva activa.',
                ]);
            }

            foreach ($mesas as $mesa) {
                if ($mesa->mesa_principal_id !== null) {
                    throw ValidationException::withMessages([
                        'mesa_ids' => "La mesa {$mesa->nombre} ya pertenece a otro grupo.",
                    ]);
                }

                if ($mesa->unidas()->exists()) {
                    throw ValidationException::withMessages([
                        'mesa_ids' => "La mesa {$mesa->nombre} ya es principal de otro grupo.",
                    ]);
                }

                if ($mesa->area_id !== $principal->area_id) {
                    throw ValidationException::withMessages([
                        'mesa_ids' => 'Todas las mesas deben pertenecer a la misma área.',
                    ]);
                }

                if ($this->tienePedidoPendiente($mesa)) {
                    throw ValidationException::withMessages([
                        'mesa_ids' => "La mesa {$mesa->nombre} tiene un pedido abierto. Cobre o cancele esa cuenta antes de unirla.",
                    ]);
                }

                if ($this->tieneReservaActiva($mesa)) {
                    throw ValidationException::withMessages([
                        'mesa_ids' => "La mesa {$mesa->nombre} tiene una reserva activa.",
                    ]);
                }
            }

            $estadoGrupo = $this->tienePedidoPendiente($principal)
                ? 'ocupada'
                : $principal->estado;

            foreach ($mesas as $mesa) {
                $mesa->update([
                    'mesa_principal_id' => $principal->id,
                    'unida_en' => now(),
                    'unida_por_id' => $usuario->id,
                    'estado' => $estadoGrupo,
                ]);
            }

            $principal->update(['estado' => $estadoGrupo]);

            return $principal->fresh(['area', 'unidas']);
        });
    }

    public function separar(Mesa $mesa, Usuario $usuario): Mesa
    {
        return DB::transaction(function () use ($mesa): Mesa {
            $principal = $this->resolverPrincipal($mesa);
            $principal = Mesa::whereKey($principal->id)->lockForUpdate()->firstOrFail();

            $secundarias = Mesa::where('mesa_principal_id', $principal->id)
                ->lockForUpdate()
                ->get();

            foreach ($secundarias as $secundaria) {
                $secundaria->update([
                    'mesa_principal_id' => null,
                    'unida_en' => null,
                    'unida_por_id' => null,
                    'estado' => 'libre',
                ]);
            }

            $principal->update([
                'estado' => $this->tienePedidoPendiente($principal) ? 'ocupada' : 'libre',
            ]);

            return $principal->fresh(['area', 'unidas']);
        });
    }

    public function liberarGrupo(?Mesa $principal): void
    {
        if (! $principal) {
            return;
        }

        $ids = collect([$principal->id])
            ->merge($principal->unidas()->pluck('id'))
            ->unique()
            ->values();

        Mesa::whereIn('id', $ids)->update([
            'mesa_principal_id' => null,
            'unida_en' => null,
            'unida_por_id' => null,
            'estado' => 'libre',
        ]);
    }

    public function validarNoMovible(Pedido $pedido): void
    {
        $mesa = $pedido->mesa;

        if (! $mesa) {
            return;
        }

        if ($mesa->mesa_principal_id !== null || $mesa->unidas()->exists()) {
            throw ValidationException::withMessages([
                'mesa_id' => 'El pedido pertenece a un grupo de mesas. Separe las mesas antes de moverlo.',
            ]);
        }
    }

    private function tienePedidoPendiente(Mesa $mesa): bool
    {
        return $mesa->pedidos()->where('estado', 'pendiente')->exists();
    }

    private function tieneReservaActiva(Mesa $mesa): bool
    {
        return $mesa->reservas()
            ->whereIn('estado', ['pendiente', 'confirmada'])
            ->where('fecha_reserva', '>=', now())
            ->exists();
    }
}
