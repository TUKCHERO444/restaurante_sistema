import { useEffect, useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useParams, useNavigate } from 'react-router-dom';
import { ArrowLeft, Search, ArrowRightLeft, Unlink2 } from 'lucide-react';
import { toast } from 'sonner';
import { posService } from '../services/pos.service';
import { cocinaService } from '../services/cocina.service';
import { CategoriaList } from '../components/pos/CategoriaList';
import { PlatoCard } from '../components/pos/PlatoCard';
import { CarritoPanel } from '../components/pos/CarritoPanel';
import { CobroDialog } from '../components/pos/CobroDialog';
import { ConfirmDialog } from '../components/ConfirmDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogFooter,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import type {
  Plato,
  CarritoLinea,
  CobroRequest,
  PedidoDetalle,
  PedidoMesaData,
} from '@/types';
import { toNumber } from '@/lib/money';
import { mensajeError } from '../lib/errors';
import { useAuth } from '@/hooks/useAuth';
import { useRealtime } from '@/hooks/useRealtime';

const REFRESCO_MS = 5000;
const REFRESCO_CONECTADO_MS = 30000;
const EVENTOS_TIEMPO_REAL = ['linea.actualizada', 'pedido.actualizado'] as const;

/**
 * Vista 2 del POS — Toma de pedido.
 * Tres columnas: categorías | productos | carrito.
 */
let idTemporal = 0;

/** ID negativo para líneas optimistas que aún no existen en el servidor. */
function siguienteIdTemporal(): number {
  idTemporal -= 1;
  return idTemporal;
}

