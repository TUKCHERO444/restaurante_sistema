# Requisitos — Módulo KDS (Kitchen Display System)

**Proyecto:** Sistema de Restaurante (POS + Gestión + Facturación)
**Arquitectura actual:** `frontend/` React 19 + Vite + TanStack Query · `backend/` Laravel 12 API + Sanctum · MySQL
**Fecha:** 2026-10-31
**Estado:** Documento de requisitos (previo a implementación)
**Objetivo del documento:** definir todo lo necesario para un KDS **100 % funcional en producción**, partiendo de lo que ya existe y de las referencias documentales del proyecto.

---

## 1. Resumen ejecutivo

El sistema actual **no tiene módulo de cocina**. El POS crea líneas de pedido en estado `pendiente`, pero nadie las recoge, nadie las marca en preparación y nadie avisa al mozo cuando están listas. El `RESUMEN_EJECUTIVO.md` sí describe un KDS, pero corresponde a la **versión anterior Laravel + Blade** (`KitchenController`, `/kitchen`, `resources/views/kitchen`), que ya no existe en este repositorio.

El KDS propuesto es una pantalla operativa para cocina que:

1. Recibe automáticamente las líneas que el POS agrega a los pedidos de mesa, delivery y mostrador.
2. Las presenta como **tickets** ordenados por antigüedad y prioridad.
3. Permite avanzar cada línea por una máquina de estados validada en el servidor: `pendiente → en_cocina → preparado → servido`.
4. Refleja los cambios en todas las pantallas en pocos segundos.
5. Deja trazabilidad de quién preparó y quién entregó cada plato.
6. Cierra el ciclo: cocina marca **preparado**, el mozo marca **servido** al entregar en mesa y solo entonces se habilita el cobro.

**Decisión de negocio adoptada:** `preparado` significa “listo en cocina, esperando ser retirado”; `servido` significa **entregado en la mesa**. Un pedido **no puede cobrarse** mientras tenga líneas que no estén en `servido`.

El alcance mínimo (MVP) es **una estación de cocina**, polling cada 5 segundos y operación con roles `cocina` y `mozo`. La versión completa agrega **múltiples estaciones (cocina/barra), impresión de comanda, prioridades, métricas y tiempo real por WebSocket**.

---

## 2. Objetivo y alcance

### 2.1 Objetivos

| ID | Objetivo | Métrica de éxito |
|---|---|---|
| O-01 | Digitalizar la comanda: eliminar el papel como fuente de verdad | 100 % de las líneas del POS visibles en el KDS |
| O-02 | Reducir el tiempo de respuesta de cocina | Tiempo medio de preparación medible y visible |
| O-03 | Evitar platos perdidos u olvidados | 0 líneas activas sin responsable después de X minutos |
| O-04 | Avisar al salón cuando un plato está preparado | El POS muestra el estado `preparado` y habilita la entrega |
| O-05 | Trazar la operación | Cada transición registra usuario, fecha y estado anterior |
| O-06 | Impedir cobros con platos no entregados | El checkout responde 422 si queda una línea sin `servido` |

### 2.2 Dentro del alcance

- Cola de cocina en tiempo casi real (polling).
- Tickets agrupados por pedido, con mesa/área u origen.
- Estados por línea: `pendiente → en_cocina → preparado → servido`.
- Acciones de cocina: iniciar y marcar preparado (individuales y por ticket).
- Acción de salón: marcar entregado en mesa (mozo/admin), que pasa la línea a `servido`.
- Bloqueo de cobro hasta que todas las líneas estén `servido`.
- Notas de cocina destacadas (alergias, “sin cebolla”, término de cocción).
- Cronómetro por línea y semáforo de demora.
- Prioridad manual de un ticket.
- Filtro por estación (fase 2) y por origen (mesa/delivery/mostrador).
- Autenticación y autorización por rol.
- Auditoría de transiciones.
- Actualización del estado en el POS.
- Sonido/aviso visual de ticket nuevo.
- Modo pantalla completa para monitor o tablet de cocina.

### 2.3 Fuera del alcance (v1)

- Costeo, precios o información fiscal en la pantalla de cocina.
- Gestión de recetas o descuento de inventario (ocurre en el checkout, no en cocina).
- División de cuenta (`split`).
- Impresión fiscal / SUNAT.
- Gestión de meseros o asignación de turnos.
- KDS para clientes (pantalla pública).
- Aplicación móvil nativa.

---

## 3. Concepto global de un KDS

Un **KDS (Kitchen Display System)** reemplaza la comanda impresa por una pantalla que muestra el trabajo pendiente de cocina. Sus principios universales:

1. **La comanda es un ticket, no una línea suelta.** El cocinero ve el conjunto (“Mesa 7: 2 lomos, 1 ensalada”) y no pierde el contexto.
2. **Orden FIFO con excepciones.** Lo más antiguo primero; un plato urgente puede subir de prioridad.
3. **Una acción, un estado.** El cocinero no edita datos: solo declara “empecé” o “está preparado”. El servidor decide si la transición es válida.
4. **El estado vive en el servidor.** Varias pantallas pueden ver la misma cola; la última acción válida gana y las demás se sincronizan.
5. **Trazabilidad.** Quién inició, quién preparó y quién entregó, con fecha y hora. Sin esto no hay métricas ni responsabilidad.
6. **El tiempo es visible.** Un plato que espera 20 minutos debe verse distinto de uno que espera 2.
7. **La pantalla no debe interrumpir al cocinero.** Nada de recargas completas, pérdida de scroll o botones que se mueven bajo el dedo.
8. **Cocina y salón están conectados.** Marcar “preparado” solo sirve si el mozo lo ve y confirma la entrega.
9. **Una sola fuente de verdad.** El KDS no duplica pedidos ni crea líneas: consume las que el POS ya generó.
10. **Degradación elegante.** Si se cae la red, la pantalla avisa y reintenta; no muestra datos falsos.
11. **El cobro espera a la entrega.** La venta se cierra cuando el plato llegó a la mesa, no cuando salió de cocina.

Flujo conceptual:

```text
POS (mozo)                 KDS (cocina)                    POS (mozo)              Caja
──────────                 ────────────                    ──────────              ────
Agrega producto  ──────►  Ticket pendiente
                           │
                           ├─ "Empezar"    ──► en_cocina
                           │
                           └─ "Preparado"  ──► preparado  ──►  Aviso "listo"
                                                               │
                                                               └─ "Entregado" ──► servido ──► Cobro
```

Regla clave: **cocina nunca marca `servido`**. Cocina termina en `preparado`; la entrega en mesa la confirma el mozo (o un administrador). El cobro permanece bloqueado hasta que todas las líneas estén `servido`.

---

## 4. Estado actual del sistema

### 4.1 Lo que ya existe

| Elemento | Ubicación | Estado |
|---|---|---|
| Estado por línea `pendiente / en_cocina / servido` | `backend/database/migrations/2026_10_17_001400_create_pedido_detalles_table.php:18` | ⚠️ Existe, pero **falta `preparado`** |
| Modelo `PedidoDetalle` con relación a pedido y producto | `backend/app/Models/PedidoDetalle.php` | ✅ Existe |
| Nota de cocina por línea (`nota`) | POS: `PosController@guardarNota` | ✅ Existe |
| Rol `cocina` | `frontend/src/types/auth.ts` y `UsuariosPage.tsx` | ✅ Existe (solo a nivel de dato) |
| POS crea líneas en `pendiente` | `PosController@agregarProducto` | ✅ Existe |
| Badges de estado (`en_cocina`, `servido`) | `frontend/src/components/StatusBadge.tsx` | ⚠️ Existe, falta `preparado` |
| CRUD genérico de líneas | `PedidoDetalleController` | ⚠️ Insuficiente para KDS |
| Polling en el mapa de mesas | `PosMapaPage.tsx` cada 5 s | ✅ Patrón reutilizable |
| Reverb instalado en backend | `composer.json`, `.env`, `config/broadcasting.php` | ⚠️ Configurado, sin eventos ni cliente |
| Auditoría de estados | — | ❌ No existe |
| Endpoints de cola de cocina | — | ❌ No existen |
| Página/UI de cocina | — | ❌ No existe |
| Autorización por rol en la API | — | ❌ No existe |
| Acción de entrega en mesa desde el POS | — | ❌ No existe |
| Validación de cocina en el cobro | — | ❌ No existe |

### 4.2 Brechas concretas

