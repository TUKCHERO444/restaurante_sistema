<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\LineaPedidoActualizada;
use App\Events\PedidoActualizado;
use App\Http\Controllers\Controller;
use App\Http\Resources\LineaCocinaResource;
use App\Models\Caja;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use App\Models\Plato;
use App\Models\SerieDocumento;
use App\Services\Cocina\LineaEstadoService;
use App\Services\Salon\UnionMesasService;
use App\Support\CobroValidator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * API del Punto de Venta (POS).
 *
 * Agrupa las operaciones de salón que el frontend consume desde
 * `pos.service.ts`: mapa de mesas en vivo, toma de pedido, carrito,
 * opciones, mover de mesa y cobro.
 */
class PosController extends Controller
{
    public function __construct(
        private readonly LineaEstadoService $lineaEstado,
        private readonly UnionMesasService $union,
    ) {}

    /**
     * Mapa de mesas con su estado en vivo.
     *
     * El estado se deriva del pedido pendiente activo de cada mesa;
     * si no hay pedido se respeta el estado manual (`reservada`).
     */
    public function mapaMesas(): JsonResponse
    {
        $mesas = Mesa::with([
            'area',
            'principal:id,nombre,mesa_principal_id',
            'principal.unidas:id,nombre,mesa_principal_id,estado',
            'unidas:id,nombre,mesa_principal_id,estado',
        ])
            ->orderBy('area_id')
            ->orderBy('pos_y')
            ->orderBy('pos_x')
            ->get();

        // Pedidos pendientes con sus líneas, indexados por mesa principal.
        $pedidos = Pedido::with('detalles')
            ->where('estado', 'pendiente')
            ->whereNotNull('mesa_id')
            ->get()
            ->keyBy('mesa_id');

        $resultado = $mesas->map(function (Mesa $mesa) use ($pedidos) {
            $principal = $mesa->mesa_principal_id !== null && $mesa->principal
                ? $mesa->principal
                : $mesa;

            $pedido = $pedidos->get($principal->id);

            if ($pedido) {
                $estado = 'ocupada';
                $total = (float) $pedido->detalles->sum(
                    fn (PedidoDetalle $d) => (float) $d->precio * $d->cantidad
                );
            } elseif ($principal->estado === 'reservada') {
                $estado = 'reservada';
                $total = null;
            } else {
                $estado = 'libre';
                $total = null;
            }

            $grupo = null;

            if ($mesa->mesa_principal_id !== null || $mesa->unidas->isNotEmpty()) {
                $mesasGrupo = collect([$principal])
                    ->merge($principal->unidas)
                    ->unique('id')
                    ->values();

                $grupo = [
                    'principal_id' => $principal->id,
                    'principal_nombre' => $principal->nombre,
                    'nombre' => $mesasGrupo->pluck('nombre')->implode(' + '),
                    'es_principal' => $mesa->id === $principal->id,
                    'mesas' => $mesasGrupo->map(fn (Mesa $item) => [
                        'id' => $item->id,
                        'nombre' => $item->nombre,
                        'es_principal' => $item->id === $principal->id,
                    ])->values(),
                ];
            }

            return [
                'mesa' => $mesa,
                'estado' => $estado,
                'total' => $total,
                'grupo' => $grupo,
            ];
        })->values();

        return response()->json($resultado);
    }

    /**
     * Pantalla de pedido de una mesa: pedido activo, sus líneas y mesas libres.
     */
    public function obtenerPedido(Mesa $mesa): JsonResponse
    {
        $mesa->load('area');

        $principal = $this->union->resolverPrincipal($mesa);
        $principal->load([
            'area',
            'principal:id,nombre,mesa_principal_id',
            'unidas:id,nombre,mesa_principal_id,estado',
        ]);

        $pedido = Pedido::with([
            'detalles.plato' => fn ($query) => $query
                ->select('id', 'nombre', 'precio', 'imagen'),
        ])
            ->where('mesa_id', $principal->id)
            ->where('estado', 'pendiente')
            ->latest('id')
            ->first();

        // Las mesas libres se consultan aparte (solo al abrir "Mover mesa"):
        // incluirlas aquí multiplicaba el peso de esta respuesta.
        return response()->json([
            'mesa' => $mesa,
            'mesa_principal' => $principal,
            'mesas_grupo' => $this->union->mesasDelGrupo($principal),
            'pedido' => $pedido,
            'detalles' => $pedido?->detalles ?? [],
        ]);
    }

