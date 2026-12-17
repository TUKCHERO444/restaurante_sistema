# Diseño técnico — Módulo KDS

**Proyecto:** Sistema de Restaurante (POS + Gestión + Facturación)
**Stack actual:** `frontend/` React 19 + Vite + TanStack Query · `backend/` Laravel 12 API + Sanctum · MySQL (tests SQLite)
**Referencia funcional:** `backend/docs/REQUISITOS_KDS.md`
**Fecha:** 2026-10-31
**Estado:** MVP y fase 3 (tiempo real con Reverb + polling de respaldo) implementados. Pendientes de fase 2: estaciones, sonido y pantalla completa.
**Objetivo:** aterrizar los requisitos del KDS en cambios concretos sobre el código existente.

---

## 1. Brechas reales detectadas en el código

| Brecha | Evidencia actual |
|---|---|
| Falta estado `preparado` | Enum en `backend/database/migrations/2026_10_17_001400_create_pedido_detalles_table.php:18` |
| No hay fechas ni responsables por transición | `PedidoDetalle::$fillable` solo tiene `estado` (`backend/app/Models/PedidoDetalle.php:9-16`) |
| POS permite editar/borrar líneas en cocina | `PosController@actualizarCantidad`, `@guardarNota`, `@eliminarLinea` sin validar estado (`PosController.php:234-288`) |
| API genérica acepta estados arbitrarios | `PedidoDetalleController::reglas()` acepta `pendiente,en_cocina,servido` (`PedidoDetalleController.php:45-57`) y `PedidoController@update` acepta `estado` (`PedidoController.php:283-297`) |
| Cobro no valida cocina | `PosController@cobrar` (`:350-442`) y `PedidoController@checkout` (`:182-260`) completan sin revisar líneas |
| No existe autorización por rol | Rutas solo con `auth:sanctum` (`routes/api.php:55-140`); `bootstrap/app.php:16-18` sin alias |
| No existe cola ni transiciones KDS | No hay `CocinaController`, servicios ni eventos |
| Reverb listo pero sin uso | `.env` y `config/broadcasting.php` configurados; `routes/channels.php` solo canal de usuario |
| Frontend sin KDS | Router sin `/admin/cocina` (`router.tsx:60-80`), menú sin módulo (`navigation.ts:11-30`), tipo de estado incompleto (`types/index.ts:131-142`), badge sin `preparado` (`StatusBadge.tsx:20-21`) |
| POS sin ciclo de entrega | `PosPedidoPage` no hace polling del pedido (`:62-66`), carrito no muestra estados ni “Entregado” (`CarritoPanel.tsx`), cobro no se bloquea |

---

## 2. Decisiones cerradas

1. Cuatro estados: `pendiente → en_cocina → preparado → servido`.
2. `preparado` = listo en cocina; `servido` = entregado en mesa/despachado.
3. Cocina/admin marcan `iniciar` y `preparado`; mozo/admin marcan `entregar`.
4. El cobro (ambos caminos) exige todas las líneas `servido`.
5. MVP: una estación, polling 5 s, sin WebSocket obligatorio.
6. La lógica de transición vive en un servicio, no en controladores ni React.

---

## 3. Modelo de datos

### 3.1 Migración `pedido_detalles`

Recomendado: cambiar `estado` de `ENUM` a `VARCHAR(20)` para evitar fragilidad en SQLite/tests y futuros `ALTER ENUM`.

```php
Schema::table('pedido_detalles', function (Blueprint $table) {
    $table->string('estado', 20)->default('pendiente')->change();
    $table->timestamp('enviado_en')->nullable()->after('estado');
    $table->timestamp('inicio_en')->nullable()->after('enviado_en');
    $table->timestamp('preparado_en')->nullable()->after('inicio_en');
    $table->foreignId('preparado_por_id')->nullable()->after('preparado_en')
          ->constrained('usuarios')->nullOnDelete();
    $table->timestamp('servido_en')->nullable()->after('preparado_por_id');
    $table->foreignId('servido_por_id')->nullable()->after('servido_en')
          ->constrained('usuarios')->nullOnDelete();
    $table->unsignedTinyInteger('prioridad')->default(0)->after('servido_por_id');
    $table->index(['estado', 'creado_en']);
    $table->index(['pedido_id', 'estado']);
});

DB::table('pedido_detalles')->whereNull('enviado_en')
    ->update(['enviado_en' => DB::raw('creado_en')]);
```

