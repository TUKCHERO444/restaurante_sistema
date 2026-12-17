import { useEffect, useRef } from 'react';
import { Check, ChefHat, Flag, PackageCheck, Play, Store, Truck, UtensilsCrossed } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { StatusBadge } from '@/components/StatusBadge';
import { cn } from '@/lib/utils';
import type {
  CocinaConfiguracion,
  CocinaLinea,
  CocinaMetaPaginacion,
  CocinaPedido,
  OrigenCocina,
} from '@/types';

const ALTURA_CONTENEDOR = 'h-[calc(100vh-10rem)]';

interface ContenedorComandasProps {
  pedidos: CocinaPedido[];
  configuracion: CocinaConfiguracion;
  meta: CocinaMetaPaginacion;
  pagina: number;
  onSiguientePagina: () => void;
  onIniciar: (id: number) => void;
  onPreparado: (id: number) => void;
  onPrioridad: (id: number, prioridad: 0 | 1) => void;
  onIniciarPedido: (id: number) => void;
  onPreparadoPedido: (id: number) => void;
  ocupado: boolean;
  ahora: number;
}

function segundosAMinutos(segundos: number): number {
  return segundos / 60;
}

function formatearDuracion(segundos: number): string {
  const total = Math.max(0, Math.floor(segundos));
  const minutos = Math.floor(total / 60);
  const resto = total % 60;

  if (minutos >= 60) {
    const horas = Math.floor(minutos / 60);
    return `${horas}h ${String(minutos % 60).padStart(2, '0')}m`;
  }

  return `${String(minutos).padStart(2, '0')}:${String(resto).padStart(2, '0')}`;
}

function tonoEspera(segundos: number, configuracion: CocinaConfiguracion): string {
  const minutos = segundosAMinutos(segundos);

  if (minutos >= configuracion.umbral_ambar_min) {
    return 'border-destructive/60 bg-destructive/5';
  }

  if (minutos >= configuracion.umbral_verde_min) {
    return 'border-warning/60 bg-warning/5';
  }

  return 'border-success/40 bg-success/5';
}

function IconoOrigen({ origen }: { origen: OrigenCocina }) {
  if (origen === 'delivery') return <Truck className="size-4" aria-hidden />;
  if (origen === 'mostrador') return <Store className="size-4" aria-hidden />;
  return <UtensilsCrossed className="size-4" aria-hidden />;
}

function tituloPedido(pedido: CocinaPedido): string {
  if (pedido.mesa) {
    const nombre = pedido.mesa.nombre_grupo ?? pedido.mesa.nombre;
    return `${nombre}${pedido.mesa.area ? ` · ${pedido.mesa.area}` : ''}`;
  }

  return pedido.origen === 'delivery' ? 'Delivery' : 'Mostrador';
}