    /**
     * Mesas disponibles para mover un pedido (consulta bajo demanda).
     */
    public function mesasDisponibles(Mesa $mesa): JsonResponse
    {
        $idsGrupo = $this->union->mesasDelGrupo($mesa)->pluck('id')->all();

        return response()->json(
            $this->mesasLibresQuery($mesa->id, $idsGrupo)
        );
    }

    /**
     * Categorías activas con sus productos vendibles y activos.
     */
    public function categoriasConPlatos(): JsonResponse
    {
        $categorias = Categoria::where('activo', true)
            ->with(['platos' => fn ($q) => $q
                ->where('activo', true)
                ->orderBy('nombre')])
            ->orderBy('nombre')
            ->get();

        return response()->json($categorias);
    }

    /**
     * Agrega un producto al pedido de la mesa (crea la orden si no existe).
     */
    public function agregarPlato(Request $request, Mesa $mesa): JsonResponse
    {
        $datos = $request->validate([
            'plato_id' => 'required|exists:platos,id',
            'cantidad' => 'nullable|integer|min:1|max:999',
            'pedido_id' => 'nullable|integer|exists:pedidos,id',
        ]);

        $cantidad = $datos['cantidad'] ?? 1;

        $principal = $this->union->resolverPrincipal($mesa);

        [$pedido, $linea] = DB::transaction(function () use ($request, $principal, $datos, $cantidad) {
            $principal = Mesa::whereKey($principal->id)->lockForUpdate()->firstOrFail();
            $plato = Plato::lockForUpdate()->findOrFail($datos['plato_id']);
            $precio = $plato->precio_venta;

            $pedido = null;

            if (! empty($datos['pedido_id'])) {
                $pedido = Pedido::where('id', $datos['pedido_id'])
                    ->where('mesa_id', $principal->id)
                    ->where('estado', 'pendiente')
                    ->lockForUpdate()
                    ->first();

                if (! $pedido) {
                    throw ValidationException::withMessages([
                        'pedido_id' => 'El pedido no pertenece a la mesa o al grupo seleccionado.',
                    ]);
                }
            }

            if (! $pedido) {
                $pedido = Pedido::where('mesa_id', $principal->id)
                    ->where('estado', 'pendiente')
                    ->latest('id')
                    ->lockForUpdate()
                    ->first();
            }

            if (! $pedido) {
                $cajaAbierta = Caja::where('usuario_id', $request->user()->id)
                    ->where('estado', 'abierta')
                    ->first();

                $pedido = Pedido::create([
                    'mesa_id' => $principal->id,
                    'usuario_id' => $request->user()->id,
                    'caja_id' => $cajaAbierta?->id,
                    'estado' => 'pendiente',
                    'tipo_comprobante' => 'ticket',
                ]);
            }

            // Si el producto ya está en el borrador se incrementa esa misma
            // línea en lugar de duplicarla. Las líneas ya enviadas a cocina se
            // tratan aparte: agregar más unidades crea una nueva comanda.
            $lineaExistente = $pedido->detalles()
                ->where('plato_id', $plato->id)
                ->where('estado', 'borrador')
                ->where('precio', $precio)
                ->where(function ($query) {
                    $query->whereNull('nota')->orWhere('nota', '');
                })
                ->lockForUpdate()
                ->first();

            $cantidadActual = (int) $pedido->detalles()
                ->where('plato_id', $plato->id)
                ->sum('cantidad');
            $cantidadNueva = $cantidadActual + $cantidad;

            if ($cantidadNueva > 999) {
                throw ValidationException::withMessages([
                    'cantidad' => 'La cantidad máxima por producto es 999.',
                ]);
            }

            if ($lineaExistente) {
                $lineaExistente->update([
                    'cantidad' => $lineaExistente->cantidad + $cantidad,
                ]);
                $linea = $lineaExistente;
            } else {
                $linea = $pedido->detalles()->create([
                    'plato_id' => $plato->id,
                    'cantidad' => $cantidad,
                    'precio' => $precio,
                    'estado' => 'borrador',
                ]);
            }

            Mesa::where('id', $principal->id)
                ->orWhere('mesa_principal_id', $principal->id)
                ->update(['estado' => 'ocupada']);

            $this->recalcular($pedido);

            return [$pedido, $linea];
        });

        // El borrador solo actualiza la ocupación del mapa; cocina lo verá
        // recién cuando el POS envíe la comanda.
        PedidoActualizado::dispatch($pedido->id, 'borrador', $pedido->mesa_id);

        return response()->json(
            $pedido->load([
                'detalles.plato' => fn ($query) => $query
                    ->select('id', 'nombre', 'precio', 'imagen'),
            ]),
        );
    }

