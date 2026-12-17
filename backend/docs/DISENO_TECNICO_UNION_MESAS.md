# Diseño técnico — Unión de mesas y comanda única

**Proyecto:** Sistema de Restaurante (POS + Gestión + Facturación)
**Stack actual:** `frontend/` React 19 + Vite + TanStack Query · `backend/` Laravel 12 API + Sanctum · MySQL (tests SQLite)
**Referencia funcional:** `backend/docs/REQUISITOS_UNION_MESAS.md`
**Fecha:** 2026-11-02
**Estado:** Diseño previo a implementación
**Objetivo:** aterrizar los requisitos de unión de mesas en cambios concretos sobre el código existente.

---

## 1. Brechas actuales en el código

| Brecha | Evidencia |
|---|---|
| `Mesa` no tiene relación con otras mesas | `backend/app/Models/Mesa.php:5` solo define `area()`, `pedidos()` y `reservas()` |
| `Pedido` pertenece a una sola mesa | `backend/app/Models/Pedido.php:62` usa `mesa_id` |
| El POS busca pedido solo por `mesa_id` | `backend/app/Http/Controllers/Api/V1/PosController.php:96` |
| El alta de plato crea pedido por mesa | `PosController.php:160-178` |
| El mapa no conoce grupos | `PosController.php:44-82` |
| Mover mesa cambia una sola mesa | `PosController.php:431-464` |
| El cobro libera solo la mesa del pedido | `PosController.php:666-671` |
| El checkout de la API libera solo la mesa del pedido | `backend/app/Http/Controllers/Api/V1/PedidoController.php:313-316` |
| El KDS solo muestra la mesa principal | `backend/app/Services/Cocina/ColaCocinaService.php:134-138` |
| El diseñador no tiene acciones de grupo | `frontend/src/pages/SalonDesignerPage.tsx:34` |
| El mapa POS no distingue mesas unidas | `frontend/src/pages/PosMapaPage.tsx:36` |
| La toma de pedido solo muestra una mesa | `frontend/src/pages/PosPedidoPage.tsx:50` |
| La tarjeta POS no tiene estado de grupo | `frontend/src/components/pos/MesaPosCard.tsx:47` |

---

## 2. Decisiones arquitectónicas

1. **Mesa principal autorreferente.** Se agrega `mesa_principal_id` a `mesas`. La principal tiene el campo en `null`; las secundarias apuntan a ella.
2. **Un solo `Pedido` por grupo.** `pedidos.mesa_id` sigue apuntando a la mesa principal. No se crea una tabla pivote de pedidos.
3. **No se crea un pedido vacío al unir.** La unión es una relación entre mesas; el pedido nace cuando se agrega el primer plato.
4. **La unión se disuelve al cerrar la cuenta.** Cobrar, cancelar o eliminar el pedido libera y separa todas las mesas.
5. **No se fusionan pedidos existentes en el MVP.** Se permite principal con pedido + mesas libres; se bloquea unir dos mesas con pedidos abiertos.
6. **La lógica vive en un servicio.** Los controladores validan y delegan; la UI no decide reglas de negocio.
7. **Un solo nivel de anidación.** No se permiten grupos de grupos.
8. **La API mantiene compatibilidad.** Los campos actuales de mesas y pedidos siguen existiendo; los datos de grupo se agregan como campos opcionales.

---

## 3. Modelo de datos

### 3.1 Migración `add_union_fields_to_mesas_table`

Archivo sugerido:

`backend/database/migrations/2026_11_02_000100_add_union_fields_to_mesas_table.php`

```php
Schema::table('mesas', function (Blueprint $table) {
    $table->foreignId('mesa_principal_id')
        ->nullable()
        ->after('area_id')
        ->constrained('mesas')
        ->nullOnDelete();

    $table->timestamp('unida_en')->nullable()->after('estado');

    $table->foreignId('unida_por_id')
        ->nullable()
        ->after('unida_en')
        ->constrained('usuarios')
        ->nullOnDelete();

    $table->index('mesa_principal_id');
});
```

`down()`:

```php
Schema::table('mesas', function (Blueprint $table) {
    $table->dropForeign(['unida_por_id']);
    $table->dropForeign(['mesa_principal_id']);
    $table->dropIndex(['mesa_principal_id']);
    $table->dropColumn(['mesa_principal_id', 'unida_en', 'unida_por_id']);
});
```

Consideraciones:

- `mesa_principal_id` es nullable para no romper mesas existentes.
- `nullOnDelete` evita que borrar una principal deje referencias inválidas; el controlador igualmente desvincula antes de borrar.
- No se agrega una restricción única porque una principal puede tener varias secundarias.
- No se modifica `pedidos` ni `pedido_detalles`.

### 3.2 Modelo `Mesa`

Archivo: `backend/app/Models/Mesa.php`

Agregar a `$fillable`:

```php
'mesa_principal_id',
'unida_en',
'unida_por_id',
```

Relaciones:

```php
public function principal()
{
    return $this->belongsTo(Mesa::class, 'mesa_principal_id');
}

public function unidas()
{
    return $this->hasMany(Mesa::class, 'mesa_principal_id');
}

public function unidaPor()
{
    return $this->belongsTo(Usuario::class, 'unida_por_id');
}
```

