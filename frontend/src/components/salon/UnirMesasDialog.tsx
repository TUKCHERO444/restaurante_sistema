import { useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Link2, Check } from 'lucide-react';
import { toast } from 'sonner';
import { mesasService } from '../../services/mesas.service';
import { mensajeError } from '../../lib/errors';
import type { Mesa, UnirMesasResponse } from '../../types';
import { Badge } from '../ui/badge';
import { Button } from '../ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '../ui/dialog';
import { Label } from '../ui/label';
import { cn } from '@/lib/utils';

interface UnirMesasDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  mesas: Mesa[];
  principalInicialId?: number | null;
  onSuccess?: (resultado: UnirMesasResponse) => void;
}

const coladorNombres = new Intl.Collator('es', { numeric: true, sensitivity: 'base' });

/**
 * Diálogo reutilizable para unir mesas desde el Diseño de Salón o el mapa POS.
 * La mesa principal conserva el pedido; las secundarias solo se vinculan.
 */
export function UnirMesasDialog({
  open,
  onOpenChange,
  mesas,
  principalInicialId = null,
  onSuccess,
}: UnirMesasDialogProps) {
  const queryClient = useQueryClient();
  const [principalId, setPrincipalId] = useState('');
  const [seleccionadas, setSeleccionadas] = useState<number[]>([]);
  const mesasRef = useRef(mesas);

  useEffect(() => {
    mesasRef.current = mesas;
  }, [mesas]);

  useEffect(() => {
    if (!open) return;

    const inicial = principalInicialId
      ? mesasRef.current.find((mesa) => mesa.id === principalInicialId)
      : null;

    setPrincipalId(inicial && inicial.mesa_principal_id === null ? String(inicial.id) : '');
    setSeleccionadas([]);
  }, [open, principalInicialId]);

  const candidatasPrincipales = useMemo(
    () =>
      mesas
        .filter((mesa) => mesa.mesa_principal_id === null)
        .sort((a, b) => coladorNombres.compare(a.nombre, b.nombre)),
    [mesas],
  );

  const principal = mesas.find((mesa) => mesa.id === Number(principalId)) ?? null;

  const candidatas = useMemo(() => {
    if (!principal) return [];

    return mesas
      .filter(
        (mesa) =>
          mesa.id !== principal.id &&
          mesa.area_id === principal.area_id &&
          mesa.mesa_principal_id === null &&
          !(mesa.unidas?.length),
      )
      .sort((a, b) => coladorNombres.compare(a.nombre, b.nombre));
  }, [mesas, principal]);

  const mutation = useMutation({
    mutationFn: () => mesasService.unir(principal!.id, seleccionadas),
    onSuccess: (data) => {
      queryClient.invalidateQueries({ queryKey: ['mesas'] });
      queryClient.invalidateQueries({ queryKey: ['pos-mapa-mesas'] });
      toast.success(data.message || 'Mesas unidas correctamente');
      setSeleccionadas([]);
      onOpenChange(false);
      onSuccess?.(data);
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'No se pudieron unir las mesas'));
    },
  });

  const alternarMesa = (id: number) => {
    setSeleccionadas((prev) =>
      prev.includes(id) ? prev.filter((item) => item !== id) : [...prev, id],
    );
  };

  const grupoActual = principal?.unidas ?? [];

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-lg">
        <DialogHeader>
          <DialogTitle className="flex items-center gap-2">
            <Link2 className="size-5" aria-hidden />
            Unir mesas
          </DialogTitle>
          <DialogDescription>
            La mesa principal conserva la comanda y la cuenta. Las mesas
            secundarias deben estar libres y pertenecer a la misma área.
          </DialogDescription>
        </DialogHeader>

        <div className="flex flex-col gap-4">
          <div className="flex flex-col gap-2">
            <Label htmlFor="mesa-principal">Mesa principal</Label>
            <select
              id="mesa-principal"
              value={principalId}
              onChange={(e) => {
                setPrincipalId(e.target.value);
                setSeleccionadas([]);
              }}
              className="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
            >
              <option value="">Seleccionar mesa...</option>
              {candidatasPrincipales.map((mesa) => (
                <option key={mesa.id} value={mesa.id}>
                  {mesa.nombre} — {mesa.area?.nombre ?? 'Sin área'}
                </option>
              ))}
            </select>
          </div>

          {principal && grupoActual.length > 0 && (
            <p className="rounded-md bg-secondary px-3 py-2 text-xs text-secondary-foreground">
              Esta mesa ya es principal del grupo: {principal.nombre} +{' '}
              {grupoActual.map((mesa) => mesa.nombre).join(' + ')}. Puede agregar
              más mesas libres.
            </p>
          )}

          <div className="flex flex-col gap-2">
            <Label>Mesas a unir</Label>
            {!principal ? (
              <p className="py-4 text-center text-sm text-muted-foreground">
                Selecciona primero la mesa principal.
              </p>
            ) : candidatas.length === 0 ? (
              <p className="py-4 text-center text-sm text-muted-foreground">
                No hay mesas libres del mismo área para unir.
              </p>
            ) : (
              <div className="grid max-h-64 gap-2 overflow-y-auto sm:grid-cols-2">
                {candidatas.map((mesa) => {
                  const activa = seleccionadas.includes(mesa.id);

                  return (
                    <button
                      key={mesa.id}
                      type="button"
                      aria-pressed={activa}
                      onClick={() => alternarMesa(mesa.id)}
                      className={cn(
                        'flex items-center justify-between gap-2 rounded-md border px-3 py-2 text-left text-sm transition-colors',
                        activa
                          ? 'border-primary bg-primary/10 text-foreground'
                          : 'border-border bg-card hover:bg-accent',
                      )}
                    >
                      <span className="truncate">{mesa.nombre}</span>
                      <span className="flex items-center gap-2">
                        <Badge
                          variant={
                            mesa.estado === 'ocupada'
                              ? 'destructive'
                              : mesa.estado === 'reservada'
                                ? 'warning'
                                : 'secondary'
                          }
                        >
                          {mesa.estado}
                        </Badge>
                        {activa && <Check className="size-4 text-primary" aria-hidden />}
                      </span>
                    </button>
                  );
                })}
              </div>
            )}
            <p className="text-xs text-muted-foreground">
              No se pueden unir mesas con un pedido abierto ni con una reserva
              activa.
            </p>
          </div>
        </div>

        <DialogFooter>
          <Button
            type="button"
            variant="outline"
            onClick={() => onOpenChange(false)}
            disabled={mutation.isPending}
          >
            Cancelar
          </Button>
          <Button
            type="button"
            onClick={() => mutation.mutate()}
            disabled={!principal || seleccionadas.length === 0 || mutation.isPending}
          >
            {mutation.isPending ? 'Uniendo...' : 'Unir mesas'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