1. **No hay punto de entrada.** Ningún endpoint devuelve “las líneas que cocina debe preparar”.
2. **No hay transiciones de negocio.** `PUT /api/v1/pedido-detalles/{id}` acepta cualquier `estado` sin validar la secuencia, sin registrar usuario ni fecha.
3. **No hay protección por rol.** Cualquier usuario autenticado puede cambiar estados.
4. **No hay pantalla.** El router React no tiene ruta de cocina (`frontend/src/routes/router.tsx`).
5. **No hay aviso al salón.** El POS no muestra si una línea está en cocina, preparada o entregada.
6. **No hay control al editar/borrar.** `PosController@actualizarCantidad`, `guardarNota` y `eliminarLinea` permiten modificar líneas ya iniciadas o servidas.
7. **No hay métricas.** No se sabe cuánto tarda un plato ni cuántos se preparan por hora.
8. **No hay manejo de estaciones.** Todo va a una única cola implícita.
9. **El estado `servido` es ambiguo.** Hoy se usa como “terminado en cocina”; la decisión adoptada es que `servido` = entregado en mesa y que “listo en cocina” se llama `preparado`.
10. **El cobro no valida cocina.** `PosController@cobrar` y `PedidoController@checkout` completan el pedido aunque haya platos sin preparar o sin entregar.

### 4.3 Referencias documentales

| Documento | Referencia | Qué aporta |
|---|---|---|
| `backend/docs/RESUMEN_EJECUTIVO.md` | Líneas 11, 13, 100, 109, 137, 171, 196–198 | Describe el KDS legacy: FIFO, `pending/cooking/served`, auto-refresh 15 s, `/kitchen` |
| `frontend/docs/MODULO_POS.md` | §5.2 (líneas 241–259) | Comportamiento del KDS anterior: botones “Empezar”/“Listo”, filtro `pending/cooking`, nota visible |
| `backend/docs/ESQUEMA_TRADUCCION.md` | Líneas 56, 77, 103–104 | Mapeo legacy → actual: `order_details → pedido_detalles`, `kitchen → cocina`, estados |
| `backend/docs/DICCIONARIO_BASE_DATOS.md` | Roles y enums | `rol: cocina`, estados de línea |
| `backend/docs/CONTRATO_API_FRONTEND.md` | Regla de oro, 422, tests | El servidor deriva identidad, fechas y estados; errores legibles |
| `backend/docs/RENDIMIENTO_POS.md` | Diagnóstico y recomendaciones | Polling, payloads livianos, índices, OPcache |

> **Conclusión:** el resumen ejecutivo sirve como **referencia funcional** del KDS, pero no como guía de implementación: sus archivos y rutas ya no existen. Este documento traduce ese comportamiento al stack actual.

---

## 5. Actores y permisos

| Actor | Rol técnico | Puede |
|---|---|---|
| Cocinero | `cocina` | Ver cola, iniciar líneas, marcar `preparado`, marcar prioridad, imprimir comanda |
| Administrador | `administrador` | Todo lo anterior + marcar `servido` (entrega), reabrir líneas, ver auditoría, configurar estaciones y umbrales |
| Mozo | `mozo` | Ver el estado de sus pedidos en el POS y **marcar `servido`** al entregar en mesa; **no** opera la pantalla de cocina |
| Cajero | `cajero` | Cobrar **solo** pedidos con todas las líneas `servido`; ve el estado de cocina; **no** opera el KDS |

### 5.1 Requisitos de autorización

- **RA-01** Todos los endpoints `/api/v1/cocina/*` exigen `auth:sanctum`.
- **RA-02** Solo `cocina` y `administrador` pueden iniciar líneas o marcarlas `preparado`.
- **RA-03** Solo `mozo` y `administrador` pueden marcar una línea `servido` (entregada en mesa).
- **RA-04** `cajero` y `mozo` reciben `403` si intentan operar los endpoints de preparación de cocina.
- **RA-05** El frontend oculta la entrada “Cocina” a roles no autorizados y bloquea la ruta.
- **RA-06** El login redirige al rol `cocina` directamente a `/admin/cocina`.
- **RA-07** Cada transición registra el `usuario_id` autenticado; nunca se acepta desde el cliente.
- **RA-08** El cobro exige que todas las líneas del pedido estén `servido`; ni siquiera el cajero puede saltarse la regla (solo un `administrador` con una acción explícita de excepción, si se habilita).

> **Nota:** hoy la API no aplica autorización por rol. Para el KDS es obligatorio crear un middleware `rol` (o `EnsureRole`) y registrarlo. Sin esto, el módulo sería un agujero de seguridad.

---

## 6. Reglas de negocio

### 6.1 Máquina de estados

Cuatro estados. El actual `servido` cambia de significado y se inserta `preparado`:

| Estado | Significado operativo | Quién lo marca | Visible en KDS |
|---|---|---|---|
| `pendiente` | Recibido, aún no iniciado | Sistema (al agregar la línea) | Columna “Pendiente” |
| `en_cocina` | En preparación | Cocinero/admin | Columna “En cocina” |
| `preparado` | Listo en cocina, esperando que el mozo lo retire | Cocinero/admin | Columna “Preparado” |
| `servido` | **Entregado en la mesa** | Mozo/admin | No (sale del KDS; visible en el POS) |

Transiciones permitidas:

```text
                iniciar                preparado              entregar
  pendiente ─────────────► en_cocina ─────────────► preparado ─────────────► servido
      │                        │                       │
      │                        │                       └── solo mozo/admin (entrega en mesa)
      │                        └── cocina/admin
      └── cocina/admin
```

| Desde | Acción | Hacia | Quién | Resultado |
|---|---|---|---|---|
| `pendiente` | Iniciar | `en_cocina` | cocina/admin | 200 + `inicio_en` + evento |
| `en_cocina` | Iniciar | `en_cocina` | cocina/admin | 200 idempotente, sin evento duplicado |
| `en_cocina` | Marcar preparado | `preparado` | cocina/admin | 200 + `preparado_en` + evento |
| `preparado` | Marcar preparado | `preparado` | cocina/admin | 200 idempotente |
| `preparado` | Entregar | `servido` | mozo/admin | 200 + `servido_en` + `servido_por_id` + evento |
| `servido` | Entregar | `servido` | mozo/admin | 200 idempotente |
| `pendiente` | Marcar preparado | — | — | 422 “Primero debe iniciarse la preparación.” |
| `pendiente` | Entregar | — | — | 422 “El plato aún no está preparado.” |
| `en_cocina` | Entregar | — | — | 422 “El plato aún no está preparado.” |
| `servido` | Iniciar / Preparado | — | — | 422 “La línea ya fue entregada.” |
| `servido` | Reabrir (solo admin) | `preparado` | admin | 200 + evento con motivo (fase 2) |

### 6.2 Reglas transversales

- **RN-01 (servidor manda):** el cliente solo envía la acción (`iniciar`, `preparado`, `entregar`, `prioridad`). El estado, las fechas y el usuario los deriva el servidor.
- **RN-02 (idempotencia):** repetir la misma acción sobre una línea ya en el estado destino devuelve 200 y **no** duplica eventos.
- **RN-03 (concurrencia):** cada transición se ejecuta en transacción con `lockForUpdate`; dos usuarios simultáneos producen un solo evento.
- **RN-04 (auditoría):** toda transición crea un registro en `pedido_detalle_eventos` con estado anterior, estado nuevo, usuario, origen y fecha.
- **RN-05 (fechas):** `enviado_en` = ingreso a cola; `inicio_en` = primer “empezar”; `preparado_en` = “preparado”; `servido_en` = entrega en mesa; `servido_por_id` = mozo que entregó. Se guardan en UTC y se muestran en hora local.
- **RN-06 (sin borrado desde cocina):** el KDS no elimina líneas. Si hay un problema, cocina lo reporta; el mozo/admin decide.
- **RN-07 (inmutable al iniciar):** una línea `en_cocina`, `preparado` o `servido` no puede cambiar de nota ni de cantidad.
- **RN-08 (segunda ronda):** si el mozo agrega el mismo producto después de que la línea anterior ya está en cocina, se crea una **línea nueva** `pendiente`; no se reabre la anterior.
- **RN-09 (pedido cerrado):** si el pedido pasa a `completada` o `anulada`, sus líneas dejan de mostrarse en la cola activa.
- **RN-10 (mesa movida):** si el pedido cambia de mesa, el ticket muestra la mesa actual en la siguiente actualización; no se crea un ticket nuevo.
- **RN-11 (una estación por línea):** en fase 2, cada producto pertenece a una estación (cocina/barra). Sin estación asignada, cae en la estación por defecto.
- **RN-12 (prioridad):** la prioridad es un entero `0` (normal) o `1` (urgente). Los urgentes se ordenan primero; dentro de cada grupo, FIFO.
- **RN-13 (cobro bloqueado):** no se puede completar un pedido si alguna línea no está en `servido`. La API responde 422 con el detalle de lo que falta.
- **RN-14 (separación de roles):** cocina no puede marcar `servido`; el mozo no puede iniciar ni marcar `preparado`. Un administrador puede hacer ambas cosas.
- **RN-15 (entrega única):** la primera transición a `servido` registra al mozo y la fecha; las siguientes son idempotentes y conservan el primer registro.
- **RN-16 (pedidos sin mesa):** para delivery/mostrador, `servido` significa “entregado al repartidor o al cliente en mostrador” y lo confirma el cajero/admin al despachar.

