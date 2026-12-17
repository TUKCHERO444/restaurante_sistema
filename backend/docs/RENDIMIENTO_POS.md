# Rendimiento del POS (toma de pedido)

Análisis del flujo "clic en producto → aparece en la orden de la mesa" y de
las optimizaciones aplicadas.

## Diagnóstico

Medición sobre el backend local (`GET /api/v1/health` como referencia de
arranque de Laravel):

| Petición | Tiempo | Tamaño |
|---|---|---|
| `GET /health` (solo arranque) | ~0.22 s | 79 B |
| `POST /pos/pedido/{mesa}/agregar` | ~0.26 s | variable |
| `GET /pos/mesa/{mesa}` (estado completo) | ~0.30 s | 23.180 B |

Conclusiones:

1. **Cada clic hacía dos peticiones**: el `POST` de agregar y, al terminar,
   `invalidateQueries` disparaba un `GET` completo del estado de la mesa.
   En local eso suma ~0.56 s solo de servidor; en el navegador y con el
   servidor de desarrollo se percibía como 1–2 s.
2. **El `GET` arrastraba todas las mesas libres** (101 mesas), aunque solo se
   usan al abrir el diálogo "Mover mesa": 23 KB por actualización.
3. **El arranque de Laravel domina el tiempo**: incluso `/health` tarda
   ~0.22 s. Las consultas a MySQL son menores (202 pedidos, 524 líneas).
4. El frontend no actualizaba la UI hasta recibir la respuesta del servidor.

## Cambios aplicados

### 1. Actualización optimista (percepción instantánea)

`frontend/src/pages/PosPedidoPage.tsx`:

- Al hacer clic, la línea se agrega o su cantidad se incrementa **antes** de
  que responda el servidor, aplicando la misma regla que el backend (mismo
  producto, mismo precio y sin nota).
- Si la petición falla (stock, límite 999, red), se restaura el estado
  anterior y se muestra el mensaje real.
- También son optimistas los botones `+`/`−` de cantidad y el borrado de
  líneas.

### 2. Una sola petición por clic

La respuesta del `POST` ya trae el pedido completo. Ahora se escribe
directamente en la caché de TanStack Query con `setQueryData`, en lugar de
invalidar y volver a pedir `GET /pos/mesa/{mesa}`.

### 3. Mesas libres bajo demanda

- `GET /pos/mesa/{mesa}` ya no incluye `mesasLibres`.
- Nueva ruta `GET /pos/mesa/{mesa}/mesas-libres`, consultada solo al abrir el
  diálogo "Mover mesa".

Resultado medido: la respuesta que se usa en cada clic pasó de **23.180 B a
1.625 B (-93 %)**.

### 4. Respuestas más livianas

Los detalles del pedido ahora incluyen solo los campos del producto que usa el
carrito (`id`, `nombre`, `precio`, `imagen`), en lugar del producto completo.

### 5. Índice de base de datos

Migración `2026_10_31_001500_add_pos_index_to_pedidos_table`:

```sql
CREATE INDEX pedidos_mesa_id_estado_index ON pedidos (mesa_id, estado);
```

Acelera la búsqueda del pedido pendiente de una mesa y el mapa de mesas a
medida que crece el histórico.

## Cómo verificar la mejora

1. Abre las DevTools → pestaña **Network**.
2. Haz clic en un producto.
3. Debe aparecer **una sola** petición `POST .../agregar` y **ningún** `GET
   /pos/mesa/...` posterior.
4. La línea aparece en el carrito de inmediato; si el backend tarda, la
   petición sigue en segundo plano.

## Recomendaciones de entorno (no aplicadas al código)

### OPcache (mayor impacto en local)

XAMPP tiene OPcache desactivado. En `C:\xampp\php\php.ini`:

```ini
; línea ~964
zend_extension=opcache

; línea ~1802
opcache.enable=1

; línea ~1805
opcache.enable_cli=1
```

Reinicia el servidor (`php artisan serve`). Medición con el servidor PHP
directo: **~115 ms → ~25 ms por petición** (≈4,6× más rápido).

> `php artisan serve` lanza un proceso hijo que no hereda flags `-d`; por eso
> OPcache debe activarse en `php.ini`, no en la línea de comandos.

### Producción

- `php artisan optimize` (config, rutas y vistas en caché).
- Servir con nginx/Apache + PHP-FPM (o Laravel Herd), no con
  `php artisan serve` (atiende una petición a la vez).
- Mantener `APP_DEBUG=false`.

### Futuro

- Sincronización entre varias terminales (cocina/caja) mediante polling
  selectivo o eventos; hoy el mapa de mesas ya se refresca cada 5 s.
- Precargar categorías/productos al entrar al POS (ya se cachean 30 s con
  TanStack Query).
