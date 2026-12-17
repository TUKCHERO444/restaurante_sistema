import { cn } from '@/lib/utils';
import { formatSoles } from '@/lib/money';
import { Link2, Monitor, Clock } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import type { GrupoMesaInfo } from '@/types';

interface MesaPosCardProps {
  mesa: { id: number; nombre: string; pos_x: number; pos_y: number; area?: { nombre: string } };
  estado: 'libre' | 'ocupada' | 'reservada';
  total?: number | null;
  grupo?: GrupoMesaInfo | null;
  onClic: () => void;
  /**
   * `canvas`: posición absoluta según pos_x/pos_y (vista por área).
   * `grid`: tarjeta fija para la cuadrícula ordenada de la pestaña "Todas".
   */
  layout?: 'canvas' | 'grid';
}

const ESTADOS = {
  libre: {
    borde: 'border-success',
    fondo: 'bg-card',
    icono: 'text-success',
    badge: 'default' as const,
    badgeTexto: 'Libre',
    badgeVariant: 'success' as const,
  },
  ocupada: {
    borde: 'border-destructive',
    fondo: 'bg-card',
    icono: 'text-destructive',
    badge: 'CONSUMO',
    badgeVariant: 'destructive' as const,
  },
  reservada: {
    borde: 'border-warning',
    fondo: 'bg-card',
    icono: 'text-muted-foreground',
    badge: 'RESERVA',
    badgeVariant: 'warning' as const,
  },
};

/**
 * Tarjeta de mesa en el mapa POS.
 * Color de borde según estado: verde (libre), rojo (consumo), amarillo (reserva).
 */
export function MesaPosCard({
  mesa,
  estado,
  total,
  grupo,
  onClic,
  layout = 'canvas',
}: MesaPosCardProps) {
  const config = ESTADOS[estado];
  const enCuadricula = layout === 'grid';
  const enGrupo = Boolean(grupo && grupo.mesas.length > 1);

  return (
    <button
      type="button"
      onClick={onClic}
      aria-label={`Mesa ${mesa.nombre} — estado ${config.badge}${
        enGrupo ? ` — grupo ${grupo?.nombre}` : ''
      }`}
      className={cn(
        'flex cursor-pointer flex-col items-center justify-center rounded-lg border-2 p-2 text-center transition-shadow',
        !enCuadricula && 'absolute',
        'hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
        config.borde,
        config.fondo,
      )}
      style={
        enCuadricula
          ? { width: 110, height: 110 }
          : {
              left: mesa.pos_x,
              top: mesa.pos_y,
              width: 110,
              height: 110,
            }
      }
    >
      <Monitor className={cn('size-6', config.icono)} aria-hidden />
      <span className="mt-1 text-xs font-semibold text-card-foreground">
        {mesa.nombre}
      </span>
      <Badge variant={config.badgeVariant} className="mt-1 text-[10px]">
        {config.badge}
      </Badge>
      {enGrupo && (
        <Badge
          variant="info"
          className="mt-1 max-w-full truncate px-1.5 text-[9px]"
          title={grupo?.nombre}
        >
          <Link2 className="size-2.5" aria-hidden />
          {grupo?.es_principal ? `GRUPO ${grupo.mesas.length}` : 'UNIDA'}
        </Badge>
      )}
      {estado === 'ocupada' && total != null && (
        <span className="mt-0.5 text-[10px] font-medium text-muted-foreground">
          {formatSoles(total)}
        </span>
      )}
      {estado === 'reservada' && (
        <Clock className="mt-0.5 size-3 text-muted-foreground" aria-hidden />
      )}
    </button>
  );
}