### 6.3 Integración con el POS (reglas obligatorias)

| Acción del POS | Estado de la línea | Comportamiento requerido |
|---|---|---|
| Agregar producto | — | Crea línea `pendiente`; aparece en KDS en ≤ 1 ciclo de refresco |
| Sumar cantidad al mismo producto | Línea `pendiente` | Se suma a la misma línea; el KDS actualiza cantidad |
| Sumar cantidad al mismo producto | Línea `en_cocina`/`preparado`/`servido` | Se crea una línea nueva `pendiente` (segunda ronda) |
| Editar cantidad | `pendiente` | Permitido |
| Editar cantidad | `en_cocina` / `preparado` / `servido` | **Bloquear con 422**: “La línea ya está en cocina; no se puede modificar.” |
| Editar nota | `pendiente` | Permitido |
| Editar nota | `en_cocina` / `preparado` / `servido` | **Bloquear con 422** |
| Eliminar línea | `pendiente` | Permitido; desaparece del KDS |
| Eliminar línea | `en_cocina` / `preparado` | **Bloquear con 422**: “La línea está en preparación o lista para servir. Cocina debe completarla o un administrador debe cancelarla.” |
| Eliminar línea | `servido` | **Bloquear con 422** |
| Marcar entregado | `preparado` | `POST /pos/detalle/{detalle}/entregar` → `servido`, registra mozo y fecha |
| Marcar entregado (masivo) | `preparado` | Acción “Entregar todo” por ticket; omite líneas no preparadas |
| Cobrar pedido | Todas `servido` | Permitido |
| Cobrar pedido | Alguna `pendiente`/`en_cocina`/`preparado` | **Bloquear con 422**: “No se puede cobrar: quedan N platos sin entregar.” |
| Cancelar pedido | Cualquiera | Permitir solo a admin/cajero con confirmación; las líneas activas salen del KDS y se audita |
| Mover mesa | Cualquiera | El ticket refleja la nueva mesa; no se duplica |

> **Cambios requeridos en código existente:** `PosController@actualizarCantidad`, `@guardarNota` y `@eliminarLinea` deben validar el estado; `PosController@cobrar` y `PedidoController@checkout` deben rechazar pedidos con líneas no `servido`. También se agrega la acción de entrega en el POS.

### 6.4 Reglas de visualización de la cola

- **RV-01** Solo se muestran líneas de pedidos con `estado = pendiente`.
- **RV-02** La cola activa del KDS incluye `pendiente`, `en_cocina` y `preparado`.
- **RV-03** `servido` **no** se muestra en el KDS: ya fue entregado y sale del ámbito de cocina. El POS lo conserva como estado final.
- **RV-04** Orden de tickets: `prioridad DESC`, luego la línea activa más antigua (`enviado_en ASC`).
- **RV-05** El orden debe ser **estable**: agregar una línea nueva a un ticket no debe reordenar todo el tablero.
- **RV-06** No se muestran precios, costos ni datos fiscales.
- **RV-07** Se muestran: origen, mesa/área, número de pedido, mozo, hora de ingreso, cantidad, producto, nota y tiempo de espera.
- **RV-08** Las notas se destacan visualmente (color/icono), porque suelen ser instrucciones críticas.
- **RV-09** La columna “Preparado” es la bandeja de salida: los platos esperan ahí hasta que el mozo los retire. Si permanecen demasiado tiempo, se resaltan (tiempo de espera en barra).

---

## 7. Requisitos funcionales

Prioridad: **M** = obligatorio para “100 % funcional”; **S** = deseable; **C** = futuro.

### 7.1 Cola y tickets

| ID | Prioridad | Requisito |
|---|---|---|
| RF-01 | M | El KDS muestra una cola de líneas activas (`pendiente`, `en_cocina`, `preparado`) agrupadas por pedido. |
| RF-02 | M | Cada ticket muestra mesa y área, o “Delivery”/“Mostrador” si no tiene mesa. |
| RF-03 | M | Cada ticket muestra el número de pedido, el mozo que lo tomó y la hora de ingreso. |
| RF-04 | M | Cada línea muestra cantidad, nombre del producto y nota destacada. |
| RF-05 | M | Los tickets se ordenan por prioridad y luego por antigüedad de la línea activa más antigua. |
| RF-06 | M | El orden es estable ante la llegada de nuevas líneas al mismo ticket. |
| RF-07 | M | Se muestra un contador de pendientes, en preparación y preparados. |
| RF-08 | S | Se puede filtrar por origen: todos, mesa, delivery, mostrador. |
| RF-09 | S | Se puede buscar por mesa, producto o número de pedido. |
| RF-10 | C | Se puede filtrar por estación (cocina/barra). |

### 7.2 Acciones

| ID | Prioridad | Requisito |
|---|---|---|
| RF-11 | M | Botón “Empezar” en cada línea `pendiente`. |
| RF-12 | M | Botón “Preparado” en cada línea `en_cocina`; la línea pasa a `preparado` y queda en la bandeja de salida. |
| RF-13 | M | Acción masiva “Empezar todo” y “Preparado todo” por ticket. |
| RF-14 | M | Las acciones son idempotentes y toleran doble clic. |
| RF-15 | M | Toda acción se refleja de inmediato en la UI (optimista) y se revierte si el servidor falla. |
| RF-16 | S | Botón “Urgente” para subir un ticket al inicio de la cola. |
| RF-17 | S | Botón “Reimprimir comanda” por ticket. |
| RF-18 | C | Reabrir una línea entregada (solo administrador, con motivo). |

### 7.3 Tiempo y alertas

| ID | Prioridad | Requisito |
|---|---|---|
| RF-19 | M | Cada línea muestra el tiempo transcurrido desde su ingreso a cocina y, si está `preparado`, el tiempo esperando ser retirado. |
| RF-20 | M | El tiempo se actualiza cada segundo sin recargar la lista. |
| RF-21 | M | Semáforo configurable: verde (< 10 min), ámbar (10–20 min), rojo (> 20 min); aplica también a platos `preparado` sin retirar. |
| RF-22 | M | Al detectar una línea nueva, se reproduce un aviso sonoro (si el usuario activó el sonido) y se resalta el ticket. |
| RF-23 | M | El título de la pestaña muestra el número de pendientes: `(3) Cocina`. |
| RF-24 | S | El KDS muestra el tiempo medio de preparación del turno. |

### 7.4 Sincronización y resiliencia

| ID | Prioridad | Requisito |
|---|---|---|
| RF-25 | M | La cola se actualiza automáticamente cada 5 segundos (configurable entre 3 y 15). |
| RF-26 | M | El polling se pausa cuando la pestaña está oculta y se reanuda al volver. |
| RF-27 | M | Se muestra “Última actualización: hace N s” y un indicador de conexión. |
| RF-28 | M | Si falla la red, se muestra un banner, se reintenta con backoff y no se borran los datos en pantalla. |
| RF-29 | M | La actualización automática no pierde scroll, foco ni interrumpe un botón que se está pulsando. |
| RF-30 | C | Actualización en tiempo real por WebSocket (Reverb) como alternativa al polling. |

### 7.5 Rol, configuración y operación

