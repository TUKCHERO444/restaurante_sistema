# Contrato API ↔ Frontend

Guía para evitar errores **422 Unprocessable Content** al consumir la API
`/api/v1` desde el frontend.

## Regla de oro

> El cliente envía **solo lo que captura el usuario**.
> El servidor deriva la identidad, las fechas, los estados, los totales y
> los correlativos a partir del usuario autenticado y de la base de datos.

Si un campo se puede obtener del contexto (`auth()->user()`, `now()`, la caja
abierta, una serie activa) **no debe ser `required` en la validación ni
enviarse desde el frontend**.

## Campos que nunca envía el cliente

| Campo | Origen en el servidor |
|---|---|
| `usuario_id` | `$request->user()->id` |
| `caja_id` | Caja abierta del usuario autenticado |
| `apertura_en`, `cierre_en`, `fecha_generacion` | `now()` |
| `estado` inicial | Valor de negocio (`abierta`, `pendiente`, etc.) |
| `monto_esperado`, `diferencia`, `vuelto` | Cálculo del servidor |
| `serie`, `correlativo` | Serie activa + `SerieDocumento::siguiente()` |
| `identificador` | Formato generado (p. ej. `RC-AAAAMMDD-N`) |
| `stock_anterior`, `stock_nuevo` | Lectura y actualización del producto |
| `subtotal`, `igv`, `total` de notas/resúmenes | Datos del pedido o boletas |

## Endpoints con lógica de negocio

| Método y ruta | Payload del cliente | Derivado en el servidor | Errores 422 esperados |
|---|---|---|---|
| `POST /cajas` | `monto_apertura`, `notas?` | `usuario_id`, `apertura_en`, `estado` | Ya tiene una caja abierta |
| `POST /cajas/{caja}/cerrar` | `monto_cierre`, `notas?` | `cierre_en`, `monto_esperado`, `diferencia`, `estado` | Caja ya cerrada |
| `POST /pedidos` | `nombre_cliente`, `tipo_comprobante`, `metodo_pago`, `notas?`, `mesa_id?`, `cliente_id?` | `usuario_id`, `caja_id`, `estado` | Validación de campos |
| `POST /gastos` | `concepto`, `monto` | `usuario_id`, `caja_id` | No hay caja abierta |
| `POST /movimientos-inventario` | `producto_id`, `tipo`, `cantidad`, `nota?` | `usuario_id`, `stock_anterior`, `stock_nuevo`, actualización de stock | Stock insuficiente |
| `POST /notas-credito` | `pedido_id`, `codigo_motivo`, `descripcion_motivo` | `serie`, `correlativo`, `tipo_documento`, `subtotal`, `igv`, `total`, `usuario_id` | Pedido sin comprobante / sin serie activa |
| `POST /resumenes-diarios` | `fecha_referencia` | `fecha_generacion`, `correlativo`, `identificador`, totales, `usuario_id` | Sin boletas / resumen duplicado |

El resto de recursos (`clientes`, `categorias`, `productos`, `mesas`, `areas`,
`reservas`, `usuarios`, `configuraciones`, `series-documentos`) siguen siendo
CRUD y sus payloads coinciden con las reglas de validación.

## Módulo cocina (KDS)

El KDS no crea pedidos ni líneas: consume los que ya generó el POS. El cliente
solo envía la acción; el servidor deriva el estado, las fechas y el usuario.