Métodos de apoyo:

```php
public function estaUnida(): bool
{
    return $this->mesa_principal_id !== null;
}

public function esPrincipalDeGrupo(): bool
{
    return $this->mesa_principal_id === null && $this->unidas()->exists();
}

public function tienePedidoPendiente(): bool
{
    return $this->pedidos()->where('estado', 'pendiente')->exists();
}
```

Accessor para el nombre compuesto:

```php
public function getNombreGrupoAttribute(): string
{
    $principal = $this->mesa_principal_id
        ? $this->principal
        : $this;

    if (! $principal) {
        return $this->nombre;
    }

    $nombres = collect([$principal->nombre])
        ->merge($principal->unidas->pluck('nombre'))
        ->filter()
        ->unique();

    return $nombres->implode(' + ');
}
```

Nota: para evitar N+1, las consultas deben cargar `principal` y `unidas` cuando se use el accessor.

### 3.3 Scopes sugeridos

```php
public function scopeSinGrupo($query)
{
    return $query->whereNull('mesa_principal_id')->whereDoesntHave('unidas');
}

public function scopeDisponibles($query)
{
    return $query
        ->whereNull('mesa_principal_id')
        ->whereDoesntHave('unidas')
        ->whereDoesntHave('pedidos', fn ($q) => $q->where('estado', 'pendiente'))
        ->where('estado', '!=', 'reservada');
}
```

---

## 4. Backend

### 4.1 Servicio de dominio

Archivo sugerido:

`backend/app/Services/Salon/UnionMesasService.php`

Responsabilidades:

- resolver la mesa principal de una mesa;
- listar las mesas de un grupo;
- validar y ejecutar la unión;
- separar un grupo;
- liberar y separar un grupo al cerrar el pedido.

Interfaz propuesta:

```php
final class UnionMesasService
{
    public function resolverPrincipal(Mesa $mesa): Mesa;

    public function mesasDelGrupo(Mesa $mesa): Collection;

    public function unir(Mesa $principal, array $mesaIds, Usuario $usuario): Mesa;

    public function separar(Mesa $mesa, Usuario $usuario): Mesa;

    public function liberarGrupo(?Mesa $principal): void;

    public function validarNoMovible(Pedido $pedido): void;
}
```

#### 4.1.1 `resolverPrincipal`

```php
public function resolverPrincipal(Mesa $mesa): Mesa
{
    $actual = $mesa;
    $guard = 0;

    while ($actual->mesa_principal_id !== null && $guard++ < 5) {
        $siguiente = $actual->principal;

        if (! $siguiente) {
            break;
        }

        $actual = $siguiente;
    }

    return $actual;
}
```

El límite de iteraciones evita bucles si alguna vez existieran datos corruptos.

#### 4.1.2 `mesasDelGrupo`

```php
public function mesasDelGrupo(Mesa $mesa): Collection
{
    $principal = $this->resolverPrincipal($mesa);

    return collect([$principal])
        ->merge($principal->unidas()->get())
        ->values();
}
```

#### 4.1.3 `unir`

Pasos:

1. Iniciar transacción.
2. Bloquear la mesa principal y las mesas solicitadas con `lockForUpdate()`.
3. Normalizar y validar IDs.
4. Validar que la principal no sea secundaria.
5. Validar que cada mesa exista, no sea la principal y no esté ya unida.
6. Validar que todas sean de la misma área.
7. Validar que ninguna mesa secundaria tenga pedido pendiente.
8. Validar que ninguna mesa tenga reserva activa.
9. Actualizar `mesa_principal_id`, `unida_en` y `unida_por_id`.
10. Sincronizar el estado de las mesas con el estado de la principal.
11. Retornar la principal con `area` y `unidas` cargadas.

Pseudocódigo:

```php
public function unir(Mesa $principal, array $mesaIds, Usuario $usuario): Mesa
{
    return DB::transaction(function () use ($principal, $mesaIds, $usuario) {
        $principal = Mesa::whereKey($principal->id)->lockForUpdate()->firstOrFail();

        if ($principal->mesa_principal_id !== null) {
            throw ValidationException::withMessages([
                'mesa_principal_id' => 'La mesa seleccionada ya está unida a otra mesa.',
            ]);
        }

        $ids = collect($mesaIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->reject(fn ($id) => $id === $principal->id)
            ->values();

        if ($ids->isEmpty()) {
            throw ValidationException::withMessages([
                'mesa_ids' => 'Debe seleccionar al menos una mesa adicional.',
            ]);
        }

        $mesas = Mesa::whereIn('id', $ids)->lockForUpdate()->get();

        if ($mesas->count() !== $ids->count()) {
            throw ValidationException::withMessages([
                'mesa_ids' => 'Una o más mesas no existen.',
            ]);
        }

        foreach ($mesas as $mesa) {
            if ($mesa->mesa_principal_id !== null) {
                throw ValidationException::withMessages([
                    'mesa_ids' => "La mesa {$mesa->nombre} ya pertenece a otro grupo.",
                ]);
            }

            if ($mesa->area_id !== $principal->area_id) {
                throw ValidationException::withMessages([
                    'mesa_ids' => 'Todas las mesas deben pertenecer a la misma área.',
                ]);
            }

            if ($mesa->tienePedidoPendiente()) {
                throw ValidationException::withMessages([
                    'mesa_ids' => "La mesa {$mesa->nombre} tiene un pedido abierto. Cobre o cancele esa cuenta antes de unirla.",
                ]);
            }

            if ($this->tieneReservaActiva($mesa)) {
                throw ValidationException::withMessages([
                    'mesa_ids' => "La mesa {$mesa->nombre} tiene una reserva activa.",
                ]);
            }
        }

        if ($this->tieneReservaActiva($principal)) {
            throw ValidationException::withMessages([
                'mesa_principal_id' => 'La mesa principal tiene una reserva activa.',
            ]);
        }

        $estadoGrupo = $principal->tienePedidoPendiente()
            ? 'ocupada'
            : $principal->estado;

        foreach ($mesas as $mesa) {
            $mesa->update([
                'mesa_principal_id' => $principal->id,
                'unida_en' => now(),
                'unida_por_id' => $usuario->id,
                'estado' => $estadoGrupo,
            ]);
        }

        $principal->update(['estado' => $estadoGrupo]);

        return $principal->fresh(['area', 'unidas']);
    });
}
```

Decisión de estado:

- Si la principal ya tiene pedido, todas las mesas del grupo quedan `ocupada`.
- Si no tiene pedido y estaba `libre`, las mesas quedan `libre` hasta que se agregue el primer plato.
- El estado mostrado en el mapa se deriva del pedido de la principal, no solo de `mesas.estado`.

#### 4.1.4 `separar`

Para el MVP, separar significa disolver todo el grupo. La mesa principal conserva el pedido.

```php
public function separar(Mesa $mesa, Usuario $usuario): Mesa
{
    return DB::transaction(function () use ($mesa, $usuario) {
        $principal = $this->resolverPrincipal($mesa);
        $principal = Mesa::whereKey($principal->id)->lockForUpdate()->firstOrFail();

        $secundarias = Mesa::where('mesa_principal_id', $principal->id)
            ->lockForUpdate()
            ->get();

        foreach ($secundarias as $secundaria) {
            $secundaria->update([
                'mesa_principal_id' => null,
                'unida_en' => null,
                'unida_por_id' => null,
                'estado' => 'libre',
            ]);
        }

        $principal->update([
            'estado' => $principal->tienePedidoPendiente() ? 'ocupada' : 'libre',
        ]);

        return $principal->fresh(['area', 'unidas']);
    });
}
```

Si la mesa no tiene grupo, la operación es idempotente y devuelve la misma mesa.

#### 4.1.5 `liberarGrupo`

Se usa al cobrar, cancelar, eliminar el pedido o dejarlo sin líneas.

```php
public function liberarGrupo(?Mesa $principal): void
{
    if (! $principal) {
        return;
    }

    $ids = collect([$principal->id])
        ->merge($principal->unidas()->pluck('id'))
        ->unique()
        ->values();

    Mesa::whereIn('id', $ids)->update([
        'mesa_principal_id' => null,
        'unida_en' => null,
        'unida_por_id' => null,
        'estado' => 'libre',
    ]);
}
```

#### 4.1.6 `validarNoMovible`

```php
public function validarNoMovible(Pedido $pedido): void
{
    if (! $pedido->mesa) {
        return;
    }

    if ($pedido->mesa->unidas()->exists()) {
        throw ValidationException::withMessages([
            'mesa_id' => 'El pedido pertenece a un grupo de mesas. Separe las mesas antes de moverlo.',
        ]);
    }
}
```

#### 4.1.7 `tieneReservaActiva`

Método privado del servicio. Consulta la tabla `reservas`:

```php
private function tieneReservaActiva(Mesa $mesa): bool
{
    return $mesa->reservas()
        ->whereIn('estado', ['pendiente', 'confirmada'])
        ->where('fecha_reserva', '>=', now())
        ->exists();
}
```

La definición exacta de “activa” puede ajustarse si el negocio decide considerar un margen de tiempo anterior o posterior a la reserva.

### 4.2 Request de validación

Archivo sugerido:

`backend/app/Http/Requests/UnirMesasRequest.php`

```php
public function rules(): array
{
    return [
        'mesa_principal_id' => ['required', 'integer', 'exists:mesas,id'],
        'mesa_ids' => ['required', 'array', 'min:1'],
        'mesa_ids.*' => ['integer', 'distinct', 'exists:mesas,id'],
    ];
}
```

Para separar no se requiere body en el MVP:

`POST /api/v1/mesas/{mesa}/separar`

### 4.3 Rutas

Archivo: `backend/routes/api.php`

Agregar después del bloque de mesas existente:

```php
Route::post('mesas/unir', [MesaController::class, 'unir'])
    ->middleware('rol:administrador,cajero,mozo')
    ->name('api.v1.mesas.unir');

Route::post('mesas/{mesa}/separar', [MesaController::class, 'separar'])
    ->middleware('rol:administrador,cajero,mozo')
    ->name('api.v1.mesas.separar');
```

