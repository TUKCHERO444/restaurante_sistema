import { useMemo, useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { Link2 } from 'lucide-react';
import { posService } from '../services/pos.service';
import { MesaPosCard } from '../components/pos/MesaPosCard';
import { UnirMesasDialog } from '../components/salon/UnirMesasDialog';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { useRealtime } from '@/hooks/useRealtime';
import type { MesaMapaPos } from '@/types';

const REFRESCO_MS = 5000;
const REFRESCO_CONECTADO_MS = 30000;
const EVENTOS_TIEMPO_REAL = ['linea.actualizada', 'pedido.actualizado'] as const;

type MesaConEstado = MesaMapaPos;

interface GrupoMesas {
  areaId: number;
  areaNombre: string;
  mesas: MesaConEstado[];
}

const coladorNombres = new Intl.Collator('es', { numeric: true, sensitivity: 'base' });

/**
 * Vista 1 del POS — Mapa de mesas con estado en vivo.
 * Pestañas por área + mesas posicionadas con color por estado.
 *
 * La pestaña "Todas" usa una cuadrícula ordenada por área y nombre para
 * evitar que las mesas de distintas áreas se superpongan, con scroll vertical.
 * Las pestañas por área conservan el plano posicionado del diseñador.
 */
export function PosMapaPage() {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [areaSeleccionada, setAreaSeleccionada] = useState<number | null>(null);
  const [unirMesasAbierto, setUnirMesasAbierto] = useState(false);

  const conectado = useRealtime('pos', EVENTOS_TIEMPO_REAL, () => {
    queryClient.invalidateQueries({ queryKey: ['pos-mapa-mesas'] });
  });

  const { data: mesasData, isLoading } = useQuery({
    queryKey: ['pos-mapa-mesas'],
    queryFn: () => posService.mapaMesas(),
    refetchInterval: conectado ? REFRESCO_CONECTADO_MS : REFRESCO_MS,
  });

  const mesas = useMemo<MesaConEstado[]>(() => mesasData ?? [], [mesasData]);
  const mesasParaUnir = useMemo(() => mesas.map((item) => item.mesa), [mesas]);

  // Obtener áreas únicas de las mesas
  const areas = Array.from(
    new Map(
      mesas
        .filter((m) => m.mesa.area)
        .map((m) => [m.mesa.area!.id, m.mesa.area!]),
    ).values(),
  );

  const mesasFiltradas = areaSeleccionada
    ? mesas.filter((m) => m.mesa.area_id === areaSeleccionada)
    : mesas;

  // Solo la pestaña "Todas" (visible cuando hay más de un área) usa cuadrícula.
  const enVistaTodos = areaSeleccionada === null && areas.length > 1;

  // Agrupar por área y ordenar mesas por nombre para una cuadrícula estable.
  const gruposPorArea = useMemo<GrupoMesas[]>(() => {
    const grupos = new Map<number, GrupoMesas>();

    mesas.forEach((item) => {
      const areaId = item.mesa.area_id;
      const areaNombre = item.mesa.area?.nombre ?? 'Sin área';
      const grupo = grupos.get(areaId) ?? { areaId, areaNombre, mesas: [] };

      grupo.mesas.push(item);
      grupos.set(areaId, grupo);
    });

    return Array.from(grupos.values())
      .sort((a, b) => coladorNombres.compare(a.areaNombre, b.areaNombre))
      .map((grupo) => ({
        ...grupo,
        mesas: [...grupo.mesas].sort((a, b) =>
          coladorNombres.compare(a.mesa.nombre, b.mesa.nombre),
        ),
      }));
  }, [mesas]);

  const conteoEstados = {
    libre: mesas.filter((m) => m.estado === 'libre').length,
    reservada: mesas.filter((m) => m.estado === 'reservada').length,
    ocupada: mesas.filter((m) => m.estado === 'ocupada').length,
  };

  return (
    <div className="flex h-full flex-col gap-4">
      {/* Encabezado */}
      <div className="flex items-center justify-between">
        <div>
          <h2 className="font-heading text-xl font-bold text-foreground">
            Mapa de mesas
          </h2>
          <p className="text-sm text-muted-foreground">
            Selecciona una mesa libre para iniciar una comanda. En una mesa
            ocupada puedes agregar platos, enviar la comanda o cobrar.
          </p>
        </div>
        <div className="flex items-center gap-4">
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => setUnirMesasAbierto(true)}
            disabled={mesas.length < 2}
          >
            <Link2 className="mr-2 size-4" aria-hidden />
            Unir mesas
          </Button>
          {/* Leyenda */}
          <div className="flex items-center gap-3 text-xs text-muted-foreground">
            <span className="flex items-center gap-1">
              <span className="size-3 rounded-sm border-2 border-success" aria-hidden />
              Libre ({conteoEstados.libre})
            </span>
            <span className="flex items-center gap-1">
              <span className="size-3 rounded-sm border-2 border-warning" aria-hidden />
              Reservada ({conteoEstados.reservada})
            </span>
            <span className="flex items-center gap-1">
              <span className="size-3 rounded-sm border-2 border-destructive" aria-hidden />
              Ocupada ({conteoEstados.ocupada})
            </span>
          </div>
        </div>
      </div>

      {isLoading ? (
        <Skeleton className="h-[500px] w-full" />
      ) : (
        <>
          {/* Pestañas de áreas */}
          {areas.length > 1 && (
            <div className="flex flex-wrap gap-2" role="tablist" aria-label="Áreas">
              <button
                type="button"
                role="tab"
                aria-selected={areaSeleccionada === null}
                onClick={() => setAreaSeleccionada(null)}
                className={`rounded-md px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${
                  areaSeleccionada === null
                    ? 'bg-primary text-primary-foreground'
                    : 'bg-secondary text-secondary-foreground hover:bg-accent'
                }`}
              >
                Todas
              </button>
              {areas.map((area) => (
                <button
                  key={area.id}
                  type="button"
                  role="tab"
                  aria-selected={areaSeleccionada === area.id}
                  onClick={() => setAreaSeleccionada(area.id)}
                  className={`rounded-md px-3 py-2 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${
                    areaSeleccionada === area.id
                      ? 'bg-primary text-primary-foreground'
                      : 'bg-secondary text-secondary-foreground hover:bg-accent'
                  }`}
                >
                  {area.nombre}
                </button>
              ))}
            </div>
          )}

          {/* Lienzo del mapa */}
          {enVistaTodos ? (
            <div
              className="flex-1 overflow-y-auto overscroll-contain rounded-lg border border-border bg-card p-4"
              style={{ minHeight: 500, maxHeight: 'calc(100svh - 16rem)' }}
            >
              {gruposPorArea.length === 0 ? (
                <div className="flex h-full min-h-[420px] items-center justify-center">
                  <p className="text-sm text-muted-foreground">
                    No hay mesas registradas.
                  </p>
                </div>
              ) : (
                <div className="flex flex-col gap-6">
                  {gruposPorArea.map((grupo) => (
                    <section
                      key={grupo.areaId}
                      aria-labelledby={`area-${grupo.areaId}`}
                    >
                      <div className="mb-3 flex items-baseline gap-2">
                        <h3
                          id={`area-${grupo.areaId}`}
                          className="font-heading text-sm font-semibold text-card-foreground"
                        >
                          {grupo.areaNombre}
                        </h3>
                        <span className="text-xs text-muted-foreground">
                          {grupo.mesas.length}{' '}
                          {grupo.mesas.length === 1 ? 'mesa' : 'mesas'}
                        </span>
                      </div>
                      <div className="grid auto-rows-[110px] grid-cols-[repeat(auto-fill,110px)] gap-4">
                        {grupo.mesas.map(({ mesa, estado, total, grupo: infoGrupo }) => (
                          <MesaPosCard
                            key={mesa.id}
                            mesa={mesa}
                            estado={estado}
                            total={total}
                            grupo={infoGrupo}
                            layout="grid"
                            onClic={() =>
                              navigate(`/admin/pos/mesa/${infoGrupo?.principal_id ?? mesa.id}`)
                            }
                          />
                        ))}
                      </div>
                    </section>
                  ))}
                </div>
              )}
            </div>
          ) : (
            <div
              className="relative flex-1 overflow-auto rounded-lg border border-border bg-card"
              style={{
                backgroundImage: 'radial-gradient(circle, var(--border) 1px, transparent 1px)',
                backgroundSize: '20px 20px',
                minHeight: 500,
              }}
            >
              {mesasFiltradas.length === 0 ? (
                <div className="flex h-full items-center justify-center">
                  <p className="text-sm text-muted-foreground">
                    No hay mesas en esta área.
                  </p>
                </div>
              ) : (
                mesasFiltradas.map(({ mesa, estado, total, grupo }) => (
                  <MesaPosCard
                    key={mesa.id}
                    mesa={mesa}
                    estado={estado}
                    total={total}
                    grupo={grupo}
                    onClic={() =>
                      navigate(`/admin/pos/mesa/${grupo?.principal_id ?? mesa.id}`)
                    }
                  />
                ))
              )}
            </div>
          )}
        </>
      )}

      <UnirMesasDialog
        open={unirMesasAbierto}
        onOpenChange={setUnirMesasAbierto}
        mesas={mesasParaUnir}
      />
    </div>
  );
}