| Método y ruta | Rol | Payload | Derivado / regla |
|---|---|---|---|
| `GET /cocina/cola?origen=` | `cocina`, `administrador` | - | Cola activa, resumen y configuración; sin precios ni costos |
| `POST /cocina/detalle/{id}/iniciar` | `cocina`, `administrador` | - | `en_cocina`, `inicio_en`, evento; idempotente |
| `POST /cocina/detalle/{id}/preparado` | `cocina`, `administrador` | - | `preparado`, `preparado_en`, `preparado_por_id`, evento |
| `POST /cocina/detalle/{id}/prioridad` | `cocina`, `administrador` | `prioridad` (`0`/`1`) | Orden de la cola por prioridad y antigüedad |
| `POST /cocina/pedido/{id}/iniciar` | `cocina`, `administrador` | - | Solo líneas elegibles; responde `actualizados`/`omitidos` |
| `POST /cocina/pedido/{id}/preparado` | `cocina`, `administrador` | - | Solo líneas elegibles; responde `actualizados`/`omitidos` |
| `POST /pos/detalle/{id}/entregar` | `mozo`, `administrador` | - | `servido`, `servido_en`, `servido_por_id`, evento |
| `POST /pos/pedido/{id}/entregar` | `mozo`, `administrador` | - | Solo líneas `preparado`; omite el resto |

Reglas de cobro: `POST /pos/pedido/{id}/cobrar` y
`POST /pedidos/{id}/checkout` responden `422` con
`detalles_pendientes` si alguna línea no está en `servido`.

Permisos: `cocina` no puede marcar `servido`; `mozo` no puede iniciar ni marcar
`preparado`; ambos reciben `403`. El estado nunca se envía por el CRUD genérico
de `pedido-detalles`.

## POS: borradores y envío explícito de comanda

Al agregar un producto desde el POS la línea nace en `borrador`: se guarda en el
pedido y suma al total, pero no aparece en el KDS ni emite evento de línea. El
mozo o cajero debe enviar la comanda para que cocina la reciba.

| Método y ruta | Rol | Payload | Derivado / regla |
|---|---|---|---|
| `POST /pos/pedido/{mesa}/agregar` | `mozo`, `cajero`, `administrador` | `producto_id`, `cantidad?`, `pedido_id?` | Crea o suma solo líneas `borrador`; emite `PedidoActualizado` con acción `borrador` |
| `POST /pos/pedido/{pedido}/enviar` | `mozo`, `cajero`, `administrador` | - | Pasa los `borrador` a `pendiente` con `enviado_en` y evento; responde `{ pedido, enviados }` |

Reglas:

- Agregar más unidades de un producto ya enviado crea una nueva línea
  `borrador`; no reabre ni modifica la línea que cocina está preparando.
- Las líneas `borrador` se pueden editar (cantidad, nota) y eliminar.
- `POST /pos/pedido/{id}/enviar` es idempotente: si no hay borradores responde
  `200` con `enviados: 0`.
- `POST /pos/pedido/{id}/cobrar` y `POST /pedidos/{id}/checkout` responden `422`
  mientras existan líneas `borrador` (además de las no `servido`).
- El `monto_recibido` debe coincidir **exactamente** con el total a cobrar (sin
  vuelto): un monto menor o mayor responde `422` con error en `monto_recibido`.
  En efectivo es obligatorio; en tarjeta puede omitirse (se asume el total).
- El `tipo_comprobante` determina el dato del cliente:
  - `ticket`: `nombre_cliente` opcional; `documento_cliente` no se exige.
  - `boleta`: `documento_cliente` obligatorio con DNI de 8 dígitos.
  - `factura`: `documento_cliente` obligatorio con RUC de 11 dígitos.
  Por ahora la validación es local (formato/longitud); no se consulta ninguna
  API externa de DNI/RUC.
- El KDS solo muestra líneas `pendiente`, `en_cocina` y `preparado`; los
  `borrador` quedan fuera de la cola.

## Checklist para un nuevo endpoint

1. **Validación compartida**: usa el `FormRequest` del dominio
   (`app/Http/Requests/*FormRequest.php`) en lugar de duplicar reglas en el
   controlador.
2. **Sin campos derivados en las reglas**: no pongas `required` en
   `usuario_id`, fechas de sistema, estados iniciales, correlativos ni
   columnas calculadas.