export function ContenedorComandas({
  pedidos,
  configuracion,
  meta,
  pagina,
  onSiguientePagina,
  onIniciar,
  onPreparado,
  onPrioridad,
  onIniciarPedido,
  onPreparadoPedido,
  ocupado,
  ahora,
}: ContenedorComandasProps) {
  const refScroll = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const contenedor = refScroll.current;
    if (contenedor) {
      contenedor.scrollTop = contenedor.scrollHeight;
    }
  }, [pagina]);

  const segundosDesde = (fecha: string | null): number => {
    if (!fecha) return 0;
    return Math.max(0, (ahora - new Date(fecha).getTime()) / 1000);
  };

  const esperaLista = (linea: CocinaLinea): number =>
    linea.preparado_en
      ? segundosDesde(linea.preparado_en)
      : (linea.espera_entrega_segundos ?? 0);

  const grupos = pedidos.map((pedido) => ({
    pedido,
    activas: pedido.detalles.filter((linea) => linea.estado !== 'preparado'),
    listas: pedido.detalles.filter((linea) => linea.estado === 'preparado'),
  }));

  const enPreparacion = grupos.filter((grupo) => grupo.activas.length > 0);
  const listos = grupos
    .filter((grupo) => grupo.listas.length > 0)
    .sort((a, b) => {
      const masAntiguo = (lineas: CocinaLinea[]) =>
        Math.min(
          ...lineas.map((linea) =>
            new Date(linea.preparado_en ?? linea.enviado_en ?? Date.now()).getTime(),
          ),
        );
      return masAntiguo(a.listas) - masAntiguo(b.listas);
    });
  const platosListos = listos.reduce(
    (total, grupo) => total + grupo.listas.length,
    0,
  );

  const puedeSiguientePagina = meta.current_page < meta.last_page;

  return (
    <div
      className={cn(
        'flex min-h-0 gap-4 overflow-hidden',
        ALTURA_CONTENEDOR,
        'flex-col xl:flex-row',
      )}
    >
      <section className="flex min-h-0 min-w-0 flex-1 flex-col gap-3">
        <div className="flex items-center gap-2">
          <ChefHat className="size-5 text-info" aria-hidden />
          <h2 className="font-heading text-lg font-semibold">En preparación</h2>
          <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-semibold text-muted-foreground">
            {enPreparacion.length}
          </span>
        </div>

        {enPreparacion.length === 0 ? (
          <Card>
            <CardContent className="flex flex-col items-center gap-2 py-10 text-center">
              <Check className="size-8 text-success" aria-hidden />
              <p className="text-sm text-muted-foreground">
                No quedan platos por preparar. Las comandas listas están a un costado.
              </p>
            </CardContent>
          </Card>
        ) : (
          <div ref={refScroll} className="min-h-0 flex-1 overflow-y-auto pr-1">
            <div className="grid gap-3 md:grid-cols-2 2xl:grid-cols-3">
              {enPreparacion.map(({ pedido, activas }) => {
                const pendientes = activas.filter(
                  (linea) => linea.estado === 'pendiente',
                ).length;
                const enCocina = activas.filter(
                  (linea) => linea.estado === 'en_cocina',
                ).length;
                const masAntigua = activas.reduce<CocinaLinea | null>(
                  (actual, linea) => {
                    if (!actual) return linea;
                    const fechaLinea = new Date(
                      linea.enviado_en ?? 0,
                    ).getTime();
                    const fechaActual = new Date(
                      actual.enviado_en ?? 0,
                    ).getTime();
                    return fechaLinea < fechaActual ? linea : actual;
                  },
                  null,
                );
                const esperaPedido = segundosDesde(
                  masAntigua?.enviado_en ?? pedido.linea_mas_antigua_en,
                );

                return (
                  <Card
                    key={pedido.id}
                    className={cn(
                      'gap-3 border-2 py-4',
                      tonoEspera(esperaPedido, configuracion),
                    )}
                  >
                    <CardHeader className="gap-1 px-4">
                      <div className="flex items-start justify-between gap-2">
                        <CardTitle className="flex items-center gap-2 text-base">
                          <IconoOrigen origen={pedido.origen} />
                          {tituloPedido(pedido)}
                        </CardTitle>
                        <span
                          className={cn(
                            'rounded-full px-2 py-0.5 text-xs font-semibold',
                            pedido.prioridad > 0
                              ? 'bg-destructive text-white'
                              : 'bg-muted text-muted-foreground',
                          )}
                        >
                          {formatearDuracion(esperaPedido)}
                        </span>
                      </div>
                      <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                        <span>Comanda #{pedido.id}</span>
                        {pedido.usuario && (
                          <span> {pedido.usuario.nombre}</span>
                        )}
                        {pedido.prioridad > 0 && (
                          <span className="font-semibold text-destructive">
                            {' '}
                            Prioridad alta
                          </span>
                        )}
                      </div>
                    </CardHeader>

                    <CardContent className="flex flex-col gap-2 px-4">
                      {activas.map((linea) => (
                        <LineaComanda
                          key={linea.id}
                          linea={linea}
                          configuracion={configuracion}
                          segundos={segundosDesde(linea.enviado_en)}
                          ocupado={ocupado}
                          onIniciar={() => onIniciar(linea.id)}
                          onPreparado={() => onPreparado(linea.id)}
                          onPrioridad={() =>
                            onPrioridad(linea.id, linea.prioridad > 0 ? 0 : 1)
                          }
                        />
                      ))}
                    </CardContent>

                    <div className="flex flex-wrap gap-2 border-t border-border/60 px-4 pt-3">
                      {pendientes > 0 && (
                        <Button
                          type="button"
                          size="sm"
                          variant="outline"
                          disabled={ocupado}
                          onClick={() => onIniciarPedido(pedido.id)}
                        >
                          <Play className="size-4" aria-hidden />
                          Iniciar todo ({pendientes})
                        </Button>
                      )}
                      {enCocina > 0 && (
                        <Button
                          type="button"
                          size="sm"
                          disabled={ocupado}
                          onClick={() => onPreparadoPedido(pedido.id)}
                        >
                          <Check className="size-4" aria-hidden />
                          Todo preparado ({enCocina})
                        </Button>
                      )}
                    </div>
                  </Card>
                );
              })}
            </div>

            {puedeSiguientePagina && (
              <Button
                type="button"
                variant="outline"
                size="sm"
                className="mt-3 w-full"
                onClick={onSiguientePagina}
              >
                Siguiente página
              </Button>
            )}
          </div>
        )}
      </section>

      <aside className="flex min-h-0 shrink-0 flex-col gap-3 xl:w-[22rem]">
        <div className="flex items-center gap-2">
          <PackageCheck className="size-5 text-success" aria-hidden />
          <h2 className="font-heading text-lg font-semibold">Listos para servir</h2>
          <span className="rounded-full bg-success/10 px-2 py-0.5 text-xs font-semibold text-success">
            {platosListos}
          </span>
        </div>

        {listos.length === 0 ? (
          <Card>
            <CardContent className="py-6 text-center text-sm text-muted-foreground">
              Ya no hay platos listos para servir.
            </CardContent>
          </Card>
        ) : (
          <div className="min-h-0 flex-1 overflow-y-auto pr-1">
            {listos.map(({ pedido, listas }) => {
              const esperaMasAntigua = Math.min(
                ...listas.map((linea) => esperaLista(linea)),
              );
              const alerta =
                segundosAMinutos(esperaMasAntigua) >=
                configuracion.alerta_preparado_min;

              return (
                <Card
                  key={pedido.id}
                  className={cn(
                    'gap-2 border-2 py-3',
                    alerta
                      ? 'border-destructive/60 bg-destructive/5'
                      : 'border-success/40 bg-success/5',
                  )}
                >
                  <CardHeader className="gap-1 px-3">
                    <div className="flex items-start justify-between gap-2">
                      <CardTitle className="flex items-center gap-2 text-sm">
                        <IconoOrigen origen={pedido.origen} />
                        {tituloPedido(pedido)}
                      </CardTitle>
                      <span
                        className={cn(
                          'rounded-full px-2 py-0.5 text-xs font-semibold',
                          alerta
                            ? 'bg-destructive text-white'
                            : 'bg-success/15 text-success',
                        )}
                      >
                        {formatearDuracion(esperaMasAntigua)}
                      </span>
                    </div>
                    <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                      <span>Comanda #{pedido.id}</span>
                      {pedido.usuario && (
                        <span> {pedido.usuario.nombre}</span>
                      )}
                      {pedido.prioridad > 0 && (
                        <span className="font-semibold text-destructive">
                          {' '}
                          Prioridad alta
                        </span>
                      )}
                    </div>
                  </CardHeader>
                  <CardContent className="flex flex-col gap-1.5 px-3">
                    {listas.map((linea) => (
                      <div
                        key={linea.id}
                        className="rounded-md border border-border/60 bg-background/60 p-2"
                      >
                        <div className="flex items-start justify-between gap-2">
                          <p className="min-w-0 text-sm font-semibold">
                            <span className="mr-1 rounded bg-muted px-1.5 py-0.5 text-xs">
                              x{linea.cantidad}
                            </span>
                            {linea.plato?.nombre ?? 'Plato'}
                          </p>
                          <span className="shrink-0 text-[11px] text-muted-foreground">
                            {formatearDuracion(esperaLista(linea))}
                          </span>
                        </div>
                        {linea.nota && (
                          <p className="mt-1 rounded bg-warning/10 px-2 py-1 text-xs text-warning-foreground dark:text-warning">
                            Nota: {linea.nota}
                          </p>
                        )}
                        <p className="mt-1 text-xs font-medium text-success">
                          Listo para servir esperando entrega
                        </p>
                      </div>
                    ))}
                  </CardContent>
                </Card>
              );
            })}
          </div>
        )}
      </aside>
    </div>
  );
}