    /**
     * Envía a cocina las líneas en borrador del pedido.
     *
     * Las líneas pasan a `pendiente` con su `enviado_en` y quedan visibles en
     * el KDS. Si ya no hay borradores la operación es idempotente.
     */
    public function enviarComanda(Request $request, Pedido $pedido): JsonResponse
    {
        if ($pedido->estado !== 'pendiente') {
            return response()->json(['message' => 'El pedido ya fue procesado.'], 422);
        }

        $enviadas = DB::transaction(function () use ($request, $pedido) {
            $lineas = $pedido->detalles()
                ->where('estado', 'borrador')
                ->lockForUpdate()
                ->get();

            foreach ($lineas as $linea) {
                $linea->update([
                    'estado' => 'pendiente',
                    'enviado_en' => now(),
                ]);

                $linea->eventos()->create([
                    'estado_anterior' => 'borrador',
                    'estado_nuevo' => 'pendiente',
                    'usuario_id' => $request->user()->id,
                    'origen' => 'pos',
                    'motivo' => 'Comanda enviada a cocina',
                ]);
            }

            if ($lineas->isNotEmpty()) {
                $this->recalcular($pedido);
            }

            return $lineas;
        });

        if ($enviadas->isNotEmpty()) {
            PedidoActualizado::dispatch($pedido->id, 'comanda', $pedido->mesa_id);
        }

        return response()->json([
            'pedido' => $pedido->fresh([
                'detalles.plato' => fn ($query) => $query
                    ->select('id', 'nombre', 'precio', 'imagen'),
            ]),
            'enviados' => $enviadas->count(),
        ]);
    }

    /**
     * Actualiza la cantidad de una línea del carrito.
     */
    public function actualizarCantidad(Request $request, PedidoDetalle $detalle): JsonResponse
    {
        if ($mensaje = $this->mensajeEdicionBloqueada($detalle)) {
            return response()->json(['message' => $mensaje], 422);
        }

        $datos = $request->validate([
            'cantidad' => 'required|integer|min:1|max:999',
        ]);

        $detalle->update(['cantidad' => $datos['cantidad']]);
        $this->recalcular($detalle->pedido);

        LineaPedidoActualizada::dispatch(
            $detalle->pedido_id,
            $detalle->id,
            $detalle->estado,
            $detalle->estado,
            'cantidad',
        );

        return response()->json($detalle->fresh([
            'plato' => fn ($query) => $query
                ->select('id', 'nombre', 'precio', 'imagen'),
        ]));
    }

