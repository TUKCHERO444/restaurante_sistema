# Refactor: Separación de Productos e Platos

## Objetivo

Separar en el sistema restauranero la información de **platos vendibles** de la
información de **insumos / productos de inventario**.

- Antes: `productos` se usaba tanto para platos como para insumos.
- Ahora:
  - `platos` representa los platos que se venden.
  - `productos` representa los insumos / insumos de cocina.
  - Las recetas se guardan en `plato_ingredientes`.

---

## Tablas creadas

### `platos`

| Campo | Tipo | Descripción |
|---|---:|---|
| `id` | `bigint unsigned` PK | Identificador del plato. |
| `categoria_id` | `bigint unsigned` nullable FK → `categorias.id` | Categoría opcional. |
| `nombre` | `string` | Nombre del plato. |
| `precio_venta` | `decimal(10,2)` | Precio de venta. |
| `imagen` | `string` nullable | Ruta de imagen. |
| `activo` | `boolean` | Disponible en el POS. |
| `creado_en` / `actualizado_en` | `timestamp` nullable | Auditoría / migración. |

### `plato_ingredientes`

| Campo | Tipo | Descripción |
|---|---:|---|
| `plato_id` | `bigint unsigned` PK/FK → `platos.id` | Plato dueño de la receta. |
| `producto_id` | `bigint unsigned` FK → `productos.id` | Insumo usado en la receta. |
| `cantidad` | `decimal(10,2)` | Cantidad requerida. |
| `creado_en` / `actualizado_en` | `timestamp` nullable | Auditoría / migración. |

---

## Migraciones

1. `2026_11_01_000100_create_platos_table.php`
   - Crea `platos`.
   - Copia a `platos` los productos con `vendible = true`.

2. `2026_11_01_000200_create_plato_ingredientes_table.php`
   - Crea `plato_ingredientes`.
   - Copia recetas desde `producto_ingredientes`.
   - Elimina la tabla anterior.

3. `2026_11_01_000300_add_plato_id_to_pedido_detalles_table.php`
   - Agrega `plato_id` nullable a `pedido_detalles`.
   - Hace backfill desde `producto_id`.
   - Nulea referencias ya migradas.
   - Elimina productos vendibles.

---

## Lógica de funcionamiento

### POS

- El POS consulta platos activos a través de `POST /api/v1/pos/categorias`.
- El alta de plato usa `POST /api/v1/pos/pedido/{mesa}/agregar` con `plato_id`.
- Si el plato ya está en el borrador, suma cantidad.
- Si no, crea línea en `borrador`.
- La comanda se envía a cocina con `POST /api/v1/pos/pedido/{pedido}/enviar`.

### Cobro / checkout

- No descuenta stock para platos.
- Calcula totales, descuento, propina e IGV.
- Valida monto recibido exacto.
- Genera comprobante cuando corresponde.

### KDS / cocina

- Las líneas se relacionan con plato mediante `plato_id`.
- `LineaCocinaResource` expone `plato.id` y `plato.nombre`.
- `LineaEstadoService` y `ColaCocinaService` consumen la relación `plato`.

### Insumos

- `productos` deja de venderse.
- Se fuerza `vendible = false`.
- Se usan como insumos para recetas y control de stock.

---

## Cambios asociados

### Backend

- `Plato`, `PlatoController`, `PlatoFormRequest`.
- `PosController`, `PedidoController`, `PedidoDetalleController`.
- `CocinaController`, `LineaCocinaResource`, servicios KDS.
- Rutas `platos` y acciones POS renombradas.

### Frontend

- Tipos `Plato`, `PedidoDetalle.plato`, `CocinaPlato`, `CarritoLinea.plato`.
- Servicios POS: `categoriasConPlatos`, `agregarPlato`.
- Páginas/componentes: POS, carrito, cocina, pedidos, productos.

### Tests

- Actualizados contrato, POS, checkout, KDS, broadcast, cobros y esquema.

---

## Verificación

- `php artisan migrate:fresh --seed` OK.
- Tests relevantes OK.
- Frontend typecheck/build OK.

---

## Estado actual

- La suite quedó completa en el alcance refactorizado.
- Los cambios sobre `productos` e `platos` están documentados en este archivo.
