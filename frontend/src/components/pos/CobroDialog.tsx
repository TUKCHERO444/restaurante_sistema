import { useState } from 'react';
import { User, CreditCard, Banknote } from 'lucide-react';
import type { CobroRequest } from '@/types';
import { cn } from '@/lib/utils';
import { formatSoles } from '@/lib/money';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogFooter,
} from '@/components/ui/dialog';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';

interface CobroDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  total: number;
  onConfirmar: (datos: CobroRequest) => void;
  cargando: boolean;
}

/**
 * Diálogo de cobro del POS.
 * Permite seleccionar cliente, tipo de comprobante, método de pago y monto recibido.
 */
export function CobroDialog({ open, onOpenChange, total, onConfirmar, cargando }: CobroDialogProps) {
  const [cliente, setCliente] = useState('');
  const [documento, setDocumento] = useState('');
  const [tipoComprobante, setTipoComprobante] = useState<'ticket' | 'boleta' | 'factura'>('ticket');
  const [metodoPago, setMetodoPago] = useState<'efectivo' | 'tarjeta'>('efectivo');
  const [montoRecibido, setMontoRecibido] = useState('');

  const totalExacto = Math.round(total * 100) / 100;
  const monto = Math.round((parseFloat(montoRecibido) || 0) * 100) / 100;
  const diferencia = Math.round((monto - totalExacto) * 100) / 100;
  const montoExacto = monto === totalExacto;
  const pideDocumento = tipoComprobante !== 'ticket';
  const digitosDocumento = tipoComprobante === 'factura' ? 11 : 8;
  const documentoValido =
    !pideDocumento || documento.length === digitosDocumento;
  const puedeCobrar =
    documentoValido &&
    (metodoPago === 'tarjeta' ||
      (montoRecibido.trim() !== '' && montoExacto));

  const cambiarComprobante = (valor: 'ticket' | 'boleta' | 'factura') => {
    setTipoComprobante(valor);
    setDocumento('');
  };

  const handleConfirmar = () => {
    if (!puedeCobrar) return;

    onConfirmar({
      cliente_id: null,
      nombre_cliente: tipoComprobante === 'ticket' ? cliente : '',
      documento_cliente: pideDocumento ? documento : null,
      tipo_comprobante: tipoComprobante,
      metodo_pago: metodoPago,
      monto_recibido: metodoPago === 'efectivo' ? monto : totalExacto,
    });
    setCliente('');
    setDocumento('');
    setMontoRecibido('');
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-md">
        <DialogHeader>
          <DialogTitle>Cobrar cuenta</DialogTitle>
        </DialogHeader>

        <div className="flex flex-col gap-4">
          {/* Total */}
          <div className="rounded-lg bg-muted p-4 text-center">
            <p className="text-xs text-muted-foreground">Total a cobrar</p>
            <p className="text-2xl font-bold text-primary">{formatSoles(total)}</p>
          </div>

          {/* Tipo comprobante: determina si se pide nombre, DNI o RUC */}
          <div className="flex flex-col gap-2">
            <Label>Tipo de comprobante</Label>
            <Select value={tipoComprobante} onValueChange={(v) => cambiarComprobante(v as 'ticket' | 'boleta' | 'factura')}>
              <SelectTrigger>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="ticket">Ticket</SelectItem>
                <SelectItem value="boleta">Boleta</SelectItem>
                <SelectItem value="factura">Factura</SelectItem>
              </SelectContent>
            </Select>
          </div>

          {/* Para ticket se pide nombre; para boleta DNI y para factura RUC. */}
          {tipoComprobante === 'ticket' ? (
            <div className="flex flex-col gap-2">
              <Label htmlFor="cliente" className="flex items-center gap-2">
                <User className="size-4" aria-hidden />
                Nombre del cliente (opcional)
              </Label>
              <Input
                id="cliente"
                value={cliente}
                onChange={(e) => setCliente(e.target.value)}
                placeholder="Nombre del cliente"
              />
            </div>
          ) : (
            <div className="flex flex-col gap-2">
              <Label htmlFor="documento" className="flex items-center gap-2">
                <User className="size-4" aria-hidden />
                {tipoComprobante === 'boleta'
                  ? 'DNI del cliente'
                  : 'RUC del cliente'}
              </Label>
              <Input
                id="documento"
                inputMode="numeric"
                autoComplete="off"
                maxLength={digitosDocumento}
                value={documento}
                onChange={(e) =>
                  setDocumento(
                    e.target.value.replace(/\D/g, '').slice(0, digitosDocumento),
                  )
                }
                placeholder={tipoComprobante === 'boleta' ? '12345678' : '20123456789'}
                aria-invalid={!documentoValido}
                aria-describedby="documento-ayuda"
              />
              <p
                id="documento-ayuda"
                className={cn(
                  'text-sm',
                  documento === ''
                    ? 'text-muted-foreground'
                    : documentoValido
                      ? 'text-success'
                      : 'text-warning',
                )}
              >
                {documento === ''
                  ? `Ingresa el ${tipoComprobante === 'boleta' ? 'DNI' : 'RUC'} (${digitosDocumento} dígitos).`
                  : documentoValido
                    ? 'Documento válido.'
                    : `El ${tipoComprobante === 'boleta' ? 'DNI' : 'RUC'} debe tener ${digitosDocumento} dígitos.`}
              </p>
            </div>
          )}

          {/* Método pago */}
          <div className="flex flex-col gap-2">
            <Label>Método de pago</Label>
            <div className="grid grid-cols-2 gap-2">
              <Button
                type="button"
                variant={metodoPago === 'efectivo' ? 'default' : 'outline'}
                onClick={() => setMetodoPago('efectivo')}
                className="justify-start"
              >
                <Banknote className="mr-2 size-4" aria-hidden />
                Efectivo
              </Button>
              <Button
                type="button"
                variant={metodoPago === 'tarjeta' ? 'default' : 'outline'}
                onClick={() => setMetodoPago('tarjeta')}
                className="justify-start"
              >
                <CreditCard className="mr-2 size-4" aria-hidden />
                Tarjeta
              </Button>
            </div>
          </div>

          {/* Monto recibido (solo efectivo) */}
          {metodoPago === 'efectivo' && (
            <div className="flex flex-col gap-2">
              <Label htmlFor="monto-recibido">Monto recibido</Label>
              <Input
                id="monto-recibido"
                type="number"
                min={0}
                max={totalExacto}
                step="0.01"
                value={montoRecibido}
                onChange={(e) => setMontoRecibido(e.target.value)}
                placeholder="0.00"
                aria-invalid={
                  montoRecibido.trim() !== '' && !montoExacto
                }
                aria-describedby="monto-ayuda"
              />
              <p
                id="monto-ayuda"
                className={cn(
                  'text-sm',
                  montoRecibido.trim() === ''
                    ? 'text-muted-foreground'
                    : montoExacto
                      ? 'text-success'
                      : 'text-warning',
                )}
              >
                {montoRecibido.trim() === ''
                  ? `Ingresa exactamente ${formatSoles(totalExacto)}.`
                  : montoExacto
                    ? 'Monto exacto. No se genera vuelto.'
                    : diferencia < 0
                      ? `Falta ${formatSoles(Math.abs(diferencia))}. Debe ser exactamente ${formatSoles(totalExacto)}.`
                      : `Excede en ${formatSoles(diferencia)}. Debe ser exactamente ${formatSoles(totalExacto)}.`}
              </p>
            </div>
          )}
        </div>

        <DialogFooter>
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={cargando}>
            Cancelar
          </Button>
          <Button type="button" onClick={handleConfirmar} disabled={!puedeCobrar || cargando}>
            {cargando ? 'Procesando...' : 'Confirmar cobro'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