| ID | Prioridad | Requisito |
|---|---|---|
| RF-31 | M | Solo `cocina` y `administrador` acceden al módulo (API y UI). |
| RF-32 | M | El login de un usuario `cocina` aterriza en `/admin/cocina`. |
| RF-33 | M | La entrada “Cocina” aparece en el menú solo para roles autorizados. |
| RF-34 | M | Modo pantalla completa para monitor/tablet, con botones grandes y alto contraste. |
| RF-35 | S | El KDS funciona en tablet horizontal y en monitor 1366×768 como mínimo. |
| RF-36 | S | Preferencias locales: sonido on/off, densidad de tarjetas, pantalla completa. |
| RF-37 | S | Configuración en servidor: intervalo de refresco, umbrales de semáforo y alerta de `preparado` sin retirar. |
| RF-38 | C | Selección de estación por dispositivo (cocina/barra). |

### 7.6 Integración con otros módulos

| ID | Prioridad | Requisito |
|---|---|---|
| RF-39 | M | El POS muestra el estado real de cada línea (`pendiente`, `en_cocina`, `preparado`, `servido`). |
| RF-40 | M | El POS muestra un aviso cuando hay platos `preparado` esperando ser entregados. |
| RF-41 | M | El POS muestra el botón “Entregado en mesa” por línea `preparado`; solo `mozo`/`administrador`. |
| RF-42 | M | Acción masiva “Entregar todo” por ticket; omite las líneas que aún no están `preparado`. |
| RF-43 | M | Mientras haya líneas no `servido`, el POS muestra el botón de cobro deshabilitado con el motivo. |
| RF-44 | M | El cobro se bloquea en el backend aunque la UI se salte la validación. |
| RF-45 | M | Al cobrar un pedido, todas sus líneas deben estar `servido`; el ticket sale de la cola activa. |
| RF-46 | M | Cocina no puede marcar `servido`; la API responde 403 si lo intenta. |
| RF-47 | S | La página de Pedidos muestra el estado agregado de cocina por pedido. |
| RF-48 | S | Reporte de tiempos: espera, preparación y tiempo `preparado` hasta la entrega, por producto y por cocinero. |
| RF-49 | C | La comanda impresa se genera desde el KDS con formato térmico/80 mm. |
| RF-50 | M | El POS refresca el estado de cocina cada 5–10 s mientras la mesa está abierta. |

---

## 8. Requisitos no funcionales

| ID | Categoría | Requisito |
|---|---|---|
| RNF-01 | Rendimiento | `GET /cocina/cola` responde en < 100 ms en local con OPcache y < 300 ms sin él. |
| RNF-02 | Rendimiento | El payload de la cola es < 20 KB con 30 tickets activos. |
| RNF-03 | Rendimiento | Sin consultas N+1: pedido, mesa/área y producto se cargan con eager loading. |
| RNF-04 | Escalabilidad | Soporta al menos 10 pantallas consultando cada 5 s (≈120 req/min). |
| RNF-05 | Consistencia | Las transiciones son atómicas y auditables; no hay estados intermedios visibles. |
| RNF-06 | Seguridad | Sanctum + autorización por rol; el KDS nunca recibe costos ni datos fiscales. |
| RNF-07 | Seguridad | Rate limiting en endpoints de escritura (p. ej. 60 req/min por usuario). |
| RNF-08 | Disponibilidad | La caída del KDS no impide cobrar: el POS puede marcar `servido` y el administrador dispone de una vista de respaldo para las transiciones de cocina. |
| RNF-09 | Usabilidad | Un cocinero nuevo completa “iniciar” y “preparado” sin capacitación previa. |
| RNF-10 | Accesibilidad | Contraste AA, botones ≥ 44 px, navegación por teclado, `aria-live` para tickets nuevos. |
| RNF-11 | Compatibilidad | Chrome/Edge actualizado; resolución mínima 1366×768; tablet 10". |
| RNF-12 | Mantenibilidad | Lógica de transición en un servicio backend, no en el controlador ni en el frontend. |
| RNF-13 | Observabilidad | Log de transiciones y errores; métricas de latencia y tamaño de cola. |
| RNF-14 | Zona horaria | Fechas en UTC en la API; la UI muestra hora local (America/Lima). |
| RNF-15 | Privacidad | Un cocinero solo ve lo necesario: producto, cantidad, nota, mesa y hora. |
| RNF-16 | Recuperación | Un pedido bloqueado por estados inconsistentes puede corregirse con una acción de administrador auditada; nunca editando la base directamente. |

---

## 9. Diseño técnico propuesto

### 9.1 Backend

**Controlador de cocina:** `app/Http/Controllers/Api/V1/CocinaController.php`

Responsabilidades:

- `cola()`: consulta y serializa la cola.
- `iniciarLinea()`, `marcarPreparado()`: transiciones individuales de cocina.
- `iniciarPedido()`, `marcarPreparadoPedido()`: transiciones masivas.
- `prioridad()`: marca urgente/normal.
- `estaciones()`: catálogo (fase 2).

**Controlador de entrega (POS):** acción en `PosController@entregarLinea` (o un `LineaPedidoController` dedicado).

- `entregarLinea()`: `preparado → servido`, solo `mozo`/`administrador`.
- `entregarPedido()`: versión masiva.
- La lógica común vive en el servicio, no en el controlador.

**Servicio de dominio:** `app/Services/Cocina/LineaEstadoService.php`

- Valida la secuencia de estados y el rol que ejecuta.
- Ejecuta la transición dentro de una transacción con `lockForUpdate`.
- Registra el evento de auditoría y las marcas de tiempo.
- Impide marcar `servido` desde cocina.
- Expone un método `puedeCobrarse(Pedido $pedido)` que usan ambos checkouts.

**Servicio de consulta:** `app/Services/Cocina/ColaCocinaService.php`

- Construye la consulta de la cola.
- Calcula resumen y tiempos.
- Serializa solo los campos que cocina necesita.

**Middleware:** `app/Http/Middleware/EnsureRole.php`

```php
// alias en bootstrap/app.php: 'rol' => EnsureRole::class
Route::middleware(['auth:sanctum', 'rol:cocina,administrador'])
    ->prefix('cocina')
    ->group(function (): void { /* iniciar, preparado, prioridad */ });

Route::middleware(['auth:sanctum', 'rol:mozo,administrador'])
    ->prefix('pos')
    ->group(function (): void { /* entregar */ });
```

**Form Requests:** `IniciarLineaRequest`, `PreparadoLineaRequest`, `EntregarLineaRequest`, `PrioridadRequest`. Para acciones sin payload basta la ruta y la validación de estado en el servicio.

**API Resources:** `PedidoCocinaResource`, `LineaCocinaResource` para controlar exactamente qué campos salen (sin precios ni costos).

### 9.2 Cambios de base de datos

#### Tabla `pedido_detalles` (ampliar y cambiar el enum)

**Nuevo enum de `estado`:** `pendiente`, `en_cocina`, `preparado`, `servido`.

| Columna | Tipo | Nulo | Default | Uso |
|---|---|---|---|---|
| `enviado_en` | `timestamp` | sí | `creado_en` (backfill) | Ingreso a la cola de cocina |
| `inicio_en` | `timestamp` | sí | — | Primera vez que se inicia |
| `preparado_en` | `timestamp` | sí | — | Momento en que cocina lo marca preparado |
| `preparado_por_id` | `foreignId` → `usuarios` | sí | — | Cocinero que lo preparó |
| `servido_en` | `timestamp` | sí | — | Momento en que se entrega en mesa |
| `servido_por_id` | `foreignId` → `usuarios` | sí | — | Mozo que lo entregó |
| `prioridad` | `unsignedTinyInteger` | no | `0` | `0` normal, `1` urgente |
| `estacion_id` | `foreignId` → `estaciones` | sí | — | Fase 2; `null` = estación por defecto |

**Estrategia de migración del enum (importante):**

- **MySQL:** `ALTER TABLE pedido_detalles MODIFY estado ENUM('pendiente','en_cocina','preparado','servido') NOT NULL DEFAULT 'pendiente';`
- **SQLite (tests):** Laravel reconstruye la tabla al usar `change()`, pero el comportamiento del enum puede variar. Para evitar fragilidad, la opción recomendada es **convertir `estado` a `VARCHAR(20)`** en la misma migración y validar los valores en el servicio/FormRequest. Esto preserva los datos, elimina el costo de futuros `ALTER ENUM` y funciona igual en MySQL y SQLite.
- **Backfill:** `enviado_en = creado_en` para las líneas existentes.
- **Datos históricos:** las líneas que hoy están en `servido` se conservan como `servido` (bajo la nueva semántica quedan como “entregadas”). No se reinterpretan como `preparado`; las métricas anteriores y posteriores al cambio no son comparables y deben documentarse.

#### Nueva tabla `pedido_detalle_eventos`