3. **Inyecta el contexto** dentro de `store()`/acción:
   ```php
   $datos['usuario_id'] = $request->user()->id;
   $datos['apertura_en'] = now();
   ```
   Hazlo **después** de validar, nunca antes: `$request->validate()` no
   conoce el `$datos` que modificas después.
4. **Acciones de negocio con ruta explícita**: `apiResource` no crea rutas
   como `/cerrar`, `/checkout` o `/cancelar`. Regístralas en
   `routes/api.php` dentro del grupo autenticado.
5. **Errores de negocio como 422 JSON** con `message` legible. El frontend
   muestra el mensaje con `mensajeError(error, 'texto por defecto')`
   (`src/lib/errors.ts`), que lee el `ApiError` normalizado por el interceptor
   de Axios.
6. **Actualiza la caché del frontend** solo con la respuesta del servidor
   (el servidor es la fuente de verdad de los campos derivados).
7. **Añade un test** en `tests/Feature/ApiContratoPayloadTest.php` que envíe
   el payload mínimo del frontend y espere `201/200`.

## Antipatrones que causaron los 422

### 1. Validar columnas obligatorias de la tabla

```php
// ❌ El frontend solo envía monto_apertura y notas
'usuario_id' => 'required|exists:usuarios,id',
'apertura_en' => 'required|date',
```

```php
// ✅ El servidor los deriva
'usuario_id' => $request->user()->id,
'apertura_en' => now(),
```

### 2. Inyectar el usuario después de validar

```php
// ❌ La regla exige usuario_id y falla antes de la inyección
$datos = $request->validate(['usuario_id' => 'required|exists:usuarios,id']);
$datos['usuario_id'] = $request->user()->id;
```

```php
// ✅ La regla no pide usuario_id
$datos = $request->validate(['nombre_cliente' => 'nullable|string']);
$datos['usuario_id'] = $request->user()->id;
```

### 3. Asumir que `apiResource` crea acciones de negocio

`POST /cajas/{id}/cerrar` no existe solo por declarar `apiResource('cajas')`.
Debe registrarse explícitamente y apuntar al método que calcula el cierre.

### 4. Confiar en serie/correlativo del cliente

El correlativo debe reservarse de forma atómica en el servidor con
`SerieDocumento::siguiente($serie)`. Enviarlo desde el navegador permite
duplicados y saltos.

## FormData: imágenes y booleanos

Los formularios que suben archivos usan `multipart/form-data`. Dos reglas
evitan 422 en ese modo:

| Campo | Forma correcta | Forma que falla |
|---|---|---|
| Imagen | `formData.append('imagen', file)` | Enviar una cadena/URL |
| Booleano | `formData.append('activo', valor ? '1' : '0')` | `String(true)` → `"true"` |

Notas:

- La regla `boolean` de Laravel acepta `true`/`false`, `1`, `0`, `"1"` y
  `"0"`, pero **no** las cadenas `"true"`/`"false"`. Los `FormRequest` de
  Categorías y Productos normalizan esos textos en `prepareForValidation()`
  mediante `Concerns\NormalizaBooleanos`, como defensa adicional.
- La regla `image` valida un archivo subido, no una ruta. Si la columna de la
  tabla es una ruta (`imagen`), el controlador guarda el archivo en el disco
  `public` y persiste la ruta devuelta por `store()`.
- Al reemplazar o eliminar una imagen, borra también el archivo anterior con
  `Storage::disk('public')->delete($ruta)`.

## Líneas de pedido: sumar cantidad, no duplicar

Al agregar un producto que **ya está** en la orden, el servidor incrementa la
cantidad de esa línea en lugar de crear otra. En el POS solo se fusiona con
líneas que siguen en `borrador`; en la API de pedidos la regla es general:

| Caso | Resultado |
|---|---|
| Mismo producto, mismo precio, sin nota | Se suma la cantidad en la línea existente (en el POS, solo si está en `borrador`) |
| Mismo producto con nota de cocina | Se crea una línea aparte (la nota aplica solo a esa preparación) |
| La suma supera 999 unidades | 422 `La cantidad máxima por producto es 999.` |
| La suma supera el stock disponible | 422 `Stock insuficiente: solo quedan N unidades.` |