El middleware `rol` ya existe para el KDS. Si se prefiere separar permisos:

- Diseño de Salón: `rol:administrador`.
- POS: `rol:administrador,cajero,mozo`.

### 4.4 `MesaController`

Archivo: `backend/app/Http/Controllers/Api/V1/MesaController.php`

Cambios:

- Inyectar `UnionMesasService`.
- `index()`: cargar `area`, `principal:id,nombre` y `unidas:id,nombre,mesa_principal_id`.
- `show()`: cargar `area`, `principal`, `unidas`, `pedidos`.
- `unir(UnirMesasRequest $request)`: delegar al servicio y devolver la principal.
- `separar(Mesa $mesa)`: delegar al servicio y devolver la principal.
- `update()`: si cambia `area_id` y la mesa está unida, responder `422`.
- `destroy()`:
  - si tiene pedido pendiente, responder `422`;
  - si es principal con secundarias, desvincularlas y liberarlas;
  - eliminar la mesa.

Respuesta sugerida para `unir`/`separar`:

```json
{
  "data": {
    "principal": {
      "id": 1,
      "nombre": "Mesa 1",
      "area_id": 1,
      "mesa_principal_id": null,
      "unidas": [
        { "id": 2, "nombre": "Mesa 2", "mesa_principal_id": 1 }
      ]
    },
    "grupo": {
      "principal_id": 1,
      "nombre": "Mesa 1 + Mesa 2",
      "mesas": [
        { "id": 1, "nombre": "Mesa 1", "es_principal": true },
        { "id": 2, "nombre": "Mesa 2", "es_principal": false }
      ]
    }
  },
  "message": "Mesas unidas correctamente."
}
```

### 4.5 `PosController`

#### `mapaMesas()`

Debe:

- cargar `area`, `principal`, `unidas`;
- obtener pedidos pendientes indexados por `mesa_id` de la principal;
- para cada mesa, resolver el pedido de su principal;
- exponer `grupo`.

Respuesta extendida:

```json
{
  "mesa": {
    "id": 2,
    "nombre": "Mesa 2",
    "mesa_principal_id": 1,
    "principal": { "id": 1, "nombre": "Mesa 1" },
    "unidas": []
  },
  "estado": "ocupada",
  "total": 45.5,
  "grupo": {
    "principal_id": 1,
    "principal_nombre": "Mesa 1",
    "nombre": "Mesa 1 + Mesa 2",
    "es_principal": false,
    "mesas": [
      { "id": 1, "nombre": "Mesa 1", "es_principal": true },
      { "id": 2, "nombre": "Mesa 2", "es_principal": false }
    ]
  }
}
```

Para mesas sin grupo, `grupo` puede ser `null`.

#### `obtenerPedido(Mesa $mesa)`

Debe resolver la principal:

```php
$principal = $this->union->resolverPrincipal($mesa);
$principal->load(['area', 'unidas']);

$pedido = Pedido::with([...])
    ->where('mesa_id', $principal->id)
    ->where('estado', 'pendiente')
    ->latest('id')
    ->first();
```

Respuesta extendida:

```json
{
  "mesa": { "id": 2, "nombre": "Mesa 2" },
  "mesa_principal": { "id": 1, "nombre": "Mesa 1" },
  "mesas_grupo": [
    { "id": 1, "nombre": "Mesa 1" },
    { "id": 2, "nombre": "Mesa 2" }
  ],
  "pedido": {},
  "detalles": []
}
```

#### `agregarPlato()`

Debe:

- resolver la principal antes de buscar o crear el pedido;
- ignorar la mesa secundaria para `pedidos.mesa_id`;
- validar que `pedido_id`, si viene, pertenezca a la principal;
- actualizar el estado de todas las mesas del grupo.

Pseudocódigo:

```php
$principal = $this->union->resolverPrincipal($mesa);

if (! empty($datos['pedido_id'])) {
    $pedido = Pedido::where('id', $datos['pedido_id'])
        ->where('mesa_id', $principal->id)
        ->where('estado', 'pendiente')
        ->lockForUpdate()
        ->first();
}
```

#### `mesasDisponibles()`

Debe devolver solo mesas independientes y libres:

```php
Mesa::with('area')
    ->whereNull('mesa_principal_id')
    ->whereDoesntHave('unidas')
    ->whereDoesntHave('pedidos', fn ($q) => $q->where('estado', 'pendiente'))
    ->where('estado', '!=', 'reservada')
    ->orderBy('area_id')
    ->orderBy('nombre')
    ->get();
```

Además, si el pedido actual pertenece a un grupo, se deben excluir todas las mesas de ese grupo. El servicio puede exponer una lista de IDs del grupo actual.

#### `moverMesa()`

Antes de mover:

```php
$this->union->validarNoMovible($pedido);
```

#### `liberarMesa()`

Reemplazar por:

```php
$this->union->liberarGrupo($pedido->mesa);
```

Esto aplica a:

- `cobrar()`;
- `eliminarLinea()` cuando el pedido queda vacío;
- cualquier otro cierre de pedido.

### 4.6 `PedidoController`

