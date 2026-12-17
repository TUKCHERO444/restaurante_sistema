import { ChefHat } from 'lucide-react';
import type { Plato } from '@/types';
import { cn } from '@/lib/utils';
import { formatSoles } from '@/lib/money';

interface PlatoCardProps {
  plato: Plato;
  onAgregar: (plato: Plato) => void;
}

/**
 * Tarjeta de plato en el grid del POS.
 * Muestra imagen o icono, precio de venta y nombre.
 */
export function PlatoCard({ plato, onAgregar }: PlatoCardProps) {
  return (
    <button
      type="button"
      onClick={() => onAgregar(plato)}
      aria-label={`Agregar ${plato.nombre} al pedido`}
      className={cn(
        'group relative flex flex-col overflow-hidden rounded-lg border border-border bg-card text-left transition-shadow',
        'hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
      )}
    >
      {/* Imagen o icono */}
      <div className="relative flex h-24 items-center justify-center bg-muted">
        {plato.imagen ? (
          <img
            src={plato.imagen}
            alt={plato.nombre}
            className="size-full object-cover"
            loading="lazy"
          />
        ) : (
          <ChefHat className="size-8 text-muted-foreground" aria-hidden />
        )}

        {/* Badge precio */}
        <span className="absolute right-2 top-2 rounded-md bg-primary px-2 py-0.5 text-xs font-semibold text-primary-foreground">
          {formatSoles(plato.precio_venta)}
        </span>

        {/* Overlay hover */}
        <div className="absolute inset-0 flex items-center justify-center bg-black/0 opacity-0 transition-all group-hover:bg-black/40 group-hover:opacity-100">
          <span className="rounded-md bg-primary px-3 py-1.5 text-xs font-semibold text-primary-foreground">
            Agregar
          </span>
        </div>
      </div>

      {/* Nombre */}
      <div className="p-2">
        <p className="truncate text-xs font-medium text-card-foreground">
          {plato.nombre}
        </p>
        {plato.categoria && (
          <p className="truncate text-[10px] text-muted-foreground">
            {plato.categoria.nombre}
          </p>
        )}
      </div>
    </button>
  );
}
