# Requisitos — Unión de mesas y comanda única

**Proyecto:** Sistema de Restaurante (POS + Gestión + Facturación)
**Arquitectura actual:** `frontend/` React 19 + Vite + TanStack Query · `backend/` Laravel 12 API + Sanctum · MySQL (tests SQLite)
**Fecha:** 2026-11-02
**Estado:** Requisitos previos a implementación
**Documentos relacionados:** `DISENO_TECNICO_UNION_MESAS.md`, `TAREAS_UNION_MESAS.md`

---

## 1. Resumen ejecutivo

El restaurante necesita **juntar físicamente dos o más mesas** para atender grupos grandes y que esa unión produzca **una sola comanda y una sola cuenta**. Hoy cada mesa tiene como máximo un `Pedido` abierto y no existe ninguna relación entre mesas.

La solución propuesta introduce una **mesa principal** dentro de cada unión. El pedido abierto vive en la mesa principal y todas las mesas unidas agregan sus platos a ese mismo pedido. La unión puede crearse y deshacerse tanto desde **Diseño de Salón** como desde el **mapa del POS**.

La funcionalidad debe ser operable, persistente mientras dure la atención y **obligatoriamente separada al cobrar**. No se permite arrastrar una unión a un nuevo servicio.

---

## 2. Objetivo y alcance

### 2.1 Objetivo

Permitir que un grupo de mesas de una misma área funcione como una sola unidad operativa:

- una sola comanda hacia cocina;
- un solo carrito y una sola cuenta;
- un solo comprobante de pago;
- liberación y separación automática de todas las mesas al cerrar la cuenta.

### 2.2 Dentro del alcance

- Unir mesas desde **Diseño de Salón**.
- Unir y separar mesas desde el **mapa del POS**.
- Mesa principal y mesas secundarias.
- Comanda única hacia KDS.
- Visualización del grupo en el mapa, en el POS y en cocina.
- Separación manual desde Salón y POS.
- Separación automática al cobrar, cancelar o dejar el pedido sin líneas.
- Bloqueo de operaciones incompatibles: mover un pedido grupal, unir dos cuentas abiertas, unir mesas de áreas distintas.
- Auditoría básica de quién unió y cuándo.

### 2.3 Fuera del alcance (MVP)

- Fusión automática de dos pedidos ya abiertos en uno solo.
- Separación parcial de una mesa conservando el grupo.
- Mover un grupo completo a otra área.
- Reservas grupales.
- División de cuenta.
- Historial permanente de uniones pasadas.
- Editor visual de conectores entre mesas.

---

## 3. Glosario

| Término | Definición |
|---|---|
| **Mesa principal** | Mesa que conserva el `Pedido` abierto del grupo. Es la mesa a la que apunta `pedidos.mesa_id`. |
| **Mesa secundaria / unida** | Mesa que forma parte del grupo pero no tiene pedido propio. Su `mesa_principal_id` apunta a la principal. |
| **Grupo** | Conjunto formado por la mesa principal y sus mesas secundarias. |
| **Comanda única** | Envío a cocina de las líneas del pedido de la mesa principal, sin importar desde qué mesa se agregaron. |
| **Separar** | Disolver la unión. La mesa principal conserva el pedido; las secundarias vuelven a estar libres. |
| **Liberar grupo** | Marcar todas las mesas del grupo como libres y separarlas. Ocurre al cobrar, cancelar o eliminar el pedido. |

---

## 4. Actores y permisos

| Actor | Puede unir desde Salón | Puede unir/separar desde POS | Puede cobrar |
|---|---:|---:|---:|
| Administrador | Sí | Sí | Sí |
| Cajero | No | Sí | Sí |
| Mozo | No | Sí | No |
| Cocina | No | No | No |

Notas:

- El módulo **Diseño de Salón** es una herramienta de configuración/administración. La acción de unir desde esa pantalla queda reservada a administración.
- El **mapa POS** es operativo. Las acciones de unir y separar deben estar disponibles para administración, caja y mozos.
- El backend debe validar el rol, no solo ocultar botones en la interfaz.

---

## 5. Requisitos funcionales

### RF-01 — Unir mesas desde Diseño de Salón

El administrador puede seleccionar dos o más mesas de la misma área, elegir una mesa principal y confirmar la unión.

Criterios:

- Se seleccionan al menos dos mesas.
- Todas pertenecen a la misma área.
- Se indica explícitamente la mesa principal.
- La acción se refleja en el lienzo y en el panel lateral de mesas.

