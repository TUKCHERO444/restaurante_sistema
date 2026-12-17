# Lista de tareas — Unión de mesas y comanda única

**Proyecto:** Sistema de Restaurante (POS + Gestión + Facturación)
**Referencias:** `REQUISITOS_UNION_MESAS.md`, `DISENO_TECNICO_UNION_MESAS.md`
**Fecha:** 2026-11-02
**Estado:** Pendiente de implementación

---

## 1. Convenciones

| Valor | Significado |
|---|---|
| `P0` | Bloqueante para el MVP |
| `P1` | Necesario para completar la feature |
| `P2` | Mejora o deuda posterior |
| `Pendiente` | No iniciado |
| `En curso` | En desarrollo |
| `Hecho` | Implementado y verificado |

Regla de avance: no se considera terminada una tarea si no incluye su validación mínima (prueba, typecheck, build o verificación manual según corresponda).

---

## 2. Resumen por fases

| Fase | Objetivo | Tareas |
|---|---|---:|
| 0 | Documentación y acuerdos | 3 |
| 1 | Base de datos y modelo | 5 |
| 2 | Dominio y API backend | 19 |
| 3 | Frontend Salón, POS y KDS | 12 |
| 4 | Pruebas y QA | 6 |
| 5 | Documentación y despliegue | 5 |
| **Total** | | **50** |

---

## 3. Fase 0 — Documentación y acuerdos

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-00 | Redactar requisitos funcionales y reglas de negocio | P0 | — | `backend/docs/REQUISITOS_UNION_MESAS.md` | Documento revisado y aprobado |
| T-00b | Redactar diseño técnico | P0 | T-00 | `backend/docs/DISENO_TECNICO_UNION_MESAS.md` | Modelo, API, frontend y pruebas definidos |
| T-00c | Redactar lista de tareas | P0 | T-00b | `backend/docs/TAREAS_UNION_MESAS.md` | Tareas ordenadas con dependencias y criterios |

---

## 4. Fase 1 — Base de datos y modelo

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-01 | Crear migración `add_union_fields_to_mesas_table` con `mesa_principal_id`, `unida_en`, `unida_por_id` e índice | P0 | T-00b | `backend/database/migrations/2026_11_02_000100_add_union_fields_to_mesas_table.php` | `php artisan migrate` y `migrate:rollback` funcionan |
| T-02 | Actualizar `Mesa::$fillable` y agregar relaciones `principal()`, `unidas()`, `unidaPor()` | P0 | T-01 | `backend/app/Models/Mesa.php` | Las relaciones cargan correctamente en pruebas |
| T-03 | Agregar helpers `estaUnida()`, `esPrincipalDeGrupo()`, `tienePedidoPendiente()`, accessor `nombre_grupo` y scopes de disponibilidad | P0 | T-02 | `backend/app/Models/Mesa.php` | Se usa en servicio y serialización sin errores |
| T-04 | Verificar `MesaFactory` y agregar estado de prueba para mesa unida si hace falta | P1 | T-02 | `backend/database/factories/MesaFactory.php` | Los tests pueden crear grupos fácilmente |
| T-05 | Revisar convención de timestamps y llaves foráneas con `ModeloBase` | P0 | T-01 | `backend/app/Models/ModeloBase.php`, migración | No hay errores de columnas `created_at`/`updated_at` |

---

## 5. Fase 2 — Dominio y API backend

### 5.1 Servicio de unión

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-06 | Crear `UnionMesasService` con `resolverPrincipal()` y `mesasDelGrupo()` | P0 | T-02, T-03 | `backend/app/Services/Salon/UnionMesasService.php` | Resuelve principal y grupo con pruebas unitarias o de integración |
| T-07 | Implementar `unir()` con transacción, bloqueo y validaciones de área, pedido, reserva y grupo | P0 | T-06 | `backend/app/Services/Salon/UnionMesasService.php` | Unión válida persiste; casos inválidos lanzan `422` |
| T-08 | Implementar `separar()` y `liberarGrupo()` | P0 | T-06 | `backend/app/Services/Salon/UnionMesasService.php` | Separar deja principal con pedido y secundarias libres; liberar deja todo libre |
| T-09 | Implementar `validarNoMovible()` | P0 | T-06 | `backend/app/Services/Salon/UnionMesasService.php` | Pedido grupal no se puede mover |

