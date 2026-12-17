import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, ChefHat, RefreshCw, Timer } from 'lucide-react';
import { toast } from 'sonner';
import { useRealtime } from '@/hooks/useRealtime';
import { cocinaService } from '@/services/cocina.service';
import { PageHeader } from '@/components/PageHeader';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { ContenedorComandas } from '@/components/cocina/ContenedorComandas';
import { cn } from '@/lib/utils';
import { mensajeError } from '@/lib/errors';
import type { CocinaConfiguracion, CocinaPedido, OrigenCocina } from '@/types';

const REFRESCO_MS = 5000;
const REFRESCO_CONECTADO_MS = 30000;
const EVENTOS_TIEMPO_REAL = ['linea.actualizada', 'pedido.actualizado'] as const;

const FILTROS: Array<{ valor: OrigenCocina | undefined; label: string }> = [
  { valor: undefined, label: 'Todos' },
  { valor: 'mesa', label: 'Mesas' },
  { valor: 'delivery', label: 'Delivery' },
  { valor: 'mostrador', label: 'Mostrador' },
];

type AccionCocina =
  | 'iniciar'
  | 'preparado'
  | 'prioridad'
  | 'iniciar-pedido'
  | 'preparado-pedido';

interface AccionPayload {
  tipo: AccionCocina;
  id: number;
  prioridad?: 0 | 1;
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

function formatearHace(segundos: number): string {
  if (segundos < 2) return 'ahora mismo';
  if (segundos < 60) return `hace ${segundos} s`;
  return `hace ${Math.floor(segundos / 60)} min`;
}

export function CocinaPage() {
  const queryClient = useQueryClient();
  const [origen, setOrigen] = useState<OrigenCocina | undefined>(undefined);
  const [pagina, setPagina] = useState(1);
  const [ahora, setAhora] = useState(() => Date.now());

  const conectado = useRealtime('cocina', EVENTOS_TIEMPO_REAL, () => {
    queryClient.invalidateQueries({ queryKey: ['cocina-cola'] });
  });

  const {
    data,
    isLoading,
    isError,
    isFetching,
    refetch,
    dataUpdatedAt,
  } = useQuery({
    queryKey: ['cocina-cola', origen ?? 'todos', 'pagina', pagina],
    queryFn: () => cocinaService.cola(origen, pagina),
    refetchInterval: conectado ? REFRESCO_CONECTADO_MS : REFRESCO_MS,
    refetchIntervalInBackground: false,
  });

  useEffect(() => {
    const temporizador = window.setInterval(() => setAhora(Date.now()), 1000);
    return () => window.clearInterval(temporizador);
  }, []);

  const configuracion: CocinaConfiguracion | undefined = data?.configuracion;
  const segundosActualizacion = dataUpdatedAt
    ? Math.max(0, Math.floor((ahora - dataUpdatedAt) / 1000))
    : null;

  const accionMutation = useMutation({
    mutationFn: async ({ tipo, id, prioridad }: AccionPayload) => {
      switch (tipo) {
        case 'iniciar':
          return cocinaService.iniciarLinea(id);
        case 'preparado':
          return cocinaService.marcarPreparado(id);
        case 'prioridad':
          return cocinaService.marcarPrioridad(id, prioridad ?? 0);
        case 'iniciar-pedido':
          return cocinaService.iniciarPedido(id);
        case 'preparado-pedido':
          return cocinaService.marcarPreparadoPedido(id);
      }
    },
    onSuccess: (_resultado, variables) => {
      queryClient.invalidateQueries({ queryKey: ['cocina-cola'] });

      if (variables.tipo === 'preparado') {
        toast.success('Plato listo para servir');
      } else if (variables.tipo === 'iniciar') {
        toast.success('Preparación iniciada');
      }
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'No se pudo actualizar la comanda'));
    },
  });

  const pedidos: CocinaPedido[] = data?.pedidos ?? [];
  const resumen = data?.resumen;
  const meta = data?.meta;

  const cambiarOrigen = (valor: OrigenCocina | undefined) => {
    setOrigen(valor);
    setPagina(1);
  };

  const siguientePagina = () => {
    setPagina((actual) => actual + 1);
  };

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title="Cocina"
        description="Cola de comandas en tiempo real. Los platos preparados se entregan desde el POS."
        actions={
          <div className="flex items-center gap-2">
            <span className="hidden text-xs text-muted-foreground sm:block">
              {isFetching
                ? 'Actualizando...'
                : conectado
                  ? 'Tiempo real'
                  : 'Actualización automática'}
            </span>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => refetch()}
              disabled={isFetching}
            >
              <RefreshCw
                className={cn('size-4', isFetching && 'animate-spin')}
                aria-hidden
              />
              Actualizar
            </Button>
          </div>
        }
      />

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Card className="gap-2 py-4">
          <CardContent className="flex items-center justify-between">
            <div>
              <p className="text-xs text-muted-foreground">Pendientes</p>
              <p className="font-heading text-2xl font-semibold">
                {resumen?.pendientes ?? 0}
              </p>
            </div>
            <Timer className="size-6 text-warning" aria-hidden />
          </CardContent>
        </Card>
        <Card className="gap-2 py-4">
          <CardContent className="flex items-center justify-between">
            <div>
              <p className="text-xs text-muted-foreground">En cocina</p>
              <p className="font-heading text-2xl font-semibold">
                {resumen?.en_cocina ?? 0}
              </p>
            </div>
            <ChefHat className="size-6 text-info" aria-hidden />
          </CardContent>
        </Card>
        <Card className="gap-2 py-4">
          <CardContent className="flex items-center justify-between">
            <div>
              <p className="text-xs text-muted-foreground">Listos para servir</p>
              <p className="font-heading text-2xl font-semibold">
                {resumen?.preparados ?? 0}
              </p>
            </div>
            <Check className="size-6 text-success" aria-hidden />
          </CardContent>
        </Card>
        <Card className="gap-2 py-4">
          <CardContent className="flex items-center justify-between">
            <div>
              <p className="text-xs text-muted-foreground">Preparación media</p>
              <p className="font-heading text-2xl font-semibold">
                {resumen?.tiempo_medio_preparacion_seg
                  ? formatearDuracion(resumen.tiempo_medio_preparacion_seg)
                  : 'N/A'}
              </p>
            </div>
            <Timer className="size-6 text-muted-foreground" aria-hidden />
          </CardContent>
        </Card>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        {FILTROS.map((filtro) => (
          <Button
            key={filtro.label}
            type="button"
            size="sm"
            variant={origen === filtro.valor ? 'default' : 'outline'}
            onClick={() => cambiarOrigen(filtro.valor)}
          >
            {filtro.label}
          </Button>
        ))}
        <span className="ml-auto text-xs text-muted-foreground">
          {segundosActualizacion !== null &&
            `Actualizada ${formatearHace(segundosActualizacion)}`}
          {pedidos.length} {pedidos.length === 1 ? 'comanda' : 'comandas'}
        </span>
      </div>

      {isLoading && (
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          {[0, 1, 2].map((i) => (
            <Card key={i} className="h-40 animate-pulse bg-muted/40" />
          ))}
        </div>
      )}

      {isError && data && (
        <Card className="border-warning/60 bg-warning/5">
          <CardContent className="flex flex-wrap items-center justify-between gap-3 py-3">
            <p className="text-sm text-warning-foreground dark:text-warning">
              Sin conexión con el servidor. Se muestra la última cola recibida.
            </p>
            <Button type="button" variant="outline" size="sm" onClick={() => refetch()}>
              Reintentar ahora
            </Button>
          </CardContent>
        </Card>
      )}

      {isError && !data && !isLoading && (
        <Card>
          <CardContent className="flex flex-col items-center gap-3 py-10 text-center">
            <p className="text-sm text-muted-foreground">
              No se pudo cargar la cola de cocina.
            </p>
            <Button type="button" variant="outline" size="sm" onClick={() => refetch()}>
              Reintentar
            </Button>
          </CardContent>
        </Card>
      )}

      {!isLoading && !isError && pedidos.length === 0 && (
        <Card>
          <CardContent className="flex flex-col items-center gap-2 py-14 text-center">
            <ChefHat className="size-10 text-muted-foreground" aria-hidden />
            <p className="font-medium">No hay comandas activas</p>
            <p className="text-sm text-muted-foreground">
              Los nuevos pedidos aparecerán automáticamente.
            </p>
          </CardContent>
        </Card>
      )}

      {!isLoading && !isError && pedidos.length > 0 && configuracion && meta && (
        <ContenedorComandas
          pedidos={pedidos}
          configuracion={configuracion}
          meta={meta}
          pagina={pagina}
          onSiguientePagina={siguientePagina}
          onIniciar={(id) => accionMutation.mutate({ tipo: 'iniciar', id })}
          onPreparado={(id) => accionMutation.mutate({ tipo: 'preparado', id })}
          onPrioridad={(id, prioridad) =>
            accionMutation.mutate({ tipo: 'prioridad', id, prioridad })
          }
          onIniciarPedido={(id) =>
            accionMutation.mutate({ tipo: 'iniciar-pedido', id })
          }
          onPreparadoPedido={(id) =>
            accionMutation.mutate({ tipo: 'preparado-pedido', id })
          }
          ocupado={accionMutation.isPending}
          ahora={ahora}
        />
      )}
    </div>
  );
}