| Columna | Tipo | Uso |
|---|---|---|
| `id` | `bigIncrements` | PK |
| `pedido_detalle_id` | FK → `pedido_detalles` (cascade) | Línea afectada |
| `estado_anterior` | `string(20)` nullable | Estado previo |
| `estado_nuevo` | `string(20)` | Estado nuevo |
| `usuario_id` | FK → `usuarios` nullable | Quién ejecutó |
| `origen` | `enum('kds','pos','sistema')` | Origen del cambio |
| `motivo` | `string(255)` nullable | Reapertura/cancelación |
| `creado_en` | `timestamp` | Fecha del evento |

Índices: `(pedido_detalle_id, creado_en)`, `(usuario_id)`, `(creado_en)`.

#### Nueva tabla `estaciones` (fase 2)

| Columna | Tipo | Uso |
|---|---|---|
| `id` | `bigIncrements` | PK |
| `nombre` | `string(80)` | “Cocina”, “Barra”, “Postres” |
| `activo` | `boolean` default `true` | Disponible |
| `orden` | `unsignedSmallInteger` default `0` | Orden visual |
| `creado_en` / `actualizado_en` | `timestamp` | Auditoría |

Además: `productos.estacion_id` nullable FK. Si es `null`, el producto va a la estación por defecto.

#### Índices

```sql
CREATE INDEX pedido_detalles_estado_creado_en_index
  ON pedido_detalles (estado, creado_en);

CREATE INDEX pedido_detalles_pedido_id_estado_index
  ON pedido_detalles (pedido_id, estado);

CREATE INDEX pedidos_estado_id_index
  ON pedidos (estado, id);
```

#### Configuración

Claves en `configuraciones`:

| Clave | Default | Uso |
|---|---|---|
| `kds_refresco_segundos` | `5` | Intervalo de polling |
| `kds_umbral_verde_min` | `10` | Semáforo verde |
| `kds_umbral_ambar_min` | `20` | Semáforo ámbar |
| `kds_alerta_preparado_min` | `5` | Minutos que un `preparado` puede esperar antes de resaltarse |
| `kds_estacion_predeterminada` | `Cocina` | Estación por defecto |

### 9.3 Contrato de API

Prefijo: `/api/v1`. Todas las rutas requieren `Authorization: Bearer <token>`.

#### `GET /cocina/cola`

Rol: `cocina`, `administrador`.

Parámetros opcionales:

| Parámetro | Tipo | Default | Descripción |
|---|---|---|---|
| `estacion_id` | int | — | Filtra por estación (fase 2) |
| `origen` | `mesa\|delivery\|mostrador` | — | Filtra por origen |

Respuesta `200`:

```json
{
  "servidor_en": "2026-10-31T18:05:00Z",
  "resumen": {
    "pendientes": 4,
    "en_cocina": 2,
    "preparados": 1,
    "tiempo_medio_preparacion_seg": 540
  },
  "pedidos": [
    {
      "id": 203,
      "origen": "mesa",
      "mesa": { "id": 21, "nombre": "Mesa 5", "area": "Salón" },
      "usuario": { "id": 4, "nombre": "Ana" },
      "creado_en": "2026-10-31T17:58:00Z",
      "prioridad": 0,
      "linea_mas_antigua_en": "2026-10-31T17:58:00Z",
      "detalles": [
        {
          "id": 900,
          "producto": { "id": 12, "nombre": "Lomo saltado" },
          "cantidad": 2,
          "nota": "sin cebolla",
          "estado": "pendiente",
          "enviado_en": "2026-10-31T17:58:00Z",
          "inicio_en": null,
          "preparado_en": null,
          "servido_en": null,
          "espera_segundos": 420,
          "preparacion_segundos": null,
          "espera_entrega_segundos": null
        }
      ]
    }
  ]
}
```

Reglas del contrato:

- No se incluye `precio`, `costo`, `stock` ni datos fiscales.
- `servidor_en` permite corregir desfase de reloj en el cliente.
- `espera_segundos`, `preparacion_segundos` y `espera_entrega_segundos` se calculan en el servidor; el cliente refresca el contador cada segundo.
- Solo se incluyen pedidos `pendiente` y líneas `pendiente`, `en_cocina` o `preparado`. Las `servido` no forman parte del KDS.

#### `POST /cocina/detalles/{detalle}/iniciar`

Rol: `cocina`, `administrador`. Sin cuerpo. Respuesta `200`:

```json
{
  "detalle": {
    "id": 900,
    "estado": "en_cocina",
    "inicio_en": "2026-10-31T18:06:00Z",
    "preparado_en": null
  },
  "resumen": { "pendientes": 3, "en_cocina": 3, "preparados": 0 }
}
```

#### `POST /cocina/detalles/{detalle}/preparado`

Rol: `cocina`, `administrador`. Sin cuerpo. Respuesta `200` con `estado: "preparado"` y `preparado_en`.

#### `POST /cocina/pedidos/{pedido}/iniciar` y `/preparado`

Acciones masivas de cocina. Respuesta `200`:

```json
{
  "actualizados": 3,
  "omitidos": 1,
  "resumen": { "pendientes": 1, "en_cocina": 2, "preparados": 3 }
}
```

- Las líneas ya en el estado destino se omiten sin error.
- Las líneas en estado inválido se omiten y se informan; no rompen el lote.

#### `POST /pos/detalle/{detalle}/entregar`

Rol: **solo `mozo` y `administrador`**. Sin cuerpo. Transición `preparado → servido`.

```json
{
  "detalle": {
    "id": 900,
    "estado": "servido",
    "servido_en": "2026-10-31T18:12:00Z",
    "servido_por_id": 7
  },
  "pedido_listo_para_cobro": false
}
```

- Si la línea no está `preparado`, responde 422: “El plato aún no está preparado.”
- Si ya está `servido`, responde 200 idempotente y conserva el primer `servido_por_id`/`servido_en`.
- `pedido_listo_para_cobro` indica si ya no quedan líneas sin servir.

#### `POST /pos/pedido/{pedido}/entregar`

Versión masiva para el mozo. Solo actualiza líneas `preparado`; omite el resto.

```json
{
  "actualizados": 2,
  "omitidos": 1,
  "pedido_listo_para_cobro": false
}
```

#### `POST /cocina/detalles/{detalle}/prioridad`

Rol: `cocina`, `administrador`. Cuerpo:

```json
{ "prioridad": 1 }
```

Respuesta `200` con la línea actualizada.

#### `GET /cocina/estaciones` (fase 2)

Devuelve el catálogo activo ordenado.

#### Cobro (`POST /pos/pedido/{pedido}/cobrar` y `POST /pedidos/{pedido}/checkout`)

Antes de calcular totales, ambos endpoints validan:

```php
$sinServir = $pedido->detalles()->where('estado', '!=', 'servido')->count();

if ($sinServir > 0) {
    return response()->json([
        'message' => "No se puede cobrar: quedan {$sinServir} platos sin entregar.",
        'detalles_pendientes' => $pedido->detalles()
            ->where('estado', '!=', 'servido')
            ->get(['id', 'producto_id', 'cantidad', 'estado']),
    ], 422);
}
```

- Aplica a **ambos** caminos de cobro para que no exista una puerta trasera.
- El frontend muestra el mensaje y resalta las líneas pendientes.
- Un administrador puede corregir estados con una acción auditada (RNF-16), no desactivando la regla.

#### Errores

| Código | Cuándo | Cuerpo |
|---|---|---|
| `401` | Sin token | `{ "message": "No autenticado." }` |
| `403` | Rol no autorizado | `{ "message": "No tiene permiso para realizar esta acción." }` |
| `404` | Línea/pedido inexistente | `{ "message": "..." }` |
| `422` | Transición inválida o regla de negocio | `{ "message": "Primero debe iniciarse la preparación." }` |
| `422` | Cobro con platos sin entregar | `{ "message": "No se puede cobrar: quedan 2 platos sin entregar." }` |
| `429` | Rate limit | `{ "message": "Demasiadas solicitudes." }` |

Se mantiene el contrato existente: errores de negocio con `message` legible; validación con `errors`. El frontend usa `mensajeError()`.

### 9.4 Frontend

**Ruta:** `/admin/cocina` dentro de `AdminLayout`, protegida por autenticación y rol.

**Archivos nuevos:**