### 5.2 Endpoints de mesas

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-10 | Crear `UnirMesasRequest` | P0 | T-07 | `backend/app/Http/Requests/UnirMesasRequest.php` | Valida principal y lista de mesas |
| T-11 | Agregar rutas `POST /mesas/unir` y `POST /mesas/{mesa}/separar` con middleware de rol | P0 | T-07, T-10 | `backend/routes/api.php` | Rutas registradas y protegidas |
| T-12 | Inyectar servicio en `MesaController` y agregar `unir()`/`separar()` | P0 | T-07, T-11 | `backend/app/Http/Controllers/Api/V1/MesaController.php` | Endpoints responden con grupo y mensaje |
| T-13 | Actualizar `MesaController@index` y `@show` para cargar `principal` y `unidas` | P1 | T-02 | `backend/app/Http/Controllers/Api/V1/MesaController.php` | El frontend recibe datos de grupo |
| T-14 | Actualizar `MesaController@update` y `@destroy` para grupos | P0 | T-08 | `backend/app/Http/Controllers/Api/V1/MesaController.php` | No se rompe integridad al editar/eliminar |

### 5.3 POS y pedidos

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-15 | Extender `mapaMesas()` con `grupo`, total compartido y resolución de principal | P0 | T-06 | `backend/app/Http/Controllers/Api/V1/PosController.php` | Mapa devuelve grupo correcto para principal y secundarias |
| T-16 | Extender `obtenerPedido()` con `mesa_principal` y `mesas_grupo`; resolver principal | P0 | T-06 | `backend/app/Http/Controllers/Api/V1/PosController.php` | Abrir mesa secundaria devuelve pedido de la principal |
| T-17 | Adaptar `agregarPlato()` para resolver principal y validar `pedido_id` | P0 | T-06 | `backend/app/Http/Controllers/Api/V1/PosController.php` | Platos desde secundaria van al pedido principal |
| T-18 | Adaptar `mesasDisponibles()` para excluir grupos y mesas unidas | P0 | T-06 | `backend/app/Http/Controllers/Api/V1/PosController.php` | No se ofrecen mesas de grupos como destinos |
| T-19 | Adaptar `moverMesa()` con `validarNoMovible()` | P0 | T-09 | `backend/app/Http/Controllers/Api/V1/PosController.php` | Pedido grupal responde `422` |
| T-20 | Reemplazar `liberarMesa()` por `liberarGrupo()` en cobro y eliminación de líneas | P0 | T-08 | `backend/app/Http/Controllers/Api/V1/PosController.php` | Cobrar o vaciar pedido libera todo el grupo |
| T-21 | Adaptar `PedidoController@store` para resolver principal al crear pedido | P1 | T-06 | `backend/app/Http/Controllers/Api/V1/PedidoController.php` | Un pedido nunca apunta a una secundaria |
| T-22 | Adaptar `PedidoController@update`, `checkout`, `cancelar` y `destroy` para grupos | P0 | T-08 | `backend/app/Http/Controllers/Api/V1/PedidoController.php` | Cierres liberan y separan el grupo; cambio de mesa grupal se bloquea |
| T-23 | Extender `ColaCocinaService` con `nombre_grupo` y mesas del grupo | P1 | T-03 | `backend/app/Services/Cocina/ColaCocinaService.php` | KDS recibe nombre compuesto |

### 5.4 Eventos

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-24 | Crear evento `MesasActualizadas` y emitirlo al unir/separar | P2 | T-07, T-08 | `backend/app/Events/MesasActualizadas.php`, `backend/routes/channels.php` | El mapa se actualiza sin esperar polling; opcional si se decide solo invalidación local |

---

## 6. Fase 3 — Frontend