Archivo: `backend/app/Http/Controllers/Api/V1/PedidoController.php`

Cambios:

- `store()`: resolver la principal desde `mesa_id`; si la principal ya tiene un pedido pendiente, responder `422` en lugar de crear un duplicado.
- `show()`: cargar `mesa.principal`, `mesa.unidas`.
- `update()`: bloquear cambio de `mesa_id` si el pedido es grupal.
- `checkout()`: al finalizar, `liberarGrupo($pedido->mesa)`.
- `cancelar()`: `liberarGrupo($pedido->mesa)`.
- `destroy()`: `liberarGrupo($pedido->mesa)`.
- `addDetalle()` no requiere cambio de grupo: el pedido recibido ya es el de la principal.

### 4.7 KDS

Archivo: `backend/app/Services/Cocina/ColaCocinaService.php`

En la consulta, cargar:

```php
'mesa:id,nombre,area_id,mesa_principal_id',
'mesa.area:id,nombre',
'mesa.unidas:id,nombre,mesa_principal_id',
```

En `serializarPedido()`:

```php
'mesa' => $pedido->mesa ? [
    'id' => $pedido->mesa->id,
    'nombre' => $pedido->mesa->nombre,
    'nombre_grupo' => $pedido->mesa->nombre_grupo,
    'area' => $pedido->mesa->area?->nombre,
    'mesas' => collect([$pedido->mesa])
        ->merge($pedido->mesa->unidas)
        ->map(fn (Mesa $mesa) => [
            'id' => $mesa->id,
            'nombre' => $mesa->nombre,
        ])
        ->values(),
] : null,
```

### 4.8 Evento de actualización

Archivo sugerido:

`backend/app/Events/MesasActualizadas.php`

- Implementa `ShouldBroadcast`.
- Canal: `pos`.
- Nombre de evento: `mesas.actualizadas`.
- Payload: `principalId`, `mesaIds`, `accion`.

Alternativa más simple: invalidar la caché `pos-mapa-mesas` en el frontend después de cada mutación y confiar en el polling de 5 segundos. El evento es recomendable para que otras estaciones se enteren sin esperar.

---

## 5. Contratos de API

### 5.1 `POST /api/v1/mesas/unir`

Request:

```json
{
  "mesa_principal_id": 1,
  "mesa_ids": [2, 3]
}
```

Respuesta `200`:

```json
{
  "data": {
    "principal": {
      "id": 1,
      "nombre": "Mesa 1",
      "area_id": 1,
      "mesa_principal_id": null,
      "unidas": [
        { "id": 2, "nombre": "Mesa 2" },
        { "id": 3, "nombre": "Mesa 3" }
      ]
    },
    "grupo": {
      "principal_id": 1,
      "nombre": "Mesa 1 + Mesa 2 + Mesa 3",
      "mesas": [
        { "id": 1, "nombre": "Mesa 1", "es_principal": true },
        { "id": 2, "nombre": "Mesa 2", "es_principal": false },
        { "id": 3, "nombre": "Mesa 3", "es_principal": false }
      ]
    }
  },
  "message": "Mesas unidas correctamente."
}
```

Errores:

| Código | Caso |
|---|---|
| `403` | Rol sin permiso |
| `422` | Mesa principal ya unida |
| `422` | Mesa secundaria ya unida |
| `422` | Áreas distintas |
| `422` | Mesa secundaria con pedido abierto |
| `422` | Mesa con reserva activa |
| `422` | Lista vacía o IDs inexistentes |

### 5.2 `POST /api/v1/mesas/{mesa}/separar`

Request: sin body o `{}`.

Respuesta `200`:

```json
{
  "data": {
    "principal": {
      "id": 1,
      "nombre": "Mesa 1",
      "mesa_principal_id": null,
      "unidas": []
    },
    "grupo": null
  },
  "message": "Mesas separadas correctamente."
}
```

Errores:

| Código | Caso |
|---|---|
| `403` | Rol sin permiso |
| `404` | Mesa inexistente |

La operación es idempotente si la mesa no tiene grupo.

### 5.3 `GET /api/v1/pos/mapa-mesas`

Se mantiene la estructura actual y se agrega el campo opcional `grupo`:

```json
[
  {
    "mesa": { "id": 1, "nombre": "Mesa 1", "mesa_principal_id": null },
    "estado": "ocupada",
    "total": 45.5,
    "grupo": {
      "principal_id": 1,
      "principal_nombre": "Mesa 1",
      "nombre": "Mesa 1 + Mesa 2",
      "es_principal": true,
      "mesas": [
        { "id": 1, "nombre": "Mesa 1", "es_principal": true },
        { "id": 2, "nombre": "Mesa 2", "es_principal": false }
      ]
    }
  }
]
```

### 5.4 `GET /api/v1/pos/mesa/{mesa}`

Se agregan `mesa_principal` y `mesas_grupo`:

```json
{
  "mesa": { "id": 2, "nombre": "Mesa 2" },
  "mesa_principal": { "id": 1, "nombre": "Mesa 1" },
  "mesas_grupo": [
    { "id": 1, "nombre": "Mesa 1" },
    { "id": 2, "nombre": "Mesa 2" }
  ],
  "pedido": null,
  "detalles": []
}
```