export function PosPedidoPage() {
  const { mesaId } = useParams<{ mesaId: string }>();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const { usuario } = useAuth();

  const [categoriaSeleccionada, setCategoriaSeleccionada] = useState<number | null>(null);
  const [busqueda, setBusqueda] = useState('');
  const [cobroAbierto, setCobroAbierto] = useState(false);
  const [notaDetalleId, setNotaDetalleId] = useState<number | null>(null);
  const [notaTexto, setNotaTexto] = useState('');
  const [moverMesaAbierto, setMoverMesaAbierto] = useState(false);
  const [separarAbierto, setSepararAbierto] = useState(false);
  const [nuevaMesaId, setNuevaMesaId] = useState<string>('');
  const [opcionesAbierto, setOpcionesAbierto] = useState(false);
  const [descuento, setDescuento] = useState('0');
  const [propina, setPropina] = useState('0');

  const id = Number(mesaId);

  const conectado = useRealtime('pos', EVENTOS_TIEMPO_REAL, () => {
    queryClient.invalidateQueries({ queryKey: ['pos-pedido', id] });
  });

  // Queries
  const { data: pedidoData, isLoading: pedidoLoading } = useQuery({
    queryKey: ['pos-pedido', id],
    queryFn: () => posService.obtenerPedido(id),
    enabled: !!id,
    // Refresca el estado de cocina sin recargar manualmente la mesa. Con
    // WebSocket conectado basta un sondeo lento como red de seguridad.
    refetchInterval: conectado ? REFRESCO_CONECTADO_MS : REFRESCO_MS,
  });

  const { data: categoriasData, isLoading: categoriasLoading } = useQuery({
    queryKey: ['pos-categorias'],
    queryFn: () => posService.categoriasConPlatos(),
  });

  // Las mesas libres solo se necesitan al abrir "Mover mesa"; cargarlas junto
  // con el pedido multiplicaba el peso de cada actualización del carrito.
  const { data: mesasLibresData } = useQuery({
    queryKey: ['pos-mesas-libres', id],
    queryFn: () => posService.mesasLibres(id),
    enabled: moverMesaAbierto && !!id,
  });

  const categorias = categoriasData ?? [];
  const pedido = pedidoData?.pedido ?? null;
  const detalles = pedidoData?.detalles ?? [];
  const mesasLibres = mesasLibresData ?? [];
  const mesa = pedidoData?.mesa;
  const mesaPrincipal = pedidoData?.mesa_principal ?? mesa;
  const mesasGrupo = pedidoData?.mesas_grupo ?? [];
  const esGrupo = mesasGrupo.length > 1;

  useEffect(() => {
    if (
      pedidoData?.mesa_principal &&
      pedidoData.mesa.id !== pedidoData.mesa_principal.id
    ) {
      navigate(`/admin/pos/mesa/${pedidoData.mesa_principal.id}`, { replace: true });
    }
  }, [pedidoData, navigate]);

  // Filtrar platos
  const platosFiltrados = categorias
    .flatMap((cat) => cat.platos)
    .filter((plato: Plato) => {
      if (categoriaSeleccionada !== null) {
        const categoria = categorias.find((c) => c.id === categoriaSeleccionada);
        if (!categoria?.platos.some((platoSeleccionado: Plato) => platoSeleccionado.id === plato.id)) {
          return false;
        }
      }
      if (busqueda) {
        const q = busqueda.toLowerCase();
        return plato.nombre.toLowerCase().includes(q);
      }
      return true;
    });

  // Mutations
  const agregarMutation = useMutation({
    mutationFn: (platoId: number) =>
      posService.agregarPlato(pedido?.id ?? null, id, platoId),
    // Actualización optimista: la línea aparece al instante sin esperar al
    // servidor. Si la petición falla, se restaura el estado anterior.
    onMutate: async (platoId) => {
      await queryClient.cancelQueries({ queryKey: ['pos-pedido', id] });

      const previo = queryClient.getQueryData<PedidoMesaData>(['pos-pedido', id]);
      const plato = platosFiltrados.find((p) => p.id === platoId);

      if (!previo || !plato) return { previo };

      const precio = toNumber(plato.precio_venta);

      // Misma regla que el backend: se suma a la línea pendiente del mismo
      // plato y precio siempre que no tenga nota de cocina.
      const indice = previo.detalles.findIndex(
        (detalle) =>
          detalle.plato_id === platoId &&
          detalle.estado === 'borrador' &&
          (detalle.nota ?? '') === '' &&
          toNumber(detalle.precio) === precio,
      );

      const detallesActualizados: PedidoDetalle[] =
        indice >= 0
          ? previo.detalles.map((detalle, i) =>
              i === indice
                ? { ...detalle, cantidad: detalle.cantidad + 1 }
                : detalle,
            )
          : [
              ...previo.detalles,
              {
                id: siguienteIdTemporal(),
                pedido_id: previo.pedido?.id ?? 0,
                plato_id: plato.id,
                cantidad: 1,
                precio,
                nota: null,
                estado: 'borrador',
                enviado_en: null,
                creado_en: new Date().toISOString(),
                actualizado_en: new Date().toISOString(),
                plato,
              } satisfies PedidoDetalle,
            ];

      queryClient.setQueryData<PedidoMesaData>(['pos-pedido', id], {
        ...previo,
        pedido: previo.pedido
          ? { ...previo.pedido, detalles: detallesActualizados }
          : previo.pedido,
        detalles: detallesActualizados,
      });

      return { previo };
    },
    onError: (error, _platoId, contexto) => {
      if (contexto?.previo) {
        queryClient.setQueryData(['pos-pedido', id], contexto.previo);
      }
      toast.error(mensajeError(error, 'Error al agregar plato'));
    },
    onSuccess: (data) => {
      // La respuesta ya trae el pedido completo: se escribe en caché y se
      // evita el GET extra que hacía `invalidateQueries`.
      queryClient.setQueryData<PedidoMesaData>(['pos-pedido', id], (previo) =>
        previo
          ? { ...previo, pedido: data, detalles: data.detalles ?? [] }
          : previo,
      );
    },
  });

  const cantidadMutation = useMutation({
    mutationFn: ({ detalleId, cantidad }: { detalleId: number; cantidad: number }) =>
      posService.actualizarCantidad(detalleId, cantidad),
    onMutate: async ({ detalleId, cantidad }) => {
      await queryClient.cancelQueries({ queryKey: ['pos-pedido', id] });
      const previo = queryClient.getQueryData<PedidoMesaData>(['pos-pedido', id]);
      if (!previo) return { previo };

      const detalles = previo.detalles.map((detalle) =>
        detalle.id === detalleId ? { ...detalle, cantidad } : detalle,
      );

      queryClient.setQueryData<PedidoMesaData>(['pos-pedido', id], {
        ...previo,
        pedido: previo.pedido ? { ...previo.pedido, detalles } : previo.pedido,
        detalles,
      });

      return { previo };
    },
    onError: (error, _variables, contexto) => {
      if (contexto?.previo) {
        queryClient.setQueryData(['pos-pedido', id], contexto.previo);
      }
      toast.error(mensajeError(error, 'Error al actualizar cantidad'));
    },
    onSuccess: (data) => {
      queryClient.setQueryData<PedidoMesaData>(['pos-pedido', id], (previo) => {
        if (!previo) return previo;

        const detalles = previo.detalles.map((detalle) =>
          detalle.id === data.id ? data : detalle,
        );

        return {
          ...previo,
          pedido: previo.pedido ? { ...previo.pedido, detalles } : previo.pedido,
          detalles,
        };
      });
    },
  });

  const eliminarMutation = useMutation({
    mutationFn: (detalleId: number) => posService.eliminarLinea(detalleId),
    onMutate: async (detalleId) => {
      await queryClient.cancelQueries({ queryKey: ['pos-pedido', id] });
      const previo = queryClient.getQueryData<PedidoMesaData>(['pos-pedido', id]);
      if (!previo) return { previo };

      const detalles = previo.detalles.filter((detalle) => detalle.id !== detalleId);

      queryClient.setQueryData<PedidoMesaData>(['pos-pedido', id], {
        ...previo,
        // Si se elimina la última línea el backend borra el pedido.
        pedido: detalles.length === 0 ? null : previo.pedido,
        detalles,
      });

      return { previo };
    },
    onError: (error, _detalleId, contexto) => {
      if (contexto?.previo) {
        queryClient.setQueryData(['pos-pedido', id], contexto.previo);
      }
      toast.error(mensajeError(error, 'Error al eliminar la línea'));
    },
    onSuccess: () => {
      toast.success('Línea eliminada');
    },
  });

  const notaMutation = useMutation({
    mutationFn: ({ detalleId, nota }: { detalleId: number; nota: string }) =>
      posService.guardarNota(detalleId, nota),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['pos-pedido', id] });
      toast.success('Nota guardada');
      setNotaDetalleId(null);
      setNotaTexto('');
    },
  });

  const opcionesMutation = useMutation({
    mutationFn: () =>
      posService.aplicarOpciones(pedido!.id, parseFloat(descuento) || 0, parseFloat(propina) || 0),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['pos-pedido', id] });
      toast.success('Opciones aplicadas');
      setOpcionesAbierto(false);
    },
  });

  const moverMesaMutation = useMutation({
    mutationFn: () => posService.moverMesa(pedido!.id, Number(nuevaMesaId)),
    onSuccess: (data) => {
      queryClient.invalidateQueries({ queryKey: ['pos-pedido', id] });
      toast.success('Pedido movido exitosamente');
      setMoverMesaAbierto(false);
      navigate(`/admin/pos/mesa/${data.mesa_id}`);
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'No se puede mover el pedido'));
    },
  });

  const separarMutation = useMutation({
    mutationFn: () => posService.separarMesas(mesaPrincipal?.id ?? id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['pos-pedido', id] });
      queryClient.invalidateQueries({ queryKey: ['pos-mapa-mesas'] });
      toast.success('Mesas separadas correctamente');
      setSepararAbierto(false);
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'No se pudieron separar las mesas'));
    },
  });

  const entregarMutation = useMutation({
    mutationFn: (detalleId: number) => cocinaService.entregarLinea(detalleId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['pos-pedido', id] });
      toast.success('Plato entregado en mesa');
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'No se pudo registrar la entrega'));
    },
  });

  const entregarPedidoMutation = useMutation({
    mutationFn: () => cocinaService.entregarPedido(pedido!.id),
    onSuccess: (data) => {
      queryClient.invalidateQueries({ queryKey: ['pos-pedido', id] });
      toast.success(
        data.actualizados > 0
          ? `${data.actualizados} ${data.actualizados === 1 ? 'plato entregado' : 'platos entregados'} en mesa`
          : 'No había platos listos para entregar',
      );
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'No se pudo registrar la entrega'));
    },
  });

  const enviarComandaMutation = useMutation({
    mutationFn: () => posService.enviarComanda(pedido!.id),
    onMutate: async () => {
      await queryClient.cancelQueries({ queryKey: ['pos-pedido', id] });
      const previo = queryClient.getQueryData<PedidoMesaData>(['pos-pedido', id]);
      if (!previo) return { previo };

      const enviadoEn = new Date().toISOString();
      const detalles = previo.detalles.map((detalle) =>
        detalle.estado === 'borrador'
          ? { ...detalle, estado: 'pendiente' as const, enviado_en: enviadoEn }
          : detalle,
      );

      queryClient.setQueryData<PedidoMesaData>(['pos-pedido', id], {
        ...previo,
        pedido: previo.pedido ? { ...previo.pedido, detalles } : previo.pedido,
        detalles,
      });

      return { previo };
    },
    onError: (error, _variables, contexto) => {
      if (contexto?.previo) {
        queryClient.setQueryData(['pos-pedido', id], contexto.previo);
      }
      toast.error(mensajeError(error, 'No se pudo enviar la comanda'));
    },
    onSuccess: (data) => {
      queryClient.setQueryData<PedidoMesaData>(['pos-pedido', id], (previo) =>
        previo
          ? {
              ...previo,
              pedido: data.pedido,
              detalles: data.pedido.detalles ?? [],
            }
          : previo,
      );
      queryClient.invalidateQueries({ queryKey: ['pos-mapa-mesas'] });
      toast.success(
        data.enviados > 0
          ? `Comanda enviada a cocina (${data.enviados} ${
              data.enviados === 1 ? 'plato' : 'platos'
            })`
          : 'La comanda ya estaba enviada',
      );
    },
  });

  const cobrarMutation = useMutation({
    mutationFn: (datos: CobroRequest) => posService.cobrar(pedido!.id, datos),
    onSuccess: (data) => {
      toast.success(data.mensaje || 'Cobro exitoso');
      navigate('/admin/pos');
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'Error al procesar el cobro'));
    },
  });

  // Construir líneas del carrito
  const lineas: CarritoLinea[] = detalles.map((detalle) => {
    const precio = toNumber(detalle.precio);

    return {
      detalle: { ...detalle, precio },
      plato: {
        id: detalle.plato_id,
        nombre: detalle.plato?.nombre ?? 'Plato',
        precio_venta: precio,
      } as Plato,
      subtotal: precio * detalle.cantidad,
    };
  });

  const subtotal = lineas.reduce((acc, l) => acc + l.subtotal, 0);
  const descuentoPedido = toNumber(pedido?.descuento);
  const propinaPedido = toNumber(pedido?.propina);
  const total = Math.max(0, subtotal - descuentoPedido + propinaPedido);

  const borradores = detalles.filter(
    (detalle) => detalle.estado === 'borrador',
  ).length;
  const pendientesEntrega = detalles.filter(
    (detalle) => detalle.estado !== 'servido' && detalle.estado !== 'borrador',
  ).length;
  const preparadosEntrega = detalles.filter(
    (detalle) => detalle.estado === 'preparado',
  ).length;
  const puedeCobrar =
    detalles.length > 0 && borradores === 0 && pendientesEntrega === 0;
  const puedeEntregar =
    usuario?.rol === 'mozo' || usuario?.rol === 'administrador';

  if (pedidoLoading || categoriasLoading) {
    return (
      <div className="flex h-96 items-center justify-center">
        <div className="animate-pulse text-muted-foreground">Cargando...</div>
      </div>
    );
  }

  return (
    <div className="flex h-full flex-col">
      {/* Topbar */}
      <div className="flex items-center justify-between border-b border-border bg-card px-4 py-3">
        <div className="flex items-center gap-3">
          <Button
            type="button"
            variant="ghost"
            size="icon"
            onClick={() => navigate('/admin/pos')}
            aria-label="Volver al mapa de mesas"
          >
            <ArrowLeft className="size-4" aria-hidden />
          </Button>
          <div>
            <div className="flex items-center gap-2">
              <h2 className="font-heading text-lg font-semibold text-card-foreground">
                Mesa: {mesaPrincipal?.nombre ?? id}
              </h2>
              {esGrupo && (
                <Badge variant="info" className="text-[10px]">
                  GRUPO {mesasGrupo.length}
                </Badge>
              )}
            </div>
            <p className="text-xs text-muted-foreground">
              Área: {mesaPrincipal?.area?.nombre ?? mesa?.area?.nombre ?? '—'}
              {esGrupo && ` · ${mesasGrupo.map((item) => item.nombre).join(' + ')}`}
            </p>
          </div>
        </div>
        <div className="flex items-center gap-2">
          {esGrupo && (
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => setSepararAbierto(true)}
              disabled={separarMutation.isPending}
            >
              <Unlink2 className="mr-2 size-4" aria-hidden />
              Separar mesas
            </Button>
          )}
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => setMoverMesaAbierto(true)}
            disabled={!pedido || esGrupo}
            title={
              esGrupo
                ? 'Separe las mesas antes de mover el pedido'
                : undefined
            }
          >
            <ArrowRightLeft className="mr-2 size-4" aria-hidden />
            Mover mesa
          </Button>
        </div>
      </div>

      {/* Cuerpo: 3 columnas */}
      <div className="grid flex-1 grid-cols-[180px_1fr_280px] overflow-hidden">
        {/* Columna izquierda: categorías */}
        <div className="border-r border-border bg-card">
          <CategoriaList
            categorias={categorias.map((c) => ({ id: c.id, nombre: c.nombre }))}
            seleccionada={categoriaSeleccionada}
            onSeleccionar={setCategoriaSeleccionada}
          />
        </div>

        {/* Columna central: platos */}
        <div className="flex flex-col overflow-hidden bg-background">
          {/* Buscador */}
          <div className="border-b border-border p-3">
            <div className="relative">
              <Search className="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden />
              <Input
                type="search"
                value={busqueda}
                onChange={(e) => setBusqueda(e.target.value)}
                placeholder="Buscar por nombre o código..."
                className="pl-9"
              />
            </div>
          </div>

          {/* Grid platos */}
          <div className="flex-1 overflow-y-auto p-3">
            {platosFiltrados.length === 0 ? (
              <div className="flex h-full items-center justify-center">
                <p className="text-sm text-muted-foreground">
                  No se encontraron platos.
                </p>
              </div>
            ) : (
              <div className="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-4">
                {platosFiltrados.map((plato: Plato) => (
                  <PlatoCard
                    key={plato.id}
                    plato={plato}
                    onAgregar={(p) => agregarMutation.mutate(p.id)}
                  />
                ))}
              </div>
            )}
          </div>
        </div>

        {/* Columna derecha: carrito */}
        <div className="border-l border-border bg-card">
          <CarritoPanel
            lineas={lineas}
            descuento={descuentoPedido}
            propina={propinaPedido}
            onCambiarCantidad={(detalleId, cantidad) => {
              if (cantidad < 1) {
                eliminarMutation.mutate(detalleId);
              } else {
                cantidadMutation.mutate({ detalleId, cantidad });
              }
            }}
            onEliminarLinea={(detalleId) => eliminarMutation.mutate(detalleId)}
            onNota={(detalleId) => {
              setNotaDetalleId(detalleId);
              const detalle = detalles.find((d) => d.id === detalleId);
              setNotaTexto(detalle?.nota ?? '');
            }}
            onOpciones={() => setOpcionesAbierto(true)}
            onCobrar={() => {
              if (borradores > 0) {
                toast.warning('Envía la comanda a cocina antes de cobrar.');
                return;
              }
              if (!puedeCobrar) {
                toast.warning('Entrega todos los platos antes de cobrar.');
                return;
              }
              setCobroAbierto(true);
            }}
            onEnviarComanda={() => enviarComandaMutation.mutate()}
            onEntregarLinea={(detalleId) => entregarMutation.mutate(detalleId)}
            onEntregarPedido={() => entregarPedidoMutation.mutate()}
            puedeEntregar={puedeEntregar}
            puedeCobrar={puedeCobrar}
            borradores={borradores}
            pendientesEntrega={pendientesEntrega}
            preparadosEntrega={preparadosEntrega}
            enviandoComanda={enviarComandaMutation.isPending}
            cargando={
              cobrarMutation.isPending ||
              enviarComandaMutation.isPending ||
              entregarMutation.isPending ||
              entregarPedidoMutation.isPending
            }
          />
        </div>
      </div>

      {/* Dialog nota */}
      <Dialog open={notaDetalleId !== null} onOpenChange={() => setNotaDetalleId(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Nota de cocina</DialogTitle>
          </DialogHeader>
          <div className="flex flex-col gap-2">
            <Label htmlFor="nota">Instrucciones especiales</Label>
            <Input
              id="nota"
              value={notaTexto}
              onChange={(e) => setNotaTexto(e.target.value)}
              placeholder="Ej: Sin cebolla, bien cocido..."
            />
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setNotaDetalleId(null)}>
              Cancelar
            </Button>
            <Button
              onClick={() => notaMutation.mutate({ detalleId: notaDetalleId!, nota: notaTexto })}
              disabled={notaMutation.isPending}
            >
              Guardar nota
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Dialog opciones */}
      <Dialog open={opcionesAbierto} onOpenChange={setOpcionesAbierto}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Opciones del pedido</DialogTitle>
          </DialogHeader>
          <div className="flex flex-col gap-4">
            <div className="flex flex-col gap-2">
              <Label htmlFor="descuento">Descuento (S/)</Label>
              <Input
                id="descuento"
                type="number"
                min={0}
                value={descuento}
                onChange={(e) => setDescuento(e.target.value)}
              />
            </div>
            <div className="flex flex-col gap-2">
              <Label htmlFor="propina">Propina (S/)</Label>
              <Input
                id="propina"
                type="number"
                min={0}
                value={propina}
                onChange={(e) => setPropina(e.target.value)}
              />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setOpcionesAbierto(false)}>
              Cancelar
            </Button>
            <Button
              onClick={() => opcionesMutation.mutate()}
              disabled={opcionesMutation.isPending}
            >
              Aplicar
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Dialog mover mesa */}
      <Dialog open={moverMesaAbierto} onOpenChange={setMoverMesaAbierto}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Mover a otra mesa</DialogTitle>
          </DialogHeader>
          <div className="flex flex-col gap-2">
            <Label>Selecciona una mesa libre</Label>
            <select
              value={nuevaMesaId}
              onChange={(e) => setNuevaMesaId(e.target.value)}
              className="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
            >
              <option value="">Seleccionar...</option>
              {mesasLibres.map((m) => (
                <option key={m.id} value={m.id}>
                  {m.nombre} — {m.area?.nombre}
                </option>
              ))}
            </select>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setMoverMesaAbierto(false)}>
              Cancelar
            </Button>
            <Button
              onClick={() => moverMesaMutation.mutate()}
              disabled={!nuevaMesaId || moverMesaMutation.isPending}
            >
              Mover pedido
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <ConfirmDialog
        open={separarAbierto}
        onOpenChange={setSepararAbierto}
        title="Separar mesas"
        description={`¿Desea separar el grupo "${mesasGrupo.map((item) => item.nombre).join(' + ')}"? La mesa principal conservará el pedido y las secundarias quedarán libres.`}
        confirmText="Separar mesas"
        onConfirm={() => separarMutation.mutate()}
        loading={separarMutation.isPending}
      />

      {/* Dialog cobro */}
      <CobroDialog
        open={cobroAbierto}
        onOpenChange={setCobroAbierto}
        total={total}
        onConfirmar={(datos) => cobrarMutation.mutate(datos)}
        cargando={cobrarMutation.isPending}
      />
    </div>
  );
}