Notas:

- `down()` debe mapear `preparado → servido` antes de volver al enum antiguo.
- `enviado_en` se asegura en el modelo para no depender de cada controlador:

```php
protected static function booted(): void
{
    static::creating(function (self $detalle): void {
        $detalle->enviado_en ??= now();
    });
}
```

- `prioridad` queda por línea (según requisitos), pero el orden del ticket usará `MAX(prioridad)` como prioridad efectiva del pedido.

### 3.2 Nueva tabla `pedido_detalle_eventos`

```php
Schema::create('pedido_detalle_eventos', function (Blueprint $table) {
    $table->id();
    $table->foreignId('pedido_detalle_id')->constrained('pedido_detalles')->cascadeOnDelete();
    $table->string('estado_anterior', 20)->nullable();
    $table->string('estado_nuevo', 20);
    $table->foreignId('usuario_id')->nullable()->constrained('usuarios')->nullOnDelete();
    $table->string('origen', 10)->default('sistema'); // kds | pos | sistema
    $table->string('motivo', 255)->nullable();
    $table->timestamp('creado_en')->nullable();
    $table->index(['pedido_detalle_id', 'creado_en']);
    $table->index('creado_en');
});
```

Modelo `PedidoDetalleEvento extends ModeloBase` con `UPDATED_AT = null`, relación `eventos()` en `PedidoDetalle`.

### 3.3 Fase 2 (no MVP)

- `estaciones` (`nombre`, `activo`, `orden`).
- `productos.estacion_id` y `pedido_detalles.estacion_id` nullable.
- Se recomienda diferirlo: agregar una FK ahora sin catálogo ni UI suma complejidad sin valor en MVP.

### 3.4 Configuración

Usar la tabla existente `configuraciones` (`2026_10_17_000400_create_configuraciones_table.php`), con defaults en el servicio:

`kds_refresco_segundos=5`, `kds_umbral_verde_min=10`, `kds_umbral_ambar_min=20`, `kds_alerta_preparado_min=5`.

---

## 4. Backend

### 4.1 Middleware de rol

`app/Http/Middleware/EnsureRole.php` y alias en `bootstrap/app.php`:

```php
$middleware->alias(['rol' => \App\Http\Middleware\EnsureRole::class]);
```

```php
public function handle(Request $request, Closure $next, string ...$roles): Response
{
    abort_unless(
        $request->user() && in_array($request->user()->rol, $roles, true),
        403,
        'No tiene permiso para realizar esta acción.',
    );

    return $next($request);
}
```

### 4.2 Servicio de dominio

`app/Services/Cocina/LineaEstadoService.php`

```php
private const ACCIONES = [
    'iniciar'   => ['desde' => ['pendiente', 'en_cocina'], 'hacia' => 'en_cocina', 'roles' => ['cocina', 'administrador']],
    'preparado' => ['desde' => ['en_cocina', 'preparado'], 'hacia' => 'preparado', 'roles' => ['cocina', 'administrador']],
    'entregar'  => ['desde' => ['preparado', 'servido'],  'hacia' => 'servido',  'roles' => ['mozo', 'administrador']],
];
```

Responsabilidades:

- Validar rol del actor además del middleware.
- Validar secuencia (`422` si el estado actual no está en `desde`).
- Idempotencia: si ya está en `hacia`, devolver 200 sin crear evento.
- Transacción con `PedidoDetalle::whereKey($id)->lockForUpdate()`.
- Setear `inicio_en` / `preparado_en` / `servido_en` y responsables solo la primera vez.
- Crear exactamente un `PedidoDetalleEvento`.
- Método `detallesSinServir(Pedido $pedido)` para ambos checkouts.

### 4.3 Servicio de consulta

`app/Services/Cocina/ColaCocinaService.php`

- Consulta pedidos `estado = pendiente` con al menos una línea activa.
- Eager loading `mesa.area`, `usuario`, `detalles.producto` (sin precios).
- Origen derivado: `mesa_id` → `mesa`; con `reparto` → `delivery`; resto → `mostrador`.
- Orden: `prioridad efectiva DESC`, luego `MIN(enviado_en) ASC` (estable mientras el ticket mantenga su línea más antigua).
- Resumen y `tiempo_medio_preparacion_seg`.
- `servidor_en` para corregir desfase de reloj.