### RF-02 — Unir mesas desde el mapa del POS

El personal operativo puede crear una unión desde el mapa POS.

Criterios:

- Se ofrece un diálogo con las mesas disponibles.
- Se elige una mesa principal.
- El mapa se actualiza sin recargar la página.
- Si la mesa principal ya tiene un pedido abierto, las mesas libres pueden unirse a ella.

### RF-03 — Comanda única

Todas las líneas agregadas desde cualquier mesa del grupo pertenecen al pedido de la mesa principal.

Criterios:

- No se crea un segundo `Pedido` para las mesas secundarias.
- Al agregar un plato desde una mesa secundaria, el backend resuelve la principal.
- El KDS recibe una sola comanda por grupo.
- El total mostrado en todas las mesas del grupo es el total del pedido principal.

### RF-04 — Visualización del grupo

El grupo debe ser reconocible en todas las pantallas operativas.

Criterios:

- En el lienzo del Salón, la mesa principal muestra una insignia de grupo y las secundarias muestran a qué mesa están unidas.
- En el mapa POS, la tarjeta principal muestra el nombre compuesto (`M1 + M2`) y las secundarias indican `Unida a M1`.
- Al hacer clic en una mesa secundaria, se abre la cuenta de la mesa principal.
- En el POS de toma de pedido, el encabezado muestra todas las mesas del grupo.
- En KDS y en el listado de pedidos se muestra el nombre compuesto del grupo.

### RF-05 — Separación manual

El grupo puede separarse manualmente desde Salón o POS.

Criterios:

- La operación por defecto separa todo el grupo.
- La mesa principal conserva el pedido abierto, si existe.
- Las mesas secundarias vuelven a estado `libre`.
- Las mesas separadas dejan de compartir total y comanda.

### RF-06 — Separación automática al cobrar

Al cobrar un pedido grupal, todas las mesas del grupo se liberan y se separan.

Criterios:

- El cobro genera un solo comprobante.
- Al finalizar, ninguna mesa del grupo conserva `mesa_principal_id`.
- Todas las mesas quedan en estado `libre`.

### RF-07 — Liberación al cancelar o eliminar el pedido

Si el pedido grupal se cancela, se elimina o queda sin líneas:

- se liberan todas las mesas del grupo;
- se disuelve la unión;
- no quedan referencias a una mesa principal inexistente o a un grupo vacío.

### RF-08 — Bloqueo de movimiento de pedido grupal

No se permite mover un pedido que pertenece a un grupo con más de una mesa.

Criterios:

- El endpoint de mover mesa responde `422`.
- La interfaz deshabilita u oculta la acción con un mensaje claro: “Separe las mesas antes de mover el pedido”.

### RF-09 — Mesas disponibles

Las mesas que forman parte de un grupo no aparecen como destinos libres para otro pedido.

Criterios:

- Se excluyen principales con mesas unidas.
- Se excluyen mesas secundarias.
- Se excluyen mesas con pedido pendiente.
- Se excluyen mesas reservadas.

### RF-10 — Bloqueo de unión de dos cuentas abiertas

En el MVP no se pueden unir dos mesas que ya tienen pedidos abiertos independientes.

Criterios:

- Si la mesa principal tiene pedido abierto y las demás están libres, la unión se permite.
- Si una mesa secundaria tiene pedido abierto, la unión se rechaza con `422`.
- El mensaje debe indicar que primero se cobre, cancele o mueva la cuenta de la mesa secundaria.

### RF-11 — Unión con mesa principal ocupada

Se permite unir mesas libres a una mesa principal que ya tiene un pedido abierto.

Criterios:

- El pedido existente no se duplica.
- Las nuevas líneas se agregan al mismo pedido.
- La comanda enviada después incluye solo las líneas en borrador, como hoy.

### RF-12 — Restricción de área

Solo se pueden unir mesas de la misma área.

Criterios:

- El backend rechaza uniones con áreas distintas.
- La interfaz solo muestra mesas del área de la principal.

### RF-13 — Reservas

No se puede unir una mesa con una reserva activa.

Criterios:

- Se considera reserva activa la que esté en estado `pendiente` o `confirmada` y cuya fecha no haya vencido.
- La validación se aplica a todas las mesas involucradas, incluida la principal.

### RF-14 — Edición y eliminación de mesas

La unión no debe romper el CRUD de mesas.

Criterios:

- No se puede cambiar de área una mesa que pertenece a un grupo; primero debe separarse.
- No se puede eliminar una mesa con pedido pendiente.
- Si se elimina una mesa libre que pertenece a un grupo, primero se desvincula del grupo.
- Si se elimina la mesa principal sin pedido, las secundarias se desvinculan y liberan.

### RF-15 — KDS y listado de pedidos

Cocina y el listado de pedidos deben mostrar el grupo, no solo la mesa principal.

Criterios:

- El KDS muestra `M1 + M2 · Terraza`.
- El listado de pedidos muestra el nombre compuesto o un indicador de grupo.
- No se altera el contenido de las líneas ni los estados de cocina.

### RF-16 — Auditoría

La unión y separación deben registrar:

- usuario que ejecutó la acción;
- fecha y hora;
- mesas involucradas;
- mesa principal.

El MVP puede limitarse a `unida_por_id` y `unida_en` en la mesa principal, más logs de aplicación. Un historial completo de grupos queda para fase 2.

### RF-17 — Actualización en tiempo real

El mapa POS y la pantalla de pedido deben reflejar uniones y separaciones sin recargar manualmente.

Criterios:

- Se invalida la caché de `pos-mapa-mesas` después de unir o separar.
- Si existe WebSocket disponible, se emite un evento de actualización de mesas.
- El polling de respaldo sigue funcionando.

### RF-18 — Validación de rol

Las acciones de unir y separar deben validar el rol en el servidor.

Criterios:

- Administrador: puede unir/separar desde Salón y POS.
- Cajero y mozo: pueden unir/separar desde POS.
- Cocina: no puede unir/separar.
- Cualquier intento no autorizado responde `403`.

---

## 6. Reglas de negocio

| ID | Regla |
|---|---|
| RN-01 | Una mesa pertenece como máximo a un grupo a la vez. |
| RN-02 | La unión tiene un solo nivel: una mesa secundaria no puede ser principal de otra. |
| RN-03 | La mesa principal nunca tiene `mesa_principal_id`. |
| RN-04 | Solo existe un `Pedido` abierto por grupo, asociado a la mesa principal. |
| RN-05 | No se pueden unir dos mesas con pedidos abiertos independientes en el MVP. |
| RN-06 | Sí se pueden unir mesas libres a una principal con pedido abierto. |
| RN-07 | Todas las mesas del grupo deben pertenecer a la misma área. |
| RN-08 | No se unen mesas con reserva activa. |
| RN-09 | Al cobrar, cancelar o eliminar el pedido, el grupo se libera y se separa obligatoriamente. |
| RN-10 | Al separar manualmente, la principal conserva el pedido y las secundarias quedan libres. |
| RN-11 | No se puede mover un pedido grupal. |
| RN-12 | No se puede cambiar de área una mesa unida. |
| RN-13 | No se puede eliminar una mesa con pedido pendiente. |
| RN-14 | El total del grupo es siempre el total del pedido de la mesa principal. |
| RN-15 | La unión no crea un pedido vacío por sí sola. |
| RN-16 | Unir o separar no modifica precios, líneas, estados de cocina ni datos fiscales. |

---

## 7. Requisitos no funcionales

| ID | Requisito |
|---|---|
| RNF-01 | La consulta del mapa de mesas no debe degradarse de forma significativa; se debe evitar el problema N+1. |
| RNF-02 | Unir y separar deben ejecutarse dentro de una transacción con bloqueo de las mesas involucradas. |
| RNF-03 | Los cambios deben ser compatibles con pedidos y mesas existentes; todas las columnas nuevas son nullable. |
| RNF-04 | La funcionalidad debe cubrirse con pruebas de integración backend y verificación de tipos/build frontend. |
| RNF-05 | La interfaz debe mantener los patrones visuales existentes y ser usable con teclado. |
| RNF-06 | No debe romper el flujo actual de POS, KDS, cobro, comprobantes ni reportes. |
| RNF-07 | Los errores deben ser claros y accionables para el usuario operativo. |
| RNF-08 | La migración debe poder revertirse sin pérdida de datos de pedidos. |

---

## 8. Flujos principales

### 8.1 Unión desde Diseño de Salón

```text
Administrador
  └─ Abre Diseño de Salón
       └─ Pulsa "Unir mesas"
            ├─ Selecciona área
            ├─ Marca mesas
            ├─ Elige mesa principal
            └─ Confirma
                 └─ Backend valida y guarda mesa_principal_id
                      └─ Lienzo y panel muestran el grupo
```

### 8.2 Unión desde POS y primera comanda