```text
src/pages/CocinaPage.tsx
src/components/cocina/EncabezadoCocina.tsx
src/components/cocina/ContadoresCocina.tsx
src/components/cocina/ColumnaCocina.tsx
src/components/cocina/TicketCocina.tsx
src/components/cocina/LineaCocina.tsx
src/components/cocina/TiempoEspera.tsx
src/components/cocina/BannerConexion.tsx
src/services/cocina.service.ts
src/hooks/useReloj.ts
src/lib/tiempo.ts
src/types/cocina.ts (o ampliar src/types/index.ts)
```

**Archivos a modificar:**

| Archivo | Cambio |
|---|---|
| `src/routes/router.tsx` | Ruta `/admin/cocina` + guardia de rol (`cocina`, `administrador`) |
| `src/config/navigation.ts` | Módulo “Cocina” |
| `src/components/Sidebar.tsx` | Icono `ChefHat` y filtrado por rol |
| `src/pages/PosPedidoPage.tsx` | Badge de los 4 estados, botón “Entregado en mesa”, aviso de preparados y cobro deshabilitado |
| `src/components/pos/CarritoPanel.tsx` | Estados por línea y acción de entrega |
| `src/components/pos/CobroDialog.tsx` | Bloqueo y mensaje cuando hay líneas sin servir |
| `src/types/index.ts` | Tipo `PedidoDetalle.estado` con `preparado` |
| `src/hooks/useAuth.ts` / login | Redirección por rol |

**Comportamiento:**

- `useQuery({ queryKey: ['cocina-cola', estacionId], queryFn, refetchInterval: 5000, refetchIntervalInBackground: false })`.
- `staleTime` bajo (2 s) y `refetchOnWindowFocus: true` para resincronizar al volver.
- El KDS muestra **tres columnas**: Pendiente, En cocina y Preparado. No existe columna “Servido”: al entregarse, la línea desaparece del KDS.
- Mutaciones optimistas: al pulsar “Empezar” o “Preparado”, la línea cambia de columna antes de la respuesta; si falla, se revierte y se muestra el error.
- La acción “Entregado en mesa” vive en el POS (no en el KDS) y usa `POST /pos/detalle/{detalle}/entregar`; al completarse, el POS refresca el pedido y recalcula si ya se puede cobrar.
- El POS consulta el pedido cada 5–10 s (`refetchInterval`) mientras la mesa está abierta, para ver los cambios de cocina sin recargar.
- El botón de cobro se deshabilita si `detalles.some(d => d.estado !== 'servido')`; al pulsarlo igualmente el backend valida (defensa en profundidad).
- Un solo `setInterval` de 1 s actualiza un estado `ahora`; los tickets se memoizan para no re-renderizar toda la lista.
- El sonido se activa con un botón explícito (los navegadores bloquean audio automático) y se guarda en `localStorage`.
- La pantalla no hace scroll automático ni reordena tickets mientras el usuario interactúa; el reordenamiento se aplica al terminar la acción.
- Modo pantalla completa con la API `document.documentElement.requestFullscreen()`.

**Manejo de errores:** `mensajeError(error, 'No se pudo actualizar la línea')`, con `toast` y rollback.

### 9.5 Evolución a tiempo real

El backend ya tiene `laravel/reverb` instalado y `BROADCAST_CONNECTION=reverb` en `.env`, pero no hay eventos ni cliente en el frontend. Ruta recomendada:

1. **MVP:** polling cada 5 s. Simple, sin dependencias nuevas, suficiente para una cocina.
2. **Fase 3:** evento `LineaPedidoActualizada` en el canal `cocina.{estacionId}` y en `pedido.{id}` (para el POS); frontend con `laravel-echo` + `pusher-js`; polling de respaldo cada 30 s.
3. No hacer WebSocket obligatorio: si Reverb no está corriendo, el KDS debe seguir funcionando con polling.

---

## 10. Criterios de aceptación

Formato: dado / cuando / entonces.

### CA-01 — Ingreso automático
- **Dado** un pedido pendiente en la mesa 5,
- **cuando** el mozo agrega “Lomo saltado” desde el POS,
- **entonces** la línea aparece en el KDS en ≤ 6 segundos, dentro del ticket de la mesa 5, con cantidad y nota.

### CA-02 — Inicio de preparación
- **Dado** una línea `pendiente`,
- **cuando** el cocinero pulsa “Empezar”,
- **entonces** la línea pasa a `en_cocina`, se registra `inicio_en` y un evento con el usuario, y las demás pantallas lo ven en ≤ 5 s.

### CA-03 — Fin de preparación
- **Dado** una línea `en_cocina`,
- **cuando** el cocinero pulsa “Preparado”,
- **entonces** la línea pasa a `preparado`, se registra `preparado_en`, se mueve a la columna “Preparado” y el POS muestra que está lista para entregar.
- **y** la línea **no** pasa a `servido` ni desaparece todavía del KDS.

### CA-04 — Doble clic
- **Dado** una línea `pendiente`,
- **cuando** el cocinero pulsa “Empezar” dos veces seguidas,
- **entonces** solo se crea un evento, la línea queda `en_cocina` y no se muestra error.

### CA-05 — Dos cocineros
- **Dado** una línea `pendiente` visible en dos pantallas,
- **cuando** ambos pulsan “Empezar” a la vez,
- **entonces** el servidor procesa una transición y la otra pantalla se sincroniza sin error.

### CA-06 — Transición inválida
- **Dado** una línea `pendiente`,
- **cuando** se intenta “Preparado” directamente,
- **entonces** la API responde `422` con “Primero debe iniciarse la preparación.” y la línea no cambia.

### CA-07 — Borrado bloqueado
- **Dado** una línea `en_cocina` o `preparado`,
- **cuando** el POS intenta eliminarla,
- **entonces** la API responde `422` con un mensaje claro y la línea permanece en el KDS.

### CA-08 — Segunda ronda
- **Dado** un pedido con “Lomo saltado” ya `en_cocina`,
- **cuando** el mozo agrega otro “Lomo saltado”,
- **entonces** se crea una línea nueva `pendiente` y la línea en preparación no se modifica.

### CA-09 — Cobro bloqueado
- **Dado** un pedido con líneas `pendiente`, `en_cocina` o `preparado`,
- **cuando** el cajero intenta cobrar,
- **entonces** la API responde `422` con “No se puede cobrar: quedan N platos sin entregar.”, el pedido no se completa y el ticket permanece en el KDS.

### CA-10 — Permisos
- **Dado** un usuario con rol `mozo`,
- **cuando** intenta abrir `/admin/cocina` o llamar a `/api/v1/cocina/cola`,
- **entonces** la UI lo redirige y la API responde `403`.
- **y** ese mismo mozo **sí** puede marcar `servido` una línea `preparado` desde el POS.
- **y** un usuario `cocina` recibe `403` al intentar marcar `servido`.

### CA-11 — Pérdida de red
- **Dado** el KDS abierto,
- **cuando** se corta la red,
- **entonces** se muestra un banner, se conserva la última cola y se reintenta automáticamente; al volver, se resincroniza.

### CA-12 — Sin interrupciones
- **Dado** un cocinero con el dedo sobre un botón,
- **cuando** llega el refresco automático,
- **entonces** el scroll, el foco y la posición del botón no cambian.

### CA-13 — Reloj correcto
- **Dado** un desfase de reloj entre el servidor y la tablet,
- **cuando** se muestra el tiempo de espera,
- **entonces** el cálculo usa `servidor_en` y el tiempo mostrado coincide con el del servidor (± 2 s).

### CA-14 — Prioridad
- **Dado** un ticket antiguo y uno nuevo marcado urgente,
- **cuando** se actualiza la cola,
- **entonces** el urgente aparece primero y mantiene el orden FIFO dentro de su grupo.

### CA-15 — Rendimiento
- **Dado** 1.000 líneas históricas y 30 tickets activos,
- **cuando** se consulta la cola,
- **entonces** la respuesta pesa < 20 KB y tarda < 300 ms en local sin OPcache.

### CA-16 — Auditoría
- **Dado** cualquier cambio de estado (`iniciar`, `preparado` o `entregar`),
- **cuando** se consulta la base,
- **entonces** existe un evento con línea, estado anterior, estado nuevo, usuario, origen y fecha.

### CA-17 — Entrega en mesa
- **Dado** una línea `preparado` en la mesa 5,
- **cuando** el mozo pulsa “Entregado en mesa”,
- **entonces** la línea pasa a `servido`, se registra `servido_en` y `servido_por_id`, desaparece del KDS y el POS muestra “Servido”.

