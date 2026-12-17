import { Minus, Plus, Trash2, StickyNote, Settings, ArrowRightLeft, Receipt, Check, Send } from 'lucide-react';
import type { CarritoLinea } from '@/types';
import { StatusBadge } from '@/components/StatusBadge';
import { Button } from '@/components/ui/button';
import { formatSoles } from '@/lib/money';

interface CarritoPanelProps {
  lineas: CarritoLinea[];
  descuento: number;
  propina: number;
  onCambiarCantidad: (detalleId: number, cantidad: number) => void;
  onEliminarLinea: (detalleId: number) => void;
  onNota: (detalleId: number) => void;
  onOpciones: () => void;
  onCobrar: () => void;
  onEnviarComanda: () => void;
  onEntregarLinea: (detalleId: number) => void;
  onEntregarPedido: () => void;
  puedeEntregar: boolean;
  puedeCobrar: boolean;
  borradores: number;
  pendientesEntrega: number;
  preparadosEntrega: number;
  enviandoComanda: boolean;
  cargando: boolean;
}

/**
 * Panel lateral derecho del POS con las líneas del carrito,
 * totales y acciones de cobro.
 */
export function CarritoPanel({
  lineas,
  descuento,
  propina,
  onCambiarCantidad,
  onEliminarLinea,
  onNota,
  onOpciones,
  onCobrar,
  onEnviarComanda,
  onEntregarLinea,
  onEntregarPedido,
  puedeEntregar,
  puedeCobrar,
  borradores,
  pendientesEntrega,
  preparadosEntrega,
  enviandoComanda,
  cargando,
}: CarritoPanelProps) {
  const subtotal = lineas.reduce((acc, l) => acc + l.subtotal, 0);
  const total = Math.max(0, subtotal - descuento + propina);
  const mostrarEnviarComanda = borradores > 0 || lineas.length === 0;

  return (
    <div className="flex h-full flex-col">
      {/* Encabezado */}
      <div className="border-b border-border p-3">
        <h3 className="font-heading text-sm font-semibold text-card-foreground">
          Cuenta actual
        </h3>
        <p className="text-xs text-muted-foreground">
          {lineas.length} {lineas.length === 1 ? 'plato' : 'platos'}
        </p>
      </div>

      {/* Líneas */}
      <div className="flex-1 overflow-y-auto">
        {lineas.length === 0 ? (
          <div className="flex h-full items-center justify-center p-4">
            <p className="text-center text-sm text-muted-foreground">
              Agrega platos para comenzar
            </p>
          </div>
        ) : (
          <ul className="flex flex-col">
            {lineas.map((linea) => {
              const bloqueada =
                linea.detalle.estado !== 'borrador' &&
                linea.detalle.estado !== 'pendiente';
              const listaParaServir = linea.detalle.estado === 'preparado';

              return (
                <li
                  key={linea.detalle.id}
                  className="flex items-center gap-2 border-b border-border px-3 py-2"
                >
                  {/* Info plato */}
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-xs font-medium text-card-foreground">
                      {linea.plato.nombre}
                    </p>
                    <div className="flex items-center gap-1.5">
                      <p className="text-[10px] text-muted-foreground">
                        {formatSoles(linea.detalle.precio)} c/u
                      </p>
                      {linea.detalle.estado !== 'pendiente' && (
                        <StatusBadge
                          status={linea.detalle.estado}
                          className="px-1.5 py-0 text-[9px]"
                        />
                      )}
                    </div>
                  </div>

                  {/* Stepper cantidad */}
                  <div className="flex items-center gap-1">
                    <Button
                      type="button"
                      variant="outline"
                      size="icon"
                      className="size-7"
                      disabled={bloqueada}
                      onClick={() => onCambiarCantidad(linea.detalle.id, linea.detalle.cantidad - 1)}
                      aria-label="Disminuir cantidad"
                    >
                      <Minus className="size-3" aria-hidden />
                    </Button>
                    <span className="w-6 text-center text-xs font-semibold">
                      {linea.detalle.cantidad}
                    </span>
                    <Button
                      type="button"
                      variant="outline"
                      size="icon"
                      className="size-7"
                      disabled={bloqueada}
                      onClick={() => onCambiarCantidad(linea.detalle.id, linea.detalle.cantidad + 1)}
                      aria-label="Aumentar cantidad"
                    >
                      <Plus className="size-3" aria-hidden />
                    </Button>
                  </div>

                  {/* Subtotal */}
                  <span className="w-16 text-right text-xs font-semibold text-card-foreground">
                    {formatSoles(linea.subtotal)}
                  </span>

                  {/* Acciones */}
                  <div className="flex gap-0.5">
                    {listaParaServir && puedeEntregar && (
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="size-7 text-success hover:text-success"
                        onClick={() => onEntregarLinea(linea.detalle.id)}
                        aria-label="Entregar en mesa"
                        title="Entregar en mesa"
                      >
                        <Check className="size-3" aria-hidden />
                      </Button>
                    )}
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon"
                      className="size-7"
                      disabled={bloqueada}
                      onClick={() => onNota(linea.detalle.id)}
                      aria-label="Agregar nota"
                      title="Nota de cocina"
                    >
                      <StickyNote className="size-3" aria-hidden />
                    </Button>
                    <Button
                      type="button"
                      variant="ghost"
                      size="icon"
                      className="size-7 text-destructive hover:text-destructive"
                      disabled={bloqueada}
                      onClick={() => onEliminarLinea(linea.detalle.id)}
                      aria-label="Eliminar línea"
                    >
                      <Trash2 className="size-3" aria-hidden />
                    </Button>
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </div>

      {/* Totales */}
      <div className="border-t border-border p-3">
        <dl className="flex flex-col gap-1 text-xs">
          <div className="flex justify-between">
            <dt className="text-muted-foreground">Subtotal</dt>
            <dd className="font-medium text-card-foreground">{formatSoles(subtotal)}</dd>
          </div>
          {descuento > 0 && (
            <div className="flex justify-between">
              <dt className="text-muted-foreground">Descuento</dt>
              <dd className="font-medium text-destructive">- {formatSoles(descuento)}</dd>
            </div>
          )}
          {propina > 0 && (
            <div className="flex justify-between">
              <dt className="text-muted-foreground">Propina</dt>
              <dd className="font-medium text-success">+ {formatSoles(propina)}</dd>
            </div>
          )}
          <div className="flex justify-between border-t border-border pt-1 text-sm font-semibold">
            <dt className="text-card-foreground">Total</dt>
            <dd className="text-primary">{formatSoles(total)}</dd>
          </div>
        </dl>
      </div>

      {/* Acciones */}
      <div className="flex flex-col gap-2 border-t border-border p-3">
        <div className="grid grid-cols-2 gap-2">
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={onOpciones}
            disabled={lineas.length === 0}
          >
            <Settings className="mr-1 size-3" aria-hidden />
            Opciones
          </Button>
          <Button
            type="button"
            variant="outline"
            size="sm"
            disabled
          >
            <ArrowRightLeft className="mr-1 size-3" aria-hidden />
            Dividir
          </Button>
        </div>
        {preparadosEntrega > 0 && (
          <p className="text-center text-[11px] text-success">
            {preparadosEntrega} {preparadosEntrega === 1 ? 'plato listo' : 'platos listos'} esperando entrega.
          </p>
        )}
        {preparadosEntrega > 0 && puedeEntregar && (
          <Button
            type="button"
            variant="secondary"
            size="sm"
            onClick={onEntregarPedido}
            disabled={cargando}
            className="w-full"
          >
            <Check className="mr-1 size-3" aria-hidden />
            Entregar todo ({preparadosEntrega})
          </Button>
        )}
        {borradores > 0 && (
          <p className="text-center text-[11px] text-warning">
            {borradores} {borradores === 1 ? 'plato' : 'platos'} sin enviar a cocina.
          </p>
        )}
        {borradores === 0 && lineas.length > 0 && (
          <p className="text-center text-[11px] text-muted-foreground">
            Comanda enviada a cocina.
          </p>
        )}
        {!puedeCobrar && pendientesEntrega > 0 && (
          <p className="text-center text-[11px] text-warning">
            Faltan {pendientesEntrega} {pendientesEntrega === 1 ? 'plato' : 'platos'} por entregar.
          </p>
        )}
        {mostrarEnviarComanda ? (
          <Button
            type="button"
            size="sm"
            onClick={onEnviarComanda}
            disabled={lineas.length === 0 || cargando}
            className="w-full"
            title={
              lineas.length === 0
                ? 'Agrega platos para enviar la comanda'
                : undefined
            }
          >
            <Send className="mr-2 size-4" aria-hidden />
            {enviandoComanda
              ? 'Enviando...'
              : `Enviar comanda${borradores > 0 ? ` (${borradores})` : ''}`}
          </Button>
        ) : (
          <Button
            type="button"
            size="sm"
            onClick={onCobrar}
            disabled={lineas.length === 0 || cargando || !puedeCobrar}
            className="w-full"
            title={
              !puedeCobrar
                ? 'Todas las líneas deben estar entregadas para cobrar'
                : undefined
            }
          >
            <Receipt className="mr-2 size-4" aria-hidden />
            {cargando ? 'Procesando...' : 'Cobrar'}
          </Button>
        )}
      </div>
    </div>
  );
}