### 5.5 `POST /api/v1/pos/pedido/{mesa}/agregar`

Sin cambios de payload. El backend resuelve la principal internamente.

### 5.6 `POST /api/v1/pos/pedido/{pedido}/mover-mesa`

Nuevo error `422` cuando el pedido es grupal:

```json
{
  "message": "El pedido pertenece a un grupo de mesas. Separe las mesas antes de moverlo."
}
```

---

## 6. Frontend

### 6.1 Tipos

Archivo: `frontend/src/types/index.ts`

Agregar:

```ts
export interface GrupoMesaInfo {
  principal_id: number;
  principal_nombre: string;
  nombre: string;
  es_principal: boolean;
  mesas: Array<{
    id: number;
    nombre: string;
    es_principal: boolean;
  }>;
}

export interface Mesa {
  // campos actuales...
  mesa_principal_id: number | null;
  unida_en?: string | null;
  principal?: Mesa;
  unidas?: Mesa[];
  nombre_grupo?: string;
}
```

Extender:

```ts
export interface PedidoMesaData {
  mesa: Mesa;
  mesa_principal?: Mesa;
  mesas_grupo?: Mesa[];
  pedido: PedidoPos | null;
  detalles: PedidoDetalle[];
}

export interface CocinaPedido {
  // campos actuales...
  mesa: {
    id: number;
    nombre: string;
    nombre_grupo?: string;
    area: string | null;
    mesas?: Array<{ id: number; nombre: string }>;
  } | null;
}
```

En `PosMapaPage`:

```ts
interface MesaConEstado {
  mesa: Mesa & { area?: Area };
  estado: 'libre' | 'ocupada' | 'reservada';
  total?: number | null;
  grupo?: GrupoMesaInfo | null;
}
```

### 6.2 Servicios

Archivo: `frontend/src/services/mesas.service.ts`

```ts
unir: (mesaPrincipalId: number, mesaIds: number[]) =>
  api.post('/mesas/unir', {
    mesa_principal_id: mesaPrincipalId,
    mesa_ids: mesaIds,
  }).then((r: any) => r.data),

separar: (mesaId: number) =>
  api.post(`/mesas/${mesaId}/separar`).then((r: any) => r.data),
```

Archivo: `frontend/src/services/pos.service.ts`

Actualizar los tipos de `mapaMesas` y `obtenerPedido` con `GrupoMesaInfo`, `mesa_principal` y `mesas_grupo`.

### 6.3 Componente `UnirMesasDialog`

Archivo sugerido:

`frontend/src/components/salon/UnirMesasDialog.tsx`

Props:

```ts
interface UnirMesasDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  mesas: Mesa[];
  areaInicial?: number | null;
  principalInicial?: number | null;
  onConfirmar: (principalId: number, mesaIds: number[]) => void;
  cargando?: boolean;
}
```

Comportamiento:

- Mostrar selector de área.
- Listar mesas de la misma área.
- Permitir marcar/desmarcar mesas.
- Permitir elegir la principal entre las seleccionadas.
- Deshabilitar mesas que ya están unidas a otro grupo.
- Mostrar advertencia si una mesa tiene pedido abierto.
- Botón “Unir mesas” deshabilitado hasta tener al menos dos mesas y una principal.

El diálogo se reutiliza en Salón y POS.

### 6.4 Diseño de Salón

Archivos:

- `frontend/src/pages/SalonDesignerPage.tsx`
- `frontend/src/components/MesaCanvas.tsx`
- `frontend/src/components/GestorAreas.tsx`

Cambios:

1. Botón **“Unir mesas”** en el `PageHeader`.
2. Estado para abrir `UnirMesasDialog`.
3. Mutación `unirMesasMutation` que invalida `['mesas']` y `['pos-mapa-mesas']`.
4. Mutación `separarMesasMutation`.
5. `MesaCanvas`: mostrar insignia:
   - principal con `unidas.length > 0`: `Grupo (N)`;
   - secundaria: `Unida a {principal.nombre}`.
6. `GestorAreas`: mostrar indicador y acción **“Separar”** por grupo.
7. No interferir con el arrastre: las acciones de grupo deben ser botones separados, no depender del clic de arrastre.

### 6.5 Mapa POS

Archivo: `frontend/src/pages/PosMapaPage.tsx`

Cambios:

1. Botón **“Unir mesas”** en el encabezado.
2. `UnirMesasDialog` con las mesas del mapa.
3. Pasar `grupo` a `MesaPosCard`.
4. Para mesa secundaria, navegar a la mesa principal:

```tsx
const destino = item.mesa.mesa_principal_id ?? item.mesa.id;
navigate(`/admin/pos/mesa/${destino}`);
```

5. Mostrar leyenda o badge de grupo.

### 6.6 `MesaPosCard`

Archivo: `frontend/src/components/pos/MesaPosCard.tsx`

Agregar prop opcional:

```ts
grupo?: GrupoMesaInfo | null;
```

Render:

- Si `grupo?.es_principal` y `grupo.mesas.length > 1`: badge `GRUPO (N)` y nombre compuesto.
- Si `grupo && !grupo.es_principal`: badge `UNIDA A {principal_nombre}`.
- Mantener colores de estado actuales.

### 6.7 Toma de pedido POS

Archivo: `frontend/src/pages/PosPedidoPage.tsx`

Cambios:

1. Encabezado:

```tsx
Mesa: {pedidoData?.mesa_principal?.nombre ?? mesa?.nombre}
{pedidoData?.mesas_grupo && pedidoData.mesas_grupo.length > 1 && (
  <span> · Grupo: {pedidoData.mesas_grupo.map(m => m.nombre).join(' + ')}</span>
)}
```

2. Botón **“Separar mesas”** cuando el grupo tenga más de una mesa.
3. Deshabilitar **“Mover mesa”** si `mesas_grupo.length > 1`, con tooltip o mensaje.
4. Si se entra por URL de mesa secundaria, redirigir a la principal:

```tsx
useEffect(() => {
  if (pedidoData?.mesa_principal && pedidoData.mesa.id !== pedidoData.mesa_principal.id) {
    navigate(`/admin/pos/mesa/${pedidoData.mesa_principal.id}`, { replace: true });
  }
}, [pedidoData, navigate]);
```

5. El carrito, totales, descuento, propina y cobro no cambian.

### 6.8 Pedidos y KDS

- `frontend/src/pages/PedidosPage.tsx`: columna de mesa debe usar `nombre_grupo` si existe.
- `frontend/src/components/cocina/ContenedorComandas.tsx:69`:

```ts
if (pedido.mesa) {
  const nombre = pedido.mesa.nombre_grupo ?? pedido.mesa.nombre;
  return `${nombre}${pedido.mesa.area ? ` · ${pedido.mesa.area}` : ''}`;
}
```

### 6.9 Tiempo real

- Agregar `'mesas.actualizadas'` a `EVENTOS_TIEMPO_REAL` en `PosMapaPage` y `PosPedidoPage`.
- Invalidar `['pos-mapa-mesas']` y `['pos-pedido', id]`.
- Mantener el polling como respaldo.

---

## 7. Ciclo de vida de una unión

```text
Mesas libres
    │
    ├─ Unir desde Salón o POS
    │       └─ mesa_principal_id asignado
    │
    ├─ Agregar plato desde principal o secundaria
    │       └─ Pedido único en la principal
    │
    ├─ Enviar comanda
    │       └─ KDS muestra una sola comanda con nombre de grupo
    │
    ├─ Cobrar
    │       ├─ Un solo total y comprobante
    │       └─ liberarGrupo(): todas libres y separadas
    │
    ├─ Cancelar / eliminar pedido
    │       └─ liberarGrupo()
    │
    └─ Separar manual
            ├─ Principal conserva pedido
            └─ Secundarias libres
```

---

## 8. Casos límite y manejo de errores

| Caso | Comportamiento |
|---|---|
| Unir mesa consigo misma | Se descarta el ID de la principal; si no queda ninguna, `422`. |
| Unir mesa ya unida | `422` con nombre de la mesa. |
| Unir mesa de otra área | `422`. |
| Unir mesa con pedido abierto como secundaria | `422`; se debe cobrar/cancelar/mover primero. |
| Unir principal con pedido + mesas libres | Permitido. |
| Unir mesa con reserva activa | `422`. |
| Cobrar pedido grupal | Libera y separa todas las mesas. |
| Cancelar pedido grupal | Libera y separa todas las mesas. |
| Eliminar última línea de pedido grupal | Libera y separa todas las mesas. |
| Mover pedido grupal | `422`; no se modifica nada. |
| Cambiar área de mesa unida | `422`. |
| Eliminar mesa con pedido pendiente | `422`. |
| Eliminar principal libre con secundarias | Se desvinculan las secundarias y se elimina la principal. |
| Separar mesa sin grupo | Idempotente, responde `200`. |
| URL de mesa secundaria | El backend resuelve la principal y el frontend redirige. |
| Datos corruptos con ciclo | `resolverPrincipal` corta a las 5 iteraciones; se debe agregar un comando de diagnóstico en fase 2. |

---

## 9. Concurrencia y rendimiento

- `unir()` y `separar()` deben ejecutarse en transacción y bloquear las filas de las mesas involucradas con `lockForUpdate()`.
- El mapa POS debe cargar `area`, `principal` y `unidas` con eager loading para evitar N+1.
- El accessor `nombre_grupo` solo debe usarse cuando `principal` y `unidas` estén cargados; de lo contrario, puede generar consultas adicionales.
- La consulta de mesas disponibles debe usar `whereDoesntHave` y índices existentes. Se recomienda índice en `mesas.mesa_principal_id`.
- La operación de liberar grupo usa un solo `UPDATE ... WHERE IN`, no un bucle por mesa.
- El evento de actualización es opcional; el polling de 5 segundos sigue siendo la red de seguridad.

---

## 10. Seguridad