### 6.1 Tipos y servicios

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-25 | Agregar `GrupoMesaInfo`, campos de grupo en `Mesa`, `PedidoMesaData` y `CocinaPedido` | P0 | T-15, T-16, T-23 | `frontend/src/types/index.ts` | `tsc` sin errores de tipos |
| T-26 | Agregar `unir()` y `separar()` a `mesasService`; actualizar tipos de `posService` | P0 | T-25 | `frontend/src/services/mesas.service.ts`, `frontend/src/services/pos.service.ts` | Servicios consumen los nuevos endpoints |

### 6.2 Diseño de Salón

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-27 | Crear `UnirMesasDialog` reutilizable | P0 | T-25, T-26 | `frontend/src/components/salon/UnirMesasDialog.tsx` | Permite elegir área, mesas y principal; valida mínimo dos mesas |
| T-28 | Integrar unir/separar en `SalonDesignerPage` | P0 | T-27, T-12 | `frontend/src/pages/SalonDesignerPage.tsx` | Mutaciones, toasts e invalidación de caché funcionan |
| T-29 | Mostrar grupo en `MesaCanvas` y `GestorAreas` | P1 | T-28 | `frontend/src/components/MesaCanvas.tsx`, `frontend/src/components/GestorAreas.tsx` | Principal y secundarias se distinguen visualmente |

### 6.3 Mapa POS

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-30 | Integrar `UnirMesasDialog` en `PosMapaPage` | P0 | T-27, T-15 | `frontend/src/pages/PosMapaPage.tsx` | Se puede unir desde POS y el mapa se refresca |
| T-31 | Extender `MesaPosCard` con estado de grupo y navegación a principal | P0 | T-25 | `frontend/src/components/pos/MesaPosCard.tsx`, `frontend/src/pages/PosMapaPage.tsx` | Mesa secundaria abre la cuenta principal y muestra “Unida a…” |

### 6.4 Toma de pedido

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-32 | Mostrar grupo en encabezado y agregar botón “Separar mesas” | P0 | T-16, T-26 | `frontend/src/pages/PosPedidoPage.tsx` | Encabezado muestra todas las mesas; separar funciona |
| T-33 | Deshabilitar “Mover mesa” para pedidos grupales y redirigir mesa secundaria a principal | P0 | T-19, T-32 | `frontend/src/pages/PosPedidoPage.tsx` | No se puede mover grupo; URL secundaria redirige |

### 6.5 KDS, pedidos y tiempo real

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-34 | Mostrar nombre de grupo en listado de pedidos | P1 | T-23 | `frontend/src/pages/PedidosPage.tsx` | Columna de mesa usa `nombre_grupo` |
| T-35 | Mostrar nombre de grupo en KDS | P1 | T-23, T-25 | `frontend/src/components/cocina/ContenedorComandas.tsx` | Ticket muestra `M1 + M2 · Área` |
| T-36 | Suscribir `mesas.actualizadas` e invalidar cachés | P2 | T-24 | `frontend/src/pages/PosMapaPage.tsx`, `frontend/src/pages/PosPedidoPage.tsx` | Unión/separación se refleja en tiempo real |

---

## 7. Fase 4 — Pruebas y QA

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-37 | Crear `UnionMesasTest` con casos de unión, separación y validaciones | P0 | T-07, T-08, T-12 | `backend/tests/Feature/UnionMesasTest.php` | Todos los casos mínimos pasan |
| T-38 | Probar comanda única desde mesa secundaria | P0 | T-17 | `backend/tests/Feature/UnionMesasTest.php` | Existe un solo pedido y las líneas pertenecen a la principal |
| T-39 | Probar cobro y liberación de grupo | P0 | T-20, T-22 | `backend/tests/Feature/UnionMesasTest.php` | Un comprobante y todas las mesas libres |
| T-40 | Actualizar pruebas de contrato POS/KDS/eventos | P1 | T-15, T-23 | `backend/tests/Feature/ApiContratoPayloadTest.php`, `BroadcastEventosTest.php`, `CocinaKdsTest.php` | Suite relevante en verde |
| T-41 | Ejecutar `npx tsc -b` y `npm run build` | P0 | T-25 a T-36 | `frontend/` | Sin errores de tipos ni build |
| T-42 | QA manual de flujos completos | P0 | T-28, T-30, T-32, T-37 | Aplicación completa | Unir, pedir, enviar comanda, cobrar y separar manualmente sin errores |