    /**
     * Guarda la nota de cocina de una línea.
     */
    public function guardarNota(Request $request, PedidoDetalle $detalle): JsonResponse
    {
        if ($mensaje = $this->mensajeEdicionBloqueada($detalle)) {
            return response()->json(['message' => $mensaje], 422);
        }

        $datos = $request->validate([
            'nota' => 'nullable|string|max:255',
        ]);

        $detalle->update(['nota' => $datos['nota'] ?? null]);

        LineaPedidoActualizada::dispatch(
            $detalle->pedido_id,
            $detalle->id,
            $detalle->estado,
            $detalle->estado,
            'nota',
        );

        return response()->json($detalle->fresh([
            'plato' => fn ($query) => $query
                ->select('id', 'nombre', 'precio', 'imagen'),
        ]));
    }

    /**
     * Elimina una línea del carrito. Si el pedido queda sin líneas se elimina
     * y la mesa vuelve a quedar libre.
     */
    public function eliminarLinea(PedidoDetalle $detalle): JsonResponse
    {
        if (! in_array($detalle->estado, ['borrador', 'pendiente'], true)) {
            $mensaje = in_array($detalle->estado, ['en_cocina', 'preparado'], true)
                ? 'La línea está en preparación o lista para servir. Cocina debe completarla o un administrador debe cancelarla.'
                : 'La línea ya fue entregada; no se puede eliminar.';

            return response()->json(['message' => $mensaje], 422);
        }

        $pedido = $detalle->pedido()->with('detalles')->first();

        if ($pedido && $pedido->estado !== 'pendiente') {
            return response()->json([
                'message' => 'Solo se pueden modificar líneas de pedidos pendientes.',
            ], 422);
        }

        $pedidoId = $detalle->pedido_id;
        $mesaId = $pedido?->mesa_id;
        $estadoAnterior = $detalle->estado;
        $pedidoEliminado = false;

        if ($pedido && $pedido->estado === 'pendiente') {
            $detalle->delete();

            if ($pedido->detalles()->count() === 0) {
                $this->union->liberarGrupo($pedido->mesa);
                $pedido->delete();
                $pedidoEliminado = true;
            } else {
                $this->recalcular($pedido);
            }
        } else {
            $detalle->delete();
        }

        LineaPedidoActualizada::dispatch(
            $pedidoId,
            $detalle->id,
            $estadoAnterior,
            null,
            'eliminada',
        );

        if ($pedidoEliminado) {
            PedidoActualizado::dispatch($pedidoId, 'eliminado', $mesaId);
        }

        return response()->json(null, 204);
    }

    /**
     * Aplica descuento y/o propina al pedido.
     */
    public function aplicarOpciones(Request $request, Pedido $pedido): JsonResponse
    {
        $datos = $request->validate([
            'descuento' => 'nullable|numeric|min:0',
            'propina' => 'nullable|numeric|min:0',
        ]);

        $pedido->update([
            'descuento' => $datos['descuento'] ?? 0,
            'propina' => $datos['propina'] ?? 0,
        ]);

        $this->recalcular($pedido);

        PedidoActualizado::dispatch($pedido->id, 'opciones', $pedido->mesa_id);

        return response()->json($pedido->fresh(['detalles.plato']));
    }

    /**
     * Mueve el pedido a otra mesa libre.
     */
    public function moverMesa(Request $request, Pedido $pedido): JsonResponse
    {
        $datos = $request->validate([
            'mesa_id' => 'required|integer|exists:mesas,id',
        ]);

        if ($pedido->estado !== 'pendiente') {
            return response()->json(['error' => 'Solo se pueden mover pedidos pendientes.'], 422);
        }

        $this->union->validarNoMovible($pedido);

        $destino = Mesa::findOrFail($datos['mesa_id']);

        if ($destino->id === $pedido->mesa_id) {
            return response()->json(['error' => 'El pedido ya está en esa mesa.'], 422);
        }

        if ($destino->mesa_principal_id !== null || $destino->unidas()->exists()) {
            throw ValidationException::withMessages([
                'mesa_id' => 'La mesa destino pertenece a un grupo. Seleccione una mesa libre.',
            ]);
        }

        $ocupada = Pedido::where('mesa_id', $destino->id)
            ->where('estado', 'pendiente')
            ->exists();

        if ($ocupada) {
            return response()->json(['error' => 'La mesa destino está ocupada.'], 422);
        }

        $origen = $pedido->mesa;

        $pedido->update(['mesa_id' => $destino->id]);
        $destino->update(['estado' => 'ocupada']);
        $origen?->update(['estado' => 'libre']);

        PedidoActualizado::dispatch($pedido->id, 'mesa', $destino->id);

        return response()->json($pedido->fresh(['mesa.area', 'detalles.plato']));
    }