### 4.4 Controladores y rutas

Nuevo `Api/V1/CocinaController`:

- `cola()`, `iniciarLinea()`, `marcarPreparado()`, `iniciarPedido()`, `marcarPreparadoPedido()`, `prioridad()`.

En `PosController` (o controlador dedicado):

- `entregarLinea()`, `entregarPedido()`.

Rutas:

```php
Route::middleware(['auth:sanctum', 'rol:cocina,administrador'])
    ->prefix('cocina')->group(function (): void {
        Route::get('cola', [CocinaController::class, 'cola']);
        Route::post('detalles/{detalle}/iniciar', [CocinaController::class, 'iniciarLinea']);
        Route::post('detalles/{detalle}/preparado', [CocinaController::class, 'marcarPreparado']);
        Route::post('detalles/{detalle}/prioridad', [CocinaController::class, 'prioridad']);
        Route::post('pedidos/{pedido}/iniciar', [CocinaController::class, 'iniciarPedido']);
        Route::post('pedidos/{pedido}/preparado', [CocinaController::class, 'marcarPreparadoPedido']);
    });

Route::middleware(['auth:sanctum', 'rol:mozo,administrador'])
    ->prefix('pos')->group(function (): void {
        Route::post('detalle/{detalle}/entregar', [PosController::class, 'entregarLinea']);
        Route::post('pedido/{pedido}/entregar', [PosController::class, 'entregarPedido']);
    });
```

Los endpoints de escritura llevan `throttle:60,1`.

### 4.5 Resources y Form Requests

- `LineaCocinaResource`: sin `precio`, `costo`, stock ni datos fiscales.
- `PedidoCocinaResource`: pedido + mesa/área + usuario + líneas activas.
- `EntregarLineaRequest`, `PrioridadRequest` para validar payloads; las acciones sin cuerpo no lo necesitan.

### 4.6 Cambios obligatorios en código existente

| Archivo | Cambio |
|---|---|
| `PosController@actualizarCantidad` | Si `estado !== 'pendiente'` → 422 “La línea ya está en cocina; no se puede modificar.” |
| `PosController@guardarNota` | Igual que cantidad |
| `PosController@eliminarLinea` | Bloquear `en_cocina`, `preparado`, `servido` |
| `PosController@cobrar` | Antes de totales, `detallesSinServir > 0` → 422 con `detalles_pendientes`; bloquear pedido con `lockForUpdate` |
| `PedidoController@updateDetalle` / `@removeDetalle` | Mismos bloqueos por estado |
| `PedidoController@checkout` | Misma validación que `cobrar` |
| `PedidoController::reglas()` | Quitar `estado` del update o restringirlo a admin |
| `PedidoDetalleController` | Quitar `estado` de reglas de escritura; el estado solo cambia por servicios |
| `PedidoDetalle` | Agregar casts, columnas, relaciones `eventos()`, `preparadoPor()`, `servidoPor()` |

Regla de cobro común:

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

---

## 5. Contrato API (resumen)

| Método y ruta | Rol | Resultado |
|---|---|---|
| `GET /cocina/cola` | cocina/admin | Cola agrupada + resumen + `servidor_en` |
| `POST /cocina/detalles/{detalle}/iniciar` | cocina/admin | `en_cocina` + `inicio_en` |
| `POST /cocina/detalles/{detalle}/preparado` | cocina/admin | `preparado` + `preparado_en` |
| `POST /cocina/pedidos/{pedido}/iniciar` | cocina/admin | `{actualizados, omitidos, resumen}` |
| `POST /cocina/pedidos/{pedido}/preparado` | cocina/admin | `{actualizados, omitidos, resumen}` |
| `POST /cocina/detalles/{detalle}/prioridad` | cocina/admin | Línea actualizada |
| `POST /pos/detalle/{detalle}/entregar` | mozo/admin | `servido` + `servido_en` + `servido_por_id` + `pedido_listo_para_cobro` |
| `POST /pos/pedido/{pedido}/entregar` | mozo/admin | `{actualizados, omitidos, pedido_listo_para_cobro}` |

Errores: `401` sin token, `403` rol no autorizado, `422` transición inválida/cobro bloqueado, `429` rate limit. El frontend ya normaliza con `mensajeError()`.