---

## 8. Fase 5 — Documentación y despliegue

| ID | Tarea | Prioridad | Depende de | Archivos | Criterio de terminado |
|---|---|---|---|---|---|
| T-43 | Actualizar contrato API | P1 | T-11, T-15, T-16 | `backend/docs/CONTRATO_API_FRONTEND.md` | Endpoints y payloads documentados |
| T-44 | Actualizar documentación de Mesas y POS | P1 | T-28, T-30, T-32 | `frontend/docs/MODULO_MESAS.md`, `frontend/docs/MODULO_POS.md` | Refleja unión, separación y comanda única |
| T-45 | Verificar migración y rollback en base limpia | P0 | T-01 | `backend/` | `migrate:fresh --seed` y rollback funcionan |
| T-46 | Desplegar backend y luego frontend | P0 | T-37 a T-45 | Entorno de despliegue | Feature operativa sin regresiones |
| T-47 | Smoke test post-despliegue | P0 | T-46 | Entorno real | Unión, comanda única, cobro y separación correctos |

---

## 9. Orden de ejecución recomendado

### Ruta crítica

```text
T-00 → T-00b → T-00c
  → T-01 → T-02 → T-03
  → T-06 → T-07 → T-08 → T-09
  → T-10 → T-11 → T-12
  → T-15 → T-16 → T-17 → T-18 → T-19 → T-20
  → T-21 → T-22
  → T-25 → T-26 → T-27
  → T-28 → T-30 → T-31 → T-32 → T-33
  → T-37 → T-38 → T-39 → T-41 → T-42
  → T-45 → T-46 → T-47
```

### Trabajo que puede hacerse en paralelo

- T-13/T-14 (CRUD de mesas) con T-15/T-16 (mapa POS).
- T-23 (KDS backend) con T-25/T-26 (tipos/servicios frontend).
- T-27 (diálogo) con T-29 (visualización en canvas).
- T-34/T-35 (KDS frontend) con T-37 (pruebas backend).

---

## 10. Definición de terminado (Definition of Done)

La feature se considera terminada cuando:

- [ ] La migración se aplica y revierte sin errores.
- [ ] Se puede unir mesas desde Diseño de Salón y desde el mapa POS.
- [ ] Se puede separar manualmente desde ambas pantallas.
- [ ] Todas las líneas de un grupo pertenecen a un único pedido.
- [ ] El KDS muestra una sola comanda con el nombre compuesto del grupo.
- [ ] El cobro genera un solo comprobante.
- [ ] Al cobrar, cancelar o vaciar el pedido, todas las mesas quedan libres y separadas.
- [ ] No se puede mover un pedido grupal.
- [ ] No se pueden unir mesas de áreas distintas.
- [ ] No se pueden unir dos mesas con pedidos abiertos.
- [ ] No se puede unir una mesa con reserva activa.
- [ ] Las mesas de un grupo no aparecen como disponibles para otros pedidos.
- [ ] El backend valida roles y responde `403`/`422` correctamente.
- [ ] Las pruebas backend relevantes pasan.
- [ ] `npx tsc -b` y `npm run build` pasan.
- [ ] QA manual de los flujos principales completado.
- [ ] Documentación de API, Mesas y POS actualizada.

---

## 11. Backlog fase 2

| ID | Tarea | Prioridad |
|---|---|---|
| B-01 | Fusionar pedidos existentes al unir dos mesas ocupadas | P2 |
| B-02 | Separación parcial de mesas conservando grupo | P2 |
| B-03 | Mover grupo completo a otra área | P2 |
| B-04 | Historial de uniones y separaciones | P2 |
| B-05 | Reservas grupales | P2 |
| B-06 | Conectores visuales entre mesas en el lienzo | P2 |
| B-07 | Comando de diagnóstico/reparación de uniones huérfanas | P2 |