    /**
     * Cobra el pedido: calcula totales, genera comprobante, libera la mesa y
     * finaliza el pedido.
     */
    public function cobrar(Request $request, Pedido $pedido): JsonResponse
    {
        if ($pedido->estado !== 'pendiente') {
            return response()->json(['error' => 'El pedido ya fue procesado.'], 422);
        }

        $datos = $request->validate([
            'cliente_id' => 'nullable|integer|exists:clientes,id',
            'nombre_cliente' => 'nullable|string|max:255',
            'documento_cliente' => CobroValidator::reglasDocumento(
                (string) $request->input('tipo_comprobante'),
            ),
            'tipo_comprobante' => 'required|in:ticket,boleta,factura',
            'metodo_pago' => 'required|in:efectivo,tarjeta',
            'monto_recibido' => 'nullable|numeric|min:0',
            'descuento' => 'nullable|numeric|min:0',
            'propina' => 'nullable|numeric|min:0',
        ], CobroValidator::mensajesDocumento());

        $sinServir = $this->lineaEstado->detallesSinServir($pedido);

        if ($sinServir->isNotEmpty()) {
            return $this->respuestaCobroBloqueado($sinServir);
        }

        DB::transaction(function () use ($pedido, $datos) {
            $pedido = Pedido::whereKey($pedido->id)->lockForUpdate()->firstOrFail();

            $sinServir = $this->lineaEstado->detallesSinServir($pedido);

            if ($sinServir->isNotEmpty()) {
                throw new HttpResponseException($this->respuestaCobroBloqueado($sinServir));
            }

            $pedido->load('detalles.plato');

            $subtotal = (float) $pedido->detalles->sum(
                fn (PedidoDetalle $d) => (float) $d->precio * $d->cantidad
            );
            $descuento = (float) ($datos['descuento'] ?? $pedido->descuento ?? 0);
            $propina = (float) ($datos['propina'] ?? $pedido->propina ?? 0);

            // Precios con IGV incluido: se desagrega para el comprobante.
            $total = max(0, $subtotal - $descuento + $propina);
            $gravado = round($total / 1.18, 2);
            $igv = round($total - $gravado, 2);

            CobroValidator::validarMontoExacto(
                $datos['monto_recibido'] ?? null,
                $total,
                $datos['metodo_pago'],
            );

            // Numeración del comprobante para boleta/factura.
            $serie = null;
            $correlativo = null;
            if (in_array($datos['tipo_comprobante'], ['boleta', 'factura'], true)) {
                $serieDoc = SerieDocumento::where('tipo_documento', $datos['tipo_comprobante'])
                    ->where('activo', true)
                    ->first();
                if ($serieDoc) {
                    $correlativo = SerieDocumento::siguiente($serieDoc->serie);
                    $serie = $serieDoc->serie;
                }
            }

            $montoRecibido = $datos['monto_recibido'] ?? $total;

            $pedido->update([
                'estado' => 'completada',
                'cliente_id' => $datos['cliente_id'] ?? null,
                'nombre_cliente' => ($datos['nombre_cliente'] ?? null) ?: 'Público general',
                'documento_cliente' => $datos['documento_cliente'] ?? null,
                'tipo_comprobante' => $datos['tipo_comprobante'],
                'metodo_pago' => $datos['metodo_pago'],
                'monto_recibido' => $montoRecibido,
                'vuelto' => $montoRecibido !== null ? max(0, $montoRecibido - $total) : 0,
                'descuento' => $descuento,
                'propina' => $propina,
                'subtotal' => $total,
                'igv' => $igv,
                'total' => $total,
                'total_gravado' => $gravado,
                'serie' => $serie,
                'correlativo' => $correlativo,
            ]);

            $this->union->liberarGrupo($pedido->mesa);
        });

        PedidoActualizado::dispatch($pedido->id, 'cobrado', $pedido->mesa_id);

        return response()->json([
            'pedido' => $pedido->fresh(['detalles.plato']),
            'mensaje' => 'Cobro registrado correctamente.',
        ]);
    }