### CA-18 — Cobro habilitado
- **Dado** un pedido con todas sus líneas `servido`,
- **cuando** el cajero cobra,
- **entonces** el cobro se completa normalmente y el pedido sale de la cola activa.

### CA-19 — Entrega masiva
- **Dado** un ticket con 3 líneas, 2 `preparado` y 1 `en_cocina`,
- **cuando** el mozo pulsa “Entregar todo”,
- **entonces** se marcan `servido` las 2 preparadas, la tercera se omite y el pedido **no** queda listo para cobro.

### CA-20 — Delivery / mostrador
- **Dado** un pedido sin mesa con líneas `preparado`,
- **cuando** el cajero confirma el despacho,
- **entonces** las líneas pasan a `servido` y recién entonces se habilita el cobro.

---

## 11. Plan de pruebas

### 11.1 Backend — `tests/Feature/CocinaKdsTest.php`

Casos mínimos:

1. La cola devuelve solo pedidos `pendiente`.
2. La cola incluye `pendiente`, `en_cocina` y `preparado`; excluye `servido`.
3. La cola ordena por prioridad y antigüedad.
4. La cola no expone precios ni costos.
5. `iniciar` cambia a `en_cocina` y setea `inicio_en`.
6. `iniciar` sobre `en_cocina` es idempotente (sin evento duplicado).
7. `iniciar` sobre `preparado` o `servido` devuelve 422.
8. `preparado` cambia a `preparado` y setea `preparado_en`.
9. `preparado` sobre `pendiente` devuelve 422.
10. `preparado` sobre `preparado` es idempotente.
11. `entregar` cambia a `servido` y setea `servido_en` + `servido_por_id`.
12. `entregar` sobre `pendiente`/`en_cocina` devuelve 422.
13. `entregar` sobre `servido` es idempotente y conserva el primer registro.
14. Un usuario `cocina` no puede ejecutar `entregar` (403).
15. Un usuario `mozo` no puede ejecutar `iniciar`/`preparado` (403).
16. Acción masiva de cocina actualiza solo las líneas elegibles.
17. Acción masiva de entrega omite líneas no preparadas.
18. Sin token recibe 401.
19. Cada transición crea exactamente un evento de auditoría.
20. Pedido completado desaparece de la cola.
21. Pedido anulado desaparece de la cola.
22. POS no puede borrar una línea `en_cocina`/`preparado` (422).
23. POS no puede cambiar cantidad/nota de una línea `en_cocina`/`preparado` (422).
24. Mesa movida se refleja en el ticket.
25. Segunda ronda crea línea nueva sin tocar la anterior.
26. Checkout con líneas `pendiente`/`en_cocina`/`preparado` devuelve 422 con el conteo.
27. Checkout con todas las líneas `servido` completa el pedido.
28. La regla de cobro se aplica tanto en `PosController@cobrar` como en `PedidoController@checkout`.

### 11.2 Contrato — `ApiContratoPayloadTest`

- `POST /cocina/detalles/{id}/iniciar` sin body responde 200.
- `POST /cocina/detalles/{id}/preparado` sin body responde 200.
- `POST /pos/detalle/{id}/entregar` sin body responde 200 para `mozo`.
- `POST /cocina/detalles/{id}/prioridad` con `{ "prioridad": 1 }` responde 200.
- Un 422 de negocio trae `message` legible.
- Un 422 de validación trae `errors`.
- Un checkout con líneas sin servir trae `message` y `detalles_pendientes`.

### 11.3 Frontend

El proyecto no tiene runner de pruebas instalado. Para una cobertura real se propone añadir `vitest`, `@testing-library/react` y `jsdom` como `devDependencies`:

- Prueba unitaria de la máquina de estados (acciones válidas por estado).
- Prueba de `formatearEspera()` (segundos → `mm:ss` / `h:mm`).
- Prueba de actualización optimista y rollback con un servicio simulado.
- Prueba de que el polling no reordena ni pierde foco (render + fake timers).
- Prueba de guardia de rol.

### 11.4 Pruebas manuales (checklist de release)

- [ ] Agregar producto desde el POS y verlo en el KDS en ≤ 6 s.
- [ ] Iniciar y marcar “Preparado” desde el KDS; ver los badges actualizados en el POS.
- [ ] Doble clic en “Empezar” y en “Preparado”.
- [ ] Dos pantallas de cocina simultáneas.
- [ ] Marcar “Entregado en mesa” desde el POS y ver la línea desaparecer del KDS.
- [ ] Entregar un ticket completo con “Entregar todo”.
- [ ] Intentar cobrar con líneas `pendiente`, `en_cocina` y `preparado`: debe bloquear.
- [ ] Cobrar después de entregar todas las líneas: debe permitir.
- [ ] Cortar la red 30 s y reconectar.
- [ ] Cambiar de mesa un pedido con líneas activas.
- [ ] Intentar borrar/editar una línea en cocina o preparada desde el POS.
- [ ] Activar sonido y comprobar el aviso de ticket nuevo.
- [ ] Probar en tablet horizontal y en monitor 1366×768.
- [ ] Verificar que no se muestran precios.
- [ ] Revisar la auditoría de una línea (inicio, preparado y entrega).

### 11.5 Carga

- Simular 10 clientes consultando cada 5 s durante 10 minutos.
- Verificar latencia p95 y que `php artisan serve` no sea el cuello de botella (usar Apache/PHP-FPM para la prueba real).

---

## 12. Plan de implementación

### Fase 0 — Decisiones y preparación (0,5–1 día)

- **Decisión adoptada:** cuatro estados (`pendiente`, `en_cocina`, `preparado`, `servido`); `preparado` = listo en cocina; `servido` = entregado en mesa; cobro bloqueado hasta que todo esté `servido`.
- Definir estación única o múltiple (recomendado: única en MVP).
- Definir el tratamiento de delivery/mostrador (recomendado: `servido` al despachar, confirmado por cajero/admin).
- Definir si existirá una excepción de administrador para desbloquear un cobro (recomendado: sí, auditada).
- Aplicar migraciones, cambio de enum y backfill.

**Entregable:** decisiones firmadas y esquema aprobado.

### Fase 1 — MVP funcional (6–8 días)

**Backend (3–4 días):**
- Middleware de rol.
- Migración del enum a cuatro estados + columnas de tiempos/prioridad + tabla de eventos + índices.
- `CocinaController` + `LineaEstadoService` + `ColaCocinaService`.
- Endpoints de cola, iniciar, preparado, masivos y prioridad.
- Endpoint de entrega en POS (`entregar`) con rol `mozo`.
- Reglas de bloqueo en `PosController` (cantidad, nota, borrado).
- Bloqueo de cobro en `PosController@cobrar` y `PedidoController@checkout`.
- Tests de feature y contrato.

**Frontend (2–3 días):**
- Tipos, servicio y página `CocinaPage` con tres columnas.
- Componentes de ticket, línea, tiempo y contadores.
- Polling, actualización optimista, sonido y título.
- Ruta, menú y guardia de rol.
- POS: badges de 4 estados, botón “Entregado en mesa”, aviso de preparados, cobro deshabilitado y polling.

**Cierre (1 día):**
- Pruebas manuales, ajustes de UX y documentación.

**Entregable:** KDS usable en producción con una estación y ciclo completo hasta el cobro.

### Fase 2 — Producción completa (4–6 días)

- Estaciones (cocina/barra) y asignación por producto.
- Prioridades y filtros avanzados.
- Impresión/reimpresión de comanda.
- Reporte de tiempos (espera, preparación y espera de retiro) y auditoría visible.
- Aviso de “preparados” en el POS y alerta de platos preparados sin retirar.
- Configuración de umbrales e intervalo.
- Excepción auditada de administrador para cobros bloqueados.
- Pruebas de carga y accesibilidad.

**Entregable:** KDS multiestación con métricas y comanda impresa.

### Fase 3 — Tiempo real (2–4 días)

- Eventos de broadcasting y canal por estación.
- Cliente Echo en el frontend.
- Polling de respaldo y reconexión.
- Pruebas con Reverb caído.

**Entregable:** actualización subsegundo con respaldo por polling.

> **Estimación total:** MVP ≈ 1,5 semanas; versión completa ≈ 2,5–3 semanas de una persona. Son estimaciones de esfuerzo, no compromisos de fecha.

---

## 13. Riesgos y mitigaciones