`POST /pedidos/{pedido}/detalles` responde **201** cuando crea la línea y
**200** cuando suma a una existente. El POS siempre responde 200 porque
devuelve el pedido completo actualizado.

## Mensajes de error en el frontend

El interceptor de `src/lib/api.ts` convierte los errores de Axios en `ApiError`
(`{ message, status, code, details }`). Por eso `error.response.data.message`
ya **no existe** en los componentes. Usa siempre:

```ts
import { mensajeError } from '../lib/errors';

onError: (error) => {
  toast.error(mensajeError(error, 'Error al guardar'));
},
```

Esto es lo que permite mostrar los mensajes de negocio del backend (por
ejemplo “Ya tiene una caja abierta…” o “No se puede eliminar: la categoría
tiene productos asociados.”).

## Los 422 no siempre son errores de validación

Hay dos clases de 422 y el frontend debe tratarlas distinto:

| Tipo | Cuerpo | Ejemplo |
|---|---|---|
| Validación | `{ message, errors: { campo: [...] } }` | Falta `monto_apertura` |
| Regla de negocio | `{ message }` | `Ya tiene una caja abierta. Ciérrela antes de abrir otra.` |

Antes de ofrecer una acción, la UI debe consultar el estado que la habilita:

- En **Cajas**, si el listado trae una caja `abierta` del usuario actual, se
  muestra un aviso con la fecha de apertura y el botón **Cerrar caja**, y se
  oculta **Abrir caja**. El listado de la API ordena por `apertura_en`
  descendente para que el turno activo nunca quede en otra página.
- En **Gastos**, la acción depende de tener una caja abierta; el backend
  devuelve un mensaje de negocio claro si no existe.

## Cómo comprobar que no vuelve a ocurrir

```bash
# Rutas realmente registradas (incluye acciones como /cerrar)
php artisan route:list --path=api/v1

# Tests de contrato (payload mínimo del frontend)
php artisan test --filter=ApiContratoPayloadTest

# Suite completa
php artisan test
```

Si un test de contrato falla con 422, revisa primero si la regla de validación
está pidiendo un campo que el servidor debería derivar.

## Historial de esta corrección

| Módulo | Problema | Solución |
|---|---|---|
| Cajas (apertura) | API exigía `usuario_id` y `apertura_en` | Se derivan del usuario y `now()`; guard de doble apertura |
| Cajas (listado/UI) | El turno abierto quedaba oculto por la paginación | Orden descendente + aviso y botón de cierre en la página |
| Cajas (cierre) | Ruta `/cajas/{id}/cerrar` inexistente | Ruta registrada + cálculo de esperado/diferencia |
| Pedidos | `usuario_id` requerido antes de inyectarse | Regla eliminada; el servidor lo asigna |
| Gastos | `usuario_id` requerido | Se deriva; se ata a la caja abierta |
| Inventario | `usuario_id` y stock requeridos | Se derivan; stock calculado en transacción |
| Notas de crédito | `serie` y `correlativo` requeridos | Se generan desde la serie activa |
| Resúmenes diarios | Campos generados requeridos | Se calculan desde las boletas del día |
| Categorías | `imagen` validada como texto y `activo="true"` | `FormRequest` + archivo en disco público + normalización de booleanos |
| Productos | Mismo problema latente de imagen/booleanos | Mismo `FormRequest`, subida de imagen y acciones `toggle`/`adjust`/`syncIngredientes` |
| Frontend (global) | Se leía `error.response.data.message`, inexistente tras el interceptor | Helper `mensajeError()` sobre el `ApiError` normalizado |
| POS / detalle de pedidos | Cada clic creaba una línea duplicada del mismo producto | Se busca la línea pendiente y se suma la cantidad; stock y tope 999 validados |
