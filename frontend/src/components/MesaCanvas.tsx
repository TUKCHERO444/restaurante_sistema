import { useRef, useState, useCallback, useEffect } from 'react';
import { Link2 } from 'lucide-react';
import type { Mesa } from '../types';
import { cn } from '@/lib/utils';

interface MesaCanvasProps {
  mesas: Mesa[];
  onPositionChange: (id: number, x: number, y: number) => void;
  onSelectMesa: (mesa: Mesa) => void;
  selectedMesaId: number | null;
}

const MESA_SIZE = 80;
const GRID_SIZE = 20;
/** Altura del lienzo: 50% más que los 500px originales. */
const CANVAS_HEIGHT = 750;
/**
 * Huella máxima de una mesa (la del mapa POS, 110px). Se usa para acotar
 * las coordenadas de modo que la mesa completa quede visible tanto en el
 * diseñador como en el mapa del POS.
 */
const MESA_MAX_SIZE = 110;

/** Limita un valor al rango [min, max]. */
function clamp(value: number, min: number, max: number): number {
  return Math.min(Math.max(value, min), Math.max(min, max));
}

/**
 * Acota una posición a los límites visibles del lienzo.
 * Si todavía no se conoce el ancho, solo se acota verticalmente.
 */
function clampPosition(x: number, y: number, canvasWidth: number) {
  const maxX = canvasWidth > 0 ? canvasWidth - MESA_MAX_SIZE : Number.POSITIVE_INFINITY;
  return {
    x: clamp(x, 0, maxX),
    y: clamp(y, 0, CANVAS_HEIGHT - MESA_MAX_SIZE),
  };
}

/**
 * Lienzo del salón con mesas arrastrables.
 * Usa Pointer Events para soportar mouse y táctil.
 */
export function MesaCanvas({ mesas, onPositionChange, onSelectMesa, selectedMesaId }: MesaCanvasProps) {
  const canvasRef = useRef<HTMLDivElement>(null);
  const [canvasWidth, setCanvasWidth] = useState(0);
  const [dragging, setDragging] = useState<{ id: number; offsetX: number; offsetY: number } | null>(null);

  // Medir el ancho real del lienzo para acotar las mesas al redimensionar.
  useEffect(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;

    const actualizarAncho = () => setCanvasWidth(canvas.clientWidth);

    actualizarAncho();

    const observer = new ResizeObserver(actualizarAncho);
    observer.observe(canvas);

    return () => observer.disconnect();
  }, []);

  // Corregir posiciones antiguas o fuera de rango para que todas las mesas
  // vuelvan al área visible (y se guarden ya corregidas).
  useEffect(() => {
    if (canvasWidth <= 0) return;

    mesas.forEach((mesa) => {
      const { x, y } = clampPosition(mesa.pos_x, mesa.pos_y, canvasWidth);
      if (x !== mesa.pos_x || y !== mesa.pos_y) {
        onPositionChange(mesa.id, x, y);
      }
    });
  }, [canvasWidth, mesas, onPositionChange]);

  const handlePointerDown = useCallback(
    (e: React.PointerEvent, mesa: Mesa) => {
      e.preventDefault();
      const canvas = canvasRef.current;
      if (!canvas) return;

      const rect = canvas.getBoundingClientRect();
      const posicion = clampPosition(mesa.pos_x, mesa.pos_y, canvas.clientWidth);
      const offsetX = e.clientX - rect.left - posicion.x;
      const offsetY = e.clientY - rect.top - posicion.y;

      setDragging({ id: mesa.id, offsetX, offsetY });
      onSelectMesa(mesa);

      (e.target as HTMLElement).setPointerCapture(e.pointerId);
    },
    [onSelectMesa],
  );

  const handlePointerMove = useCallback(
    (e: React.PointerEvent) => {
      if (!dragging) return;
      const canvas = canvasRef.current;
      if (!canvas) return;

      const rect = canvas.getBoundingClientRect();
      const posicion = clampPosition(
        e.clientX - rect.left - dragging.offsetX,
        e.clientY - rect.top - dragging.offsetY,
        canvas.clientWidth,
      );

      onPositionChange(dragging.id, Math.round(posicion.x), Math.round(posicion.y));
    },
    [dragging, onPositionChange],
  );

  const handlePointerUp = useCallback(() => {
    setDragging(null);
  }, []);

  return (
    <div
      ref={canvasRef}
      className="relative w-full overflow-hidden rounded-lg border border-border bg-card"
      style={{
        height: CANVAS_HEIGHT,
        backgroundImage: 'radial-gradient(circle, var(--border) 1px, transparent 1px)',
        backgroundSize: `${GRID_SIZE}px ${GRID_SIZE}px`,
        touchAction: 'none',
      }}
      onPointerMove={handlePointerMove}
      onPointerUp={handlePointerUp}
      onPointerLeave={handlePointerUp}
    >
      {mesas.length === 0 && (
        <div className="absolute inset-0 flex items-center justify-center">
          <p className="text-sm text-muted-foreground">
            No hay mesas en esta área. Crea una para comenzar.
          </p>
        </div>
      )}

      {mesas.map((mesa) => {
        const posicion = clampPosition(mesa.pos_x, mesa.pos_y, canvasWidth);

        return (
          <div
            key={mesa.id}
            role="button"
            tabIndex={0}
            aria-label={`Mesa ${mesa.nombre}`}
            className={cn(
              'absolute flex cursor-grab flex-col items-center justify-center rounded-md border-2 text-xs font-medium select-none',
              'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
              'transition-shadow',
              selectedMesaId === mesa.id
                ? 'border-primary bg-primary/10 shadow-md'
                : 'border-border bg-card hover:shadow-sm',
              dragging?.id === mesa.id && 'cursor-grabbing shadow-lg',
            )}
            style={{
              left: posicion.x,
              top: posicion.y,
              width: MESA_SIZE,
              height: MESA_SIZE,
              zIndex: dragging?.id === mesa.id ? 100 : 1,
            }}
            onPointerDown={(e) => handlePointerDown(e, mesa)}
            onKeyDown={(e) => {
              if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                onSelectMesa(mesa);
              }
            }}
          >
            <span className="truncate px-1 text-[10px]">{mesa.nombre}</span>
            {(mesa.mesa_principal_id !== null || (mesa.unidas?.length ?? 0) > 0) && (
              <span className="mt-0.5 flex items-center gap-0.5 text-[8px] text-muted-foreground">
                <Link2 className="size-2.5" aria-hidden />
                {mesa.mesa_principal_id !== null
                  ? 'UNIDA'
                  : `GRUPO ${(mesa.unidas?.length ?? 0) + 1}`}
              </span>
            )}
          </div>
        );
      })}
    </div>
  );
}