| Riesgo | Impacto | Mitigación |
|---|---|---|
| No existe autorización por rol en la API | Alto (seguridad) | Middleware `rol` obligatorio antes de exponer `/cocina` |
| `php artisan serve` atiende una petición a la vez | Alto (varias pantallas) | Usar Apache/PHP-FPM en operación; OPcache activo |
| Zona horaria de la app en UTC | Medio (tiempos) | Enviar `servidor_en` y calcular duraciones; mostrar hora local |
| Polling excesivo | Medio (carga) | 5–10 s, pausa en pestaña oculta, ETag y payload liviano |
| El mozo no marca “entregado” y el cobro queda bloqueado | Alto (operación) | Aviso persistente en el POS, alerta de preparados sin retirar y excepción auditada de administrador |
| Platos preparados que nadie retira | Medio (calidad) | Columna “Preparado” con cronómetro y resaltado tras `kds_alerta_preparado_min` |
| Ediciones del POS sobre líneas en cocina | Alto (platos inconsistentes) | Bloquear cantidad/nota/borrado en `en_cocina`, `preparado` y `servido` |
| Doble clic o dos usuarios | Medio (duplicados) | Idempotencia + `lockForUpdate` + eventos únicos |
| Cambio de enum en producción | Medio (migración) | Convertir a `VARCHAR(20)` o migración MySQL controlada; probar en SQLite y respaldar |
| Reverb no disponible | Medio (tiempo real) | Polling como mecanismo principal en MVP |
| Audio bloqueado por el navegador | Bajo (avisos) | Botón explícito “Activar sonido” + aviso visual |
| Pantalla desatendida con sesión caducada | Medio (operación) | Manejo de 401 con banner y re-login; token de larga duración |
| Datos históricos sin `enviado_en` | Bajo (métricas) | Backfill con `creado_en` |
| Métricas históricas no comparables | Bajo (reportes) | Documentar el cambio de semántica de `servido`; separar series antes/después |

---

## 14. Decisiones

### 14.1 Decisiones tomadas

| # | Decisión | Estado |
|---|---|---|
| D-02 | `servido` significa **entregado en mesa**; “listo en cocina” se llama `preparado` | ✅ Resuelta |
| D-03 | El **mozo** confirma la entrega en mesa desde el POS | ✅ Resuelta |
| D-04 | **No se puede cobrar** hasta que todas las líneas estén `servido` | ✅ Resuelta |

### 14.2 Decisiones pendientes

| # | Pregunta | Opciones | Recomendación |
|---|---|---|---|
| D-01 | ¿Una estación o varias? | Única / cocina+barra | Empezar con única, dejar `estacion_id` preparado |
| D-05 | ¿Puede cocina cancelar una línea? | Sí / No | No en MVP; solo reportar |
| D-06 | ¿Se requiere impresión de comanda? | Sí / No | Sí en fase 2; en MVP pantalla |
| D-07 | ¿Los cocineros comparten usuario o cada uno tiene el suyo? | Compartido / Individual | Individual, para trazabilidad |
| D-08 | ¿Umbrales del semáforo? | 10/20 min u otros | 10/20 configurable |
| D-09 | ¿El KDS muestra delivery y mostrador? | Sí / No | Sí, con etiqueta de origen |
| D-10 | ¿Se notifica al mozo por sonido o solo visual? | Sonido / Visual | Visual en POS; sonido opcional |
| D-11 | ¿Tiempo real ahora o después? | Polling / Reverb | Polling en MVP, Reverb en fase 3 |
| D-12 | ¿Retención de eventos de auditoría? | 30/90/365 días | 365 días |
| D-13 | ¿Excepción de administrador para cobrar con platos sin entregar? | Sí / No | Sí, auditada y solo para incidentes |
| D-14 | ¿Productos que no requieren preparación (bebidas embotelladas)? | Pasan por cocina / Se marcan preparados automáticamente / Excluidos del bloqueo | Evaluar en fase 2 |
| D-15 | ¿Quién confirma la entrega en delivery/mostrador? | Cajero / Repartidor | Cajero/admin al despachar |

---

## 15. Definición de “100 % funcional” (Definition of Done)

El módulo se considera terminado cuando:

- [ ] Un pedido creado en el POS aparece en el KDS sin intervención manual.
- [ ] Un cocinero puede iniciar y marcar `preparado` (individual y por ticket).
- [ ] El mozo puede marcar `servido` (individual y por ticket) desde el POS.
- [ ] El estado se refleja en el POS y en todas las pantallas de cocina.
- [ ] Las transiciones inválidas y los dobles clics están cubiertos.
- [ ] Solo los roles autorizados acceden (API y UI).
- [ ] El POS no puede alterar líneas en `en_cocina`, `preparado` o `servido`.
- [ ] El cobro se bloquea si queda alguna línea sin `servido`.
- [ ] Cobrar o cancelar un pedido lo retira de la cola.
- [ ] Cada cambio queda auditado con usuario y fecha.
- [ ] La pantalla resiste cortes de red y no pierde el estado visible.
- [ ] Los tiempos de espera y el semáforo funcionan con reloj desfasado.
- [ ] El rendimiento cumple RNF-01 a RNF-04.
- [ ] Pasan los tests de backend y contrato.
- [ ] Checklist manual de release completo.
- [ ] Documentación actualizada (`CONTRATO_API_FRONTEND`, `RENDIMIENTO_POS`, README).

---

## 16. Anexos

### 16.1 Mapa de archivos afectados

**Backend — nuevos**

```text
app/Http/Controllers/Api/V1/CocinaController.php
app/Services/Cocina/ColaCocinaService.php
app/Services/Cocina/LineaEstadoService.php
app/Http/Middleware/EnsureRole.php
app/Http/Resources/PedidoCocinaResource.php
app/Http/Resources/LineaCocinaResource.php
app/Models/PedidoDetalleEvento.php
app/Models/Estacion.php
database/migrations/*_add_kds_fields_and_estado_preparado_to_pedido_detalles_table.php
database/migrations/*_create_pedido_detalle_eventos_table.php
database/migrations/*_create_estaciones_table.php
tests/Feature/CocinaKdsTest.php
```

**Backend — modificados**

```text
routes/api.php
bootstrap/app.php
app/Models/PedidoDetalle.php
app/Models/Producto.php (estacion_id, fase 2)
app/Http/Controllers/Api/V1/PosController.php (entregar + bloqueos + cobro)
app/Http/Controllers/Api/V1/PedidoController.php (bloqueos + checkout)
app/Http/Controllers/Api/V1/PedidoDetalleController.php (dejar de aceptar estados arbitrarios)
```

**Frontend — nuevos**

```text
src/pages/CocinaPage.tsx
src/components/cocina/*.tsx
src/services/cocina.service.ts
src/hooks/useReloj.ts
src/lib/tiempo.ts
src/types/cocina.ts
```

**Frontend — modificados**

```text
src/routes/router.tsx
src/config/navigation.ts
src/components/Sidebar.tsx
src/components/pos/CarritoPanel.tsx (badges y entrega)
src/components/pos/CobroDialog.tsx (bloqueo)
src/pages/PosPedidoPage.tsx (entrega, aviso y polling)
src/types/index.ts (estado con `preparado`)
src/hooks/useAuth.ts (redirección por rol)
```

### 16.2 Glosario

| Término | Significado |
|---|---|
| KDS | Kitchen Display System: pantalla de cocina |
| Ticket | Conjunto de líneas de un mismo pedido |
| Línea | Una preparación: producto + cantidad + nota |
| `preparado` | Plato terminado en cocina, esperando ser retirado por el mozo |
| `servido` | Plato entregado físicamente en la mesa |
| Ronda | Líneas agregadas después de que la cocina ya empezó |
| Estación | Punto de preparación (cocina, barra) |
| SLA | Tiempo objetivo de preparación |
| FIFO | Primero en entrar, primero en salir |
| Polling | Consulta periódica al servidor |
| Idempotente | Repetir la acción no cambia el resultado |

### 16.3 Referencias internas

- `backend/docs/RESUMEN_EJECUTIVO.md` — KDS legacy y flujo operativo.
- `frontend/docs/MODULO_POS.md` — comportamiento del KDS anterior.
- `backend/docs/ESQUEMA_TRADUCCION.md` — equivalencias de nombres y estados.
- `backend/docs/DICCIONARIO_BASE_DATOS.md` — tablas, roles y enums.
- `backend/docs/CONTRATO_API_FRONTEND.md` — reglas de payload, 422 y tests.
- `backend/docs/RENDIMIENTO_POS.md` — polling, payloads, índices y OPcache.

---

**Fin del documento.**