- Validar rol en el backend con el middleware `rol`.
- No confiar en el `mesa_id` enviado por el frontend: resolver siempre la principal en el servidor.
- Al recibir `pedido_id` en `agregarPlato`, verificar que pertenezca a la principal y esté pendiente.
- No permitir que un usuario de una caja/rol sin permiso cree uniones.
- Registrar `unida_por_id` para auditoría.
- No exponer datos de otras áreas en el diálogo de unión: filtrar por área en backend y frontend.

---

## 11. Pruebas

### 11.1 Backend

Archivo sugerido: `backend/tests/Feature/UnionMesasTest.php`

Casos mínimos:

1. Unir dos mesas libres de la misma área.
2. Rechazar unión de áreas distintas.
3. Rechazar mesa ya unida.
4. Rechazar principal que ya es secundaria.
5. Rechazar secundaria con pedido pendiente.
6. Permitir principal con pedido + mesa libre.
7. Agregar plato desde mesa secundaria y verificar que solo existe un pedido.
8. Mapa POS devuelve grupo y total compartido.
9. `mesas-libres` excluye principales con unidas y secundarias.
10. Mover pedido grupal devuelve `422`.
11. Cobrar pedido grupal libera y separa todas las mesas.
12. Cancelar pedido grupal libera y separa todas las mesas.
13. Eliminar la última línea libera y separa el grupo.
14. Separar manualmente deja principal con pedido y secundarias libres.
15. Rechazar unión con reserva activa.
16. Rechazar cambio de área de mesa unida.
17. Rechazar eliminación de mesa con pedido pendiente.

### 11.2 Frontend

- `npx tsc -b`.
- `npm run build`.
- Verificación manual:
  - unir desde Salón;
  - unir desde POS;
  - abrir mesa secundaria y comprobar redirección;
  - agregar platos desde secundaria;
  - enviar comanda y ver nombre de grupo en KDS;
  - cobrar y comprobar que todas las mesas quedan libres;
  - separar manualmente.

### 11.3 Regresión

Actualizar o revisar:

- `backend/tests/Feature/ApiContratoPayloadTest.php`
- `backend/tests/Feature/BroadcastEventosTest.php`
- `backend/tests/Feature/CocinaKdsTest.php`
- `backend/tests/Feature/CobroComprobanteTest.php`
- `backend/tests/Feature/CobroMontoTest.php`

---

## 12. Despliegue y migración

Orden recomendado:

1. Ejecutar migración en backend.
2. Desplegar backend con el servicio y endpoints.
3. Desplegar frontend con los nuevos tipos y pantallas.
4. Verificar mapa POS y KDS.
5. Ejecutar pruebas de humo:
   - unir dos mesas libres;
   - agregar plato desde secundaria;
   - enviar comanda;
   - cobrar;
   - confirmar que las mesas quedan libres.

Rollback:

- Revertir frontend primero (tolera campos extra).
- Revertir migración si es necesario; antes asegurar que no existan uniones activas.
- No se pierden pedidos ni líneas porque no se modifican esas tablas.

---

## 13. Archivos impactados

### Backend

- `backend/database/migrations/2026_11_02_000100_add_union_fields_to_mesas_table.php` (nuevo)
- `backend/app/Models/Mesa.php`
- `backend/app/Services/Salon/UnionMesasService.php` (nuevo)
- `backend/app/Http/Requests/UnirMesasRequest.php` (nuevo)
- `backend/app/Http/Controllers/Api/V1/MesaController.php`
- `backend/app/Http/Controllers/Api/V1/PosController.php`
- `backend/app/Http/Controllers/Api/V1/PedidoController.php`
- `backend/app/Services/Cocina/ColaCocinaService.php`
- `backend/app/Events/MesasActualizadas.php` (nuevo, opcional)
- `backend/routes/api.php`
- `backend/tests/Feature/UnionMesasTest.php` (nuevo)
- `backend/tests/Feature/ApiContratoPayloadTest.php`
- `backend/tests/Feature/BroadcastEventosTest.php`
- `backend/docs/CONTRATO_API_FRONTEND.md`

### Frontend

- `frontend/src/types/index.ts`
- `frontend/src/services/mesas.service.ts`
- `frontend/src/services/pos.service.ts`
- `frontend/src/components/salon/UnirMesasDialog.tsx` (nuevo)
- `frontend/src/pages/SalonDesignerPage.tsx`
- `frontend/src/components/MesaCanvas.tsx`
- `frontend/src/components/GestorAreas.tsx`
- `frontend/src/pages/PosMapaPage.tsx`
- `frontend/src/components/pos/MesaPosCard.tsx`
- `frontend/src/pages/PosPedidoPage.tsx`
- `frontend/src/pages/PedidosPage.tsx`
- `frontend/src/components/cocina/ContenedorComandas.tsx`
- `frontend/docs/MODULO_MESAS.md`
- `frontend/docs/MODULO_POS.md`

---

## 14. Fase 2 (fuera del MVP)

- Fusionar pedidos abiertos al unir dos mesas ocupadas.
- Separación parcial conservando el grupo.
- Mover un grupo completo a otra área.
- Historial de uniones en tabla `mesa_grupo_eventos`.
- Reservas grupales.
- Conectores visuales entre mesas en el lienzo.
- Comando de diagnóstico para reparar uniones huérfanas.
