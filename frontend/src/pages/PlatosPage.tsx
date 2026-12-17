import { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { Plus, Pencil, Trash2, Power } from 'lucide-react';
import { toast } from 'sonner';
import { platosService } from '../services/platos.service';
import { categoriasService } from '../services/categorias.service';
import { DataTable } from '../components/DataTable';
import { PageHeader } from '../components/PageHeader';
import { Button } from '../components/ui/button';
import { ConfirmDialog } from '../components/ConfirmDialog';
import { InputField, SelectField } from '../components/FormField';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '../components/ui/dialog';
import { Switch } from '../components/ui/switch';
import { Label } from '../components/ui/label';
import { Badge } from '../components/ui/badge';
import type { Categoria, Plato } from '../types';
import { mensajeError } from '../lib/errors';

export function PlatosPage() {
  const queryClient = useQueryClient();
  const [dialogOpen, setDialogOpen] = useState(false);
  const [editing, setEditing] = useState<Plato | null>(null);
  const [deleteTarget, setDeleteTarget] = useState<Plato | null>(null);
  const [form, setForm] = useState({
    categoria_id: '',
    nombre: '',
    precio_venta: '',
    imagen: null as File | null,
    activo: true,
  });
  const [errors, setErrors] = useState<Record<string, string>>({});

  const { data, isLoading } = useQuery({
    queryKey: ['platos'],
    queryFn: () => platosService.getAll(),
  });

  const { data: categoriasData } = useQuery({
    queryKey: ['categorias'],
    queryFn: () => categoriasService.getAll(),
  });

  const createMutation = useMutation({
    mutationFn: (data: FormData) => platosService.create(data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['platos'] });
      toast.success('Plato creado exitosamente');
      closeDialog();
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'Error al crear plato'));
    },
  });

  const updateMutation = useMutation({
    mutationFn: ({ id, data }: { id: number; data: FormData }) => platosService.update(id, data),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['platos'] });
      toast.success('Plato actualizado exitosamente');
      closeDialog();
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'Error al actualizar plato'));
    },
  });

  const deleteMutation = useMutation({
    mutationFn: (id: number) => platosService.delete(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['platos'] });
      toast.success('Plato eliminado exitosamente');
      setDeleteTarget(null);
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'Error al eliminar plato'));
    },
  });

  const toggleMutation = useMutation({
    mutationFn: (id: number) => platosService.toggle(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['platos'] });
      toast.success('Estado del plato actualizado');
    },
    onError: (error) => {
      toast.error(mensajeError(error, 'Error al actualizar estado'));
    },
  });

  const openCreate = () => {
    setEditing(null);
    setForm({
      categoria_id: '',
      nombre: '',
      precio_venta: '',
      imagen: null,
      activo: true,
    });
    setErrors({});
    setDialogOpen(true);
  };

  const openEdit = (plato: Plato) => {
    setEditing(plato);
    setForm({
      categoria_id: plato.categoria_id ? String(plato.categoria_id) : '',
      nombre: plato.nombre,
      precio_venta: String(plato.precio_venta),
      imagen: null,
      activo: plato.activo,
    });
    setErrors({});
    setDialogOpen(true);
  };

  const closeDialog = () => {
    setDialogOpen(false);
    setEditing(null);
    setForm({
      categoria_id: '',
      nombre: '',
      precio_venta: '',
      imagen: null,
      activo: true,
    });
    setErrors({});
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    const newErrors: Record<string, string> = {};
    if (!form.categoria_id) newErrors.categoria_id = 'La categoría es obligatoria';
    if (!form.nombre.trim()) newErrors.nombre = 'El nombre es obligatorio';
    if (!form.precio_venta || Number(form.precio_venta) <= 0) newErrors.precio_venta = 'Precio de venta obligatorio';
    setErrors(newErrors);
    if (Object.keys(newErrors).length > 0) return;

    const formData = new FormData();
    formData.append('categoria_id', form.categoria_id);
    formData.append('nombre', form.nombre);
    formData.append('precio_venta', form.precio_venta);
    formData.append('activo', form.activo ? '1' : '0');
    if (form.imagen) formData.append('imagen', form.imagen);

    if (editing) {
      updateMutation.mutate({ id: editing.id, data: formData });
    } else {
      createMutation.mutate(formData);
    }
  };

  const platos = data?.data ?? [];
  const categorias = (categoriasData?.data ?? []) as Categoria[];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Platos"
        description="Catálogo de platos vendibles"
        breadcrumbs={[{ label: 'Inicio', href: '/' }, { label: 'Platos' }]}
        actions={<Button onClick={openCreate}><Plus className="mr-2 h-4 w-4" />Nuevo plato</Button>}
      />

      <DataTable
        data={platos}
        loading={isLoading}
        searchPlaceholder="Buscar plato"
        searchKeys={['nombre']}
        emptyMessage="No hay platos registrados"
        emptyAction={<Button onClick={openCreate}><Plus className="mr-2 h-4 w-4" />Crear plato</Button>}
        columns={[
          { key: 'id', header: 'ID', className: 'w-16' },
          { key: 'nombre', header: 'Nombre', sortable: true },
          {
            key: 'categoria_id',
            header: 'Categoría',
            render: (plato: Plato) => plato.categoria?.nombre ?? '-',
          },
          {
            key: 'precio_venta',
            header: 'Precio venta',
            className: 'text-right',
            render: (plato: Plato) => <span className="font-mono">S/ {Number(plato.precio_venta).toFixed(2)}</span>,
          },
          {
            key: 'activo',
            header: 'Estado',
            render: (plato: Plato) => (
              <div className="flex items-center gap-2">
                <Button
                  variant="ghost"
                  size="icon"
                  onClick={() => toggleMutation.mutate(plato.id)}
                >
                  <Power className={`h-4 w-4 ${plato.activo ? 'text-success' : 'text-muted-foreground'}`} />
                </Button>
                {plato.activo ? <Badge variant="secondary">Activo</Badge> : <Badge variant="secondary">Inactivo</Badge>}
              </div>
            ),
          },
          {
            key: 'acciones',
            header: 'Acciones',
            className: 'w-24 text-right',
            render: (plato: Plato) => (
              <div className="flex justify-end gap-1">
                <Button variant="ghost" size="icon" onClick={() => openEdit(plato)}>
                  <Pencil className="h-4 w-4" />
                </Button>
                <Button variant="ghost" size="icon" onClick={() => setDeleteTarget(plato)}>
                  <Trash2 className="h-4 w-4 text-destructive" />
                </Button>
              </div>
            ),
          },
        ]}
      />

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="max-w-2xl">
          <DialogHeader>
            <DialogTitle>{editing ? 'Editar plato' : 'Nuevo plato'}</DialogTitle>
          </DialogHeader>
          <form onSubmit={handleSubmit} className="space-y-4">
            <div className="grid grid-cols-2 gap-4">
              <SelectField
                label="Categoría"
                value={form.categoria_id}
                onValueChange={(v) => setForm({ ...form, categoria_id: v })}
                error={errors.categoria_id}
                required
                options={categorias.map((c) => ({ value: String(c.id), label: c.nombre }))}
              />
              <InputField
                label="Nombre"
                value={form.nombre}
                onChange={(e) => setForm({ ...form, nombre: e.target.value })}
                error={errors.nombre}
                required
              />
            </div>
            <InputField
              label="Precio de venta"
              type="number"
              step="0.01"
              min="0"
              value={form.precio_venta}
              onChange={(e) => setForm({ ...form, precio_venta: e.target.value })}
              error={errors.precio_venta}
              required
            />
            <div className="space-y-2">
              <Label>Imagen</Label>
              <input
                type="file"
                accept="image/jpeg,image/png"
                onChange={(e) => setForm({ ...form, imagen: e.target.files?.[0] ?? null })}
                className="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
              />
            </div>
            <div className="flex items-center gap-2">
              <Switch checked={form.activo} onCheckedChange={(v: boolean) => setForm({ ...form, activo: v })} />
              <Label>Activo</Label>
            </div>
            <DialogFooter>
              <Button type="button" variant="outline" onClick={closeDialog}>Cancelar</Button>
              <Button type="submit" disabled={createMutation.isPending || updateMutation.isPending}>
                {editing ? 'Actualizar' : 'Crear'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <ConfirmDialog
        open={!!deleteTarget}
        onOpenChange={(open) => !open && setDeleteTarget(null)}
        title="Eliminar plato"
        description={`¿Está seguro de eliminar el plato "${deleteTarget?.nombre}"? Esta acción no se puede deshacer.`}
        onConfirm={() => deleteTarget && deleteMutation.mutate(deleteTarget.id)}
        loading={deleteMutation.isPending}
      />
    </div>
  );
}