```text
Mozo
  └─ Abre mapa POS
       └─ Pulsa "Unir mesas"
            ├─ Selecciona mesa principal (puede tener pedido)
            ├─ Selecciona mesas libres
            └─ Confirma
                 └─ Mapa muestra grupo
                      └─ Abre mesa principal o secundaria
                           └─ Agrega platos
                                └─ Todas las líneas van al pedido principal
                                     └─ Envía comanda
                                          └─ KDS muestra una sola comanda
```

### 8.3 Cobro y separación obligatoria

```text
Cajero
  └─ Abre cuenta del grupo
       └─ Cobra
            ├─ Se calcula un solo total
            ├─ Se genera un solo comprobante
            ├─ Se liberan todas las mesas
            └─ Se disuelve la unión
```

### 8.4 Separación manual

```text
Usuario autorizado
  └─ Pulsa "Separar mesas"
       ├─ Backend desvincula secundarias
       ├─ Principal conserva pedido, si existe
       └─ Secundarias quedan libres
```

---

## 9. Criterios de aceptación

### CA-01 — Unión básica

**Dado** dos mesas libres de la misma área,
**cuando** se unen indicando una principal,
**entonces** ambas quedan vinculadas y solo la principal puede tener pedido.

### CA-02 — Comanda única

**Dado** un grupo con una mesa principal con pedido,
**cuando** se agrega un plato desde una mesa secundaria,
**entonces** la línea pertenece al pedido de la principal y no se crea otro pedido.

### CA-03 — Cobro

**Dado** un grupo con pedido pendiente,
**cuando** se cobra,
**entonces** se genera un solo comprobante y todas las mesas quedan libres y separadas.

### CA-04 — Mover grupo

**Dado** un pedido de un grupo con más de una mesa,
**cuando** se intenta mover a otra mesa,
**entonces** el backend responde `422` y no modifica nada.

### CA-05 — Dos cuentas abiertas

**Dado** dos mesas con pedidos abiertos,
**cuando** se intenta unirlas,
**entonces** la unión se rechaza con `422`.

### CA-06 — Principal ocupada + mesa libre

**Dado** una mesa principal con pedido abierto y una mesa libre,
**cuando** se unen,
**entonces** la unión se permite y la mesa libre agrega líneas al mismo pedido.

### CA-07 — Áreas distintas

**Dado** dos mesas de áreas diferentes,
**cuando** se intenta unirlas,
**entonces** la unión se rechaza con `422`.

### CA-08 — Reserva activa

**Dado** una mesa con reserva activa,
**cuando** se intenta unir,
**entonces** la unión se rechaza con `422`.

### CA-09 — Separación manual

**Dado** un grupo con pedido abierto,
**cuando** se separa manualmente,
**entonces** la principal conserva el pedido y las secundarias quedan libres.

### CA-10 — Visualización

**Dado** un grupo existente,
**cuando** se abre el mapa POS, el POS de pedido o el KDS,
**entonces** todas las pantallas muestran el nombre compuesto del grupo.

---

## 10. Riesgos y dependencias

| Riesgo | Impacto | Mitigación |
|---|---|---|
| Uniones huérfanas por errores de datos | Alto | Validación en servicio, transacciones y pruebas de integridad. |
| Dos usuarios unen la misma mesa a la vez | Medio | Bloqueo de filas dentro de transacción. |
| Mover pedido grupal deja mesas inconsistentes | Alto | Bloquear la operación en MVP. |
| Eliminar mesa principal con pedido | Alto | Bloquear si hay pedido pendiente. |
| Cambios en mapa POS afectan otros módulos | Medio | Mantener campos actuales y agregar `grupo` como extensión opcional. |
| KDS muestra solo la principal | Bajo | Agregar `nombre_grupo` sin cambiar el contrato existente de líneas. |

Dependencias:

- Migración y modelo `Mesa`.
- Servicio de unión.
- Endpoints de mesas.
- Adaptación de `PosController`, `PedidoController` y `ColaCocinaService`.
- Componentes de Salón y POS.

---

## 11. Decisiones confirmadas

1. La unión y separación se pueden realizar tanto desde **Diseño de Salón** como desde el **mapa POS**.
2. Se permite unir mesas libres a una mesa principal con pedido abierto.
3. En el MVP se bloquea la unión de dos mesas que ya tienen pedidos abiertos independientes.
4. Al cobrar, el grupo se separa obligatoriamente.
5. Solo se pueden unir mesas de la misma área.
6. La comanda, el carrito, el total y el comprobante son únicos por grupo.