interface LineaComandaProps {
  linea: CocinaLinea;
  configuracion: CocinaConfiguracion;
  segundos: number;
  ocupado: boolean;
  onIniciar: () => void;
  onPreparado: () => void;
  onPrioridad: () => void;
}

function LineaComanda({
  linea,
  configuracion,
  segundos,
  ocupado,
  onIniciar,
  onPreparado,
  onPrioridad,
}: LineaComandaProps) {
  const esperaEntrega = linea.espera_entrega_segundos ?? 0;
  const alertaPreparado =
    linea.estado === 'preparado' &&
    segundosAMinutos(esperaEntrega) >= configuracion.alerta_preparado_min;

  return (
    <div
      className={cn(
        'rounded-md border border-border/60 p-2',
        alertaPreparado && 'border-destructive/60 bg-destructive/5',
      )}
    >
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0 flex-1">
          <p className="text-sm font-semibold">
            <span className="mr-1 rounded bg-muted px-1.5 py-0.5 text-xs">
              x{linea.cantidad}
            </span>
            {linea.plato?.nombre ?? 'Plato'}
          </p>
          {linea.nota && (
            <p className="mt-1 rounded bg-warning/10 px-2 py-1 text-xs text-warning-foreground dark:text-warning">
              Nota: {linea.nota}
            </p>
          )}
        </div>
        <div className="flex shrink-0 flex-col items-end gap-1">
          <StatusBadge status={linea.estado} />
          <span className="text-[11px] text-muted-foreground">
            {formatearDuracion(segundos)}
          </span>
        </div>
      </div>

      <div className="mt-2 flex flex-wrap items-center gap-1.5">
        {linea.estado === 'pendiente' && (
          <Button
            type="button"
            size="sm"
            variant="outline"
            className="h-7 px-2 text-xs"
            disabled={ocupado}
            onClick={onIniciar}
          >
            <Play className="size-3" aria-hidden />
            Iniciar
          </Button>
        )}
        {linea.estado === 'en_cocina' && (
          <Button
            type="button"
            size="sm"
            disabled={ocupado}
            onClick={onPreparado}
          >
            <Check className="size-3" aria-hidden />
            Listo
          </Button>
        )}
        {linea.estado === 'preparado' && (
          <span className="text-xs font-medium text-success">
            Listo para servir esperando entrega
          </span>
        )}
        <Button
          type="button"
          variant="ghost"
          className={cn(
            'ml-auto h-7 px-2 text-xs',
            linea.prioridad > 0 && 'text-destructive',
          )}
          disabled={ocupado}
          onClick={onPrioridad}
          title={
            linea.prioridad > 0
              ? 'Quitar prioridad alta'
              : 'Marcar como prioridad alta'
          }
        >
          <Flag
            className={cn('size-3', linea.prioridad > 0 && 'fill-current')}
            aria-hidden
          />
          {linea.prioridad > 0 ? 'Urgente' : 'Priorizar'}
        </Button>
      </div>
    </div>
  );
}