---

## 6. Frontend

### 6.1 Tipos

- `types/index.ts:138`: `estado: 'pendiente' | 'en_cocina' | 'preparado' | 'servido'`.
- Agregar campos opcionales: `enviado_en`, `inicio_en`, `preparado_en`, `servido_en`, `prioridad`.
- Crear `types/cocina.ts` con `ColaCocina`, `TicketCocina`, `LineaCocina`, `ResumenCocina`.

### 6.2 Archivos nuevos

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
```

### 6.3 Modificaciones

| Archivo | Cambio |
|---|---|
| `routes/router.tsx` | Ruta `/admin/cocina` envuelta en guardia de rol |
| `config/navigation.ts` | `Modulo` con `roles?: Rol[]`; agregar Cocina |
| `components/Sidebar.tsx` | Filtrar módulos por rol; icono `ChefHat` |
| `hooks/useAuth.ts` / `LoginPage` | Redirigir `cocina` a `/admin/cocina` |
| `StatusBadge.tsx` | Agregar `preparado` |
| `PosPedidoPage.tsx` | `refetchInterval: 5000` con mesa abierta; mutaciones de entrega; bloqueo de cobro |
| `CarritoPanel.tsx` | Badge por línea, botón “Entregado en mesa” en `preparado`, deshabilitar stepper/nota/borrar si no es `pendiente` |
| `CobroDialog.tsx` | Recibir `motivoBloqueo` y deshabilitar confirmación |

### 6.4 Comportamiento

```tsx
useQuery({
  queryKey: ['cocina-cola', estacionId],
  queryFn: () => cocinaService.cola(estacionId),
  refetchInterval: 5000,
  refetchIntervalInBackground: false,
  staleTime: 2000,
  refetchOnWindowFocus: true,
});
```

- Tres columnas: Pendiente, En cocina, Preparado. `servido` sale del KDS.
- Un solo `setInterval` de 1 s en `useReloj`; componentes de ticket memoizados.
- Mutaciones optimistas con `onMutate`/rollback, siguiendo el patrón de `PosPedidoPage.tsx:112-168`.
- Desfase de reloj: `offset = servidor_en - Date.now()` aplicado en `tiempo.ts`.
- Sonido con activación explícita y persistencia en `localStorage`.
- `document.title = \`(${pendientes}) Cocina\``.
- Pantalla completa con `requestFullscreen()`.

---

## 7. Pruebas

Backend, siguiendo el patrón existente de `tests/Feature/ApiContratoPayloadTest.php` (`RefreshDatabase`, `actingAs($usuario, 'sanctum')`):

- `tests/Feature/CocinaKdsTest.php`: cola, orden, exclusión de `servido`, transiciones válidas/inválidas, idempotencia, permisos, auditoría, cobro bloqueado, segunda ronda, bloqueo de edición/borrado.
- `tests/Feature/CocinaKdsContratoTest.php`: payloads sin body, `message` legible, `detalles_pendientes`.

No hay runner frontend instalado; para fase 2 añadir `vitest` + `@testing-library/react` + `jsdom`.

---

## 8. Orden de implementación

1. Migración de estados + columnas + eventos + índices.
2. `EnsureRole` y rutas protegidas.
3. `LineaEstadoService` + `ColaCocinaService`.
4. `CocinaController` + endpoints de entrega en POS.
5. Guardas en `PosController` y `PedidoController` + bloqueo de cobro.
6. Tests de backend.
7. Tipos, servicio y `CocinaPage` con polling.
8. Integración POS (badges, entrega, cobro bloqueado).
9. Cierre: checklist manual, sonido, pantalla completa.

---

## 9. Riesgos principales

- **Migración del enum:** usar `VARCHAR(20)` y probar SQLite/MySQL; respaldar antes de producción.
- **Cobro bloqueado en operación:** aviso persistente en POS + excepción de administrador auditada.
- **Prioridad por línea vs ticket:** resolverla como `MAX(prioridad)` del ticket para no duplicar modelo.
- **`php artisan serve` mono-hilo:** para varias pantallas usar Apache/PHP-FPM + OPcache.
- **Reverb caído:** el polling debe seguir siendo el mecanismo principal del MVP.

---

**Fin del documento.**