    /**
     * Busca clientes por nombre o documento para el cobro.
     */
    public function buscarClientes(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $clientes = Cliente::query()
            ->when($q !== '', function ($query) use ($q) {
                $query->where('nombre', 'like', "%{$q}%")
                    ->orWhere('numero_documento', 'like', "%{$q}%");
            })
            ->orderBy('nombre')
            ->limit(20)
            ->get()
            ->map(fn (Cliente $c) => [
                'id' => $c->id,
                'nombre' => $c->nombre,
                'documento' => $c->numero_documento,
            ]);

        return response()->json($clientes);
    }

    /**
     * Entrega en mesa de una línea preparada (mozo/administrador).
     */
    public function entregarLinea(Request $request, PedidoDetalle $detalle): JsonResponse
    {
        $detalle = $this->lineaEstado->entregar($detalle, $request->user(), 'pos');
        $pedido = $detalle->pedido()->with('detalles')->first();

        return response()->json([
            'detalle' => new LineaCocinaResource($detalle),
            'pedido_listo_para_cobro' => $pedido
                ? $this->lineaEstado->puedeCobrarse($pedido)
                : false,
        ]);
    }

    /**
     * Entrega masiva de las líneas preparadas de un pedido.
     */
    public function entregarPedido(Request $request, Pedido $pedido): JsonResponse
    {
        $resultado = $this->lineaEstado->transicionarPedido(
            $pedido,
            'entregar',
            $request->user(),
            'pos',
        );

        return response()->json([
            ...$resultado,
            'pedido_listo_para_cobro' => $this->lineaEstado->puedeCobrarse($pedido),
        ]);
    }

    /**
     * Mensaje de bloqueo cuando una línea ya no admite edición desde el POS.
     */
    protected function mensajeEdicionBloqueada(PedidoDetalle $detalle): ?string
    {
        return match ($detalle->estado) {
            'en_cocina' => 'La línea ya está en cocina; no se puede modificar.',
            'preparado' => 'La línea ya fue preparada; no se puede modificar.',
            'servido' => 'La línea ya fue entregada; no se puede modificar.',
            default => null,
        };
    }

    /**
     * Recalcula los totales de un pedido pendiente a partir de sus líneas.
     * Los precios ya incluyen IGV, por lo que el total no vuelve a sumarlo.
     */
    protected function recalcular(Pedido $pedido): void
    {
        $pedido->load('detalles');

        $subtotal = (float) $pedido->detalles->sum(
            fn (PedidoDetalle $d) => (float) $d->precio * $d->cantidad
        );
        $descuento = (float) $pedido->descuento;
        $propina = (float) $pedido->propina;
        $total = max(0, $subtotal - $descuento + $propina);
        $gravado = round($total / 1.18, 2);

        $pedido->update([
            'subtotal' => $total,
            'total' => $total,
            'total_gravado' => $gravado,
            'igv' => round($total - $gravado, 2),
        ]);
    }

    /**
     * Mesas libres y sin grupo, excluyendo las mesas indicadas.
     *
     * @param  array<int, int>  $exceptoIds
     */
    protected function mesasLibresQuery(?int $exceptoId = null, array $exceptoIds = [])
    {
        return Mesa::with('area')
            ->disponibles()
            ->when($exceptoId, fn ($q) => $q->where('id', '!=', $exceptoId))
            ->when($exceptoIds !== [], fn ($q) => $q->whereNotIn('id', $exceptoIds))
            ->orderBy('area_id')
            ->orderBy('nombre')
            ->get();
    }
}
