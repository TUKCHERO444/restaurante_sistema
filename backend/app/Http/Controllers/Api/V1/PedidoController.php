<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\LineaPedidoActualizada;
use App\Events\PedidoActualizado;
use App\Http\Controllers\Controller;
use App\Models\Caja;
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

/** CRUD de pedidos con checkout, gestión de platos y numeración de comprobantes. */
class PedidoController extends Controller
{
    public function __construct(
        private readonly LineaEstadoService $lineaEstado,
        private readonly UnionMesasService $union,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json(Pedido::with([
            'mesa.principal:id,nombre',
            'mesa.unidas:id,nombre,mesa_principal_id',
            'usuario',
            'cliente',
        ])->paginate(15));
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglas());

        if (! empty($datos['mesa_id'])) {
            $principal = $this->union->resolverPrincipal(Mesa::findOrFail($datos['mesa_id']));

            if (Pedido::where('mesa_id', $principal->id)->where('estado', 'pendiente')->exists()) {
                throw ValidationException::withMessages([
                    'mesa_id' => 'La mesa o el grupo ya tienen un pedido pendiente.',
                ]);
            }

            $datos['mesa_id'] = $principal->id;
        }

        $datos['usuario_id'] = $request->user()->id;
        $datos['estado'] = 'pendiente';

        // Caja activa del usuario
        $cajaAbierta = Caja::where('usuario_id', $request->user()->id)
            ->where('estado', 'abierta')
            ->first();
        $datos['caja_id'] = $cajaAbierta?->id;

        return response()->json(Pedido::create($datos), 201);
    }

    public function show(Pedido $pedido): JsonResponse
    {
        return response()->json($pedido->load([
            'mesa.principal:id,nombre',
            'mesa.unidas:id,nombre,mesa_principal_id',
            'usuario',
            'cliente',
            'caja',
            'detalles.plato',
            'reparto',
        ]));
    }

    public function update(Request $request, Pedido $pedido): JsonResponse
    {
        if ($pedido->estado !== 'pendiente') {
            return response()->json(['error' => 'Solo se pueden editar pedidos pendientes.'], 422);
        }

        $datos = $request->validate($this->reglas(true));

        if (array_key_exists('mesa_id', $datos) && $datos['mesa_id'] !== null
            && (int) $datos['mesa_id'] !== $pedido->mesa_id) {
            $this->union->validarNoMovible($pedido);

            $destino = Mesa::findOrFail($datos['mesa_id']);

            if ($destino->mesa_principal_id !== null || $destino->unidas()->exists()) {
                throw ValidationException::withMessages([
                    'mesa_id' => 'La mesa destino pertenece a un grupo.',
                ]);
            }

            if (Pedido::where('mesa_id', $destino->id)->where('estado', 'pendiente')->exists()) {
                throw ValidationException::withMessages([
                    'mesa_id' => 'La mesa destino ya tiene un pedido pendiente.',
                ]);
            }

            $datos['mesa_id'] = $this->union->resolverPrincipal($destino)->id;
        }

        $pedido->update($datos);

        PedidoActualizado::dispatch($pedido->id, 'actualizado', $pedido->mesa_id);

        return response()->json($pedido);
    }

    public function destroy(Pedido $pedido): JsonResponse
    {
        if ($pedido->estado !== 'pendiente') {
            return response()->json(['error' => 'Solo se pueden eliminar pedidos pendientes.'], 422);
        }

        $pedidoId = $pedido->id;
        $mesaId = $pedido->mesa_id;

        DB::transaction(function () use ($pedido): void {
            $this->union->liberarGrupo($pedido->mesa);
            $pedido->delete();
        });

        PedidoActualizado::dispatch($pedidoId, 'eliminado', $mesaId);

        return response()->json(null, 204);
    }

    /**
     * Agregar plato al pedido.
     */
    public function addDetalle(Request $request, Pedido $pedido): JsonResponse
    {
        if ($pedido->estado !== 'pendiente') {
            return response()->json(['error' => 'Solo se pueden agregar platos a pedidos pendientes.'], 422);
        }

        $datos = $request->validate([
            'plato_id' => 'required|exists:platos,id',
            'cantidad' => 'required|integer|min:1|max:999',
            'nota' => 'nullable|string|max:255',
        ]);

        [$detalle, $creado] = DB::transaction(function () use ($pedido, $datos) {
            $plato = Plato::lockForUpdate()->findOrFail($datos['plato_id']);
            $precio = $plato->precio_venta;
            $nota = $datos['nota'] ?? null;

            // Misma regla que en el POS: si el plato ya está en el pedido se
            // suma a esa línea. La nota debe coincidir para no mezclar
            // preparaciones distintas (p. ej. "sin cebolla").
            $lineaExistente = $pedido->detalles()
                ->where('plato_id', $plato->id)
                ->where('estado', 'pendiente')
                ->where('precio', $precio)
                ->when(
                    $nota === null || $nota === '',
                    fn ($query) => $query->where(function ($sub) {
                        $sub->whereNull('nota')->orWhere('nota', '');
                    }),
                    fn ($query) => $query->where('nota', $nota),
                )
                ->lockForUpdate()
                ->first();

            $cantidadActual = (int) $pedido->detalles()
                ->where('plato_id', $plato->id)
                ->sum('cantidad');
            $cantidadNueva = $cantidadActual + $datos['cantidad'];

            if ($cantidadNueva > 999) {
                throw ValidationException::withMessages([
                    'cantidad' => 'La cantidad máxima por plato es 999.',
                ]);
            }

            if ($lineaExistente) {
                $lineaExistente->update([
                    'cantidad' => $lineaExistente->cantidad + $datos['cantidad'],
                ]);

                return [$lineaExistente, false];
            }

            return [
                $pedido->detalles()->create([
                    'plato_id' => $plato->id,
                    'cantidad' => $datos['cantidad'],
                    'precio' => $precio,
                    'nota' => $nota,
                    'estado' => 'pendiente',
                ]),
                true,
            ];
        });

        LineaPedidoActualizada::dispatch(
            $pedido->id,
            $detalle->id,
            $detalle->estado,
            $detalle->estado,
            $creado ? 'creada' : 'cantidad',
        );

        return response()->json($detalle->fresh('plato'), $creado ? 201 : 200);
    }

    /**
     * Actualizar cantidad de un detalle.
     */
    public function updateDetalle(Request $request, Pedido $pedido, PedidoDetalle $detalle): JsonResponse
    {
        if ($pedido->estado !== 'pendiente') {
            return response()->json(['error' => 'Solo se pueden modificar pedidos pendientes.'], 422);
        }

        if ($detalle->estado !== 'pendiente') {
            return response()->json([
                'message' => 'La línea ya está en cocina; no se puede modificar.',
            ], 422);
        }

        $datos = $request->validate([
            'cantidad' => 'required|integer|min:1|max:999',
        ]);

        $detalle->update(['cantidad' => $datos['cantidad']]);

        LineaPedidoActualizada::dispatch(
            $detalle->pedido_id,
            $detalle->id,
            $detalle->estado,
            $detalle->estado,
            'cantidad',
        );

        return response()->json($detalle);
    }

    /**
     * Eliminar detalle del pedido.
     */
    public function removeDetalle(Pedido $pedido, PedidoDetalle $detalle): JsonResponse
    {
        if ($pedido->estado !== 'pendiente') {
            return response()->json(['error' => 'Solo se pueden modificar pedidos pendientes.'], 422);
        }

        if ($detalle->estado !== 'pendiente') {
            return response()->json([
                'message' => in_array($detalle->estado, ['en_cocina', 'preparado'], true)
                    ? 'La línea está en preparación o lista para servir. Cocina debe completarla o un administrador debe cancelarla.'
                    : 'La línea ya fue entregada; no se puede eliminar.',
            ], 422);
        }

        $pedidoId = $detalle->pedido_id;
        $detalleId = $detalle->id;
        $estadoAnterior = $detalle->estado;
        $mesaId = $pedido->mesa_id;
        $pedidoEliminado = false;

        DB::transaction(function () use ($detalle, $pedido, &$pedidoEliminado): void {
            $detalle->delete();

            if ($pedido->detalles()->count() === 0) {
                $this->union->liberarGrupo($pedido->mesa);
                $pedido->delete();
                $pedidoEliminado = true;
            }
        });

        LineaPedidoActualizada::dispatch(
            $pedidoId,
            $detalleId,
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
     * Checkout: completar pedido, calcular totales y generar comprobante.
     */
    public function checkout(Request $request, Pedido $pedido): JsonResponse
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

            // Calcular totales
            $subtotal = $pedido->detalles->sum(fn ($d) => $d->precio * $d->cantidad);
            $descuento = $datos['descuento'] ?? 0;
            $propina = $datos['propina'] ?? 0;
            $igv = ($subtotal - $descuento) * 0.18;
            $total = $subtotal - $descuento + $igv + $propina;

            CobroValidator::validarMontoExacto(
                $datos['monto_recibido'] ?? null,
                $total,
                $datos['metodo_pago'],
            );

            $montoRecibido = $datos['monto_recibido'] ?? $total;

            // Generar comprobante si es boleta/factura
            $serie = null;
            $correlativo = null;
            if (in_array($datos['tipo_comprobante'], ['boleta', 'factura'])) {
                $tipoDoc = $datos['tipo_comprobante'] === 'boleta' ? 'boleta' : 'factura';
                $serieDoc = SerieDocumento::where('tipo_documento', $tipoDoc)->where('activo', true)->first();
                if ($serieDoc) {
                    $correlativo = SerieDocumento::siguiente($serieDoc->serie);
                    $serie = $serieDoc->serie;
                }
            }

            // Actualizar pedido
            $pedido->update([
                'estado' => 'completada',
                'cliente_id' => $datos['cliente_id'] ?? null,
                'nombre_cliente' => ($datos['nombre_cliente'] ?? null) ?: 'Público general',
                'documento_cliente' => $datos['documento_cliente'] ?? null,
                'tipo_comprobante' => $datos['tipo_comprobante'],
                'metodo_pago' => $datos['metodo_pago'],
                'monto_recibido' => $montoRecibido,
                'vuelto' => max(0, $montoRecibido - $total),
                'descuento' => $descuento,
                'propina' => $propina,
                'subtotal' => $subtotal,
                'igv' => $igv,
                'total' => $total,
                'total_gravado' => $subtotal - $descuento,
                'serie' => $serie,
                'correlativo' => $correlativo,
            ]);

            // Al cerrar la cuenta, el grupo se separa y todas las mesas quedan libres.
            $this->union->liberarGrupo($pedido->mesa);
        });

        PedidoActualizado::dispatch($pedido->id, 'cobrado', $pedido->mesa_id);

        return response()->json($pedido->fresh(['detalles.plato']));
    }

    /**
     * Cancelar pedido.
     */
    public function cancelar(Pedido $pedido): JsonResponse
    {
        if ($pedido->estado !== 'pendiente') {
            return response()->json(['error' => 'Solo se pueden cancelar pedidos pendientes.'], 422);
        }

        DB::transaction(function () use ($pedido): void {
            $pedido->update(['estado' => 'anulada']);
            $this->union->liberarGrupo($pedido->mesa);
        });

        PedidoActualizado::dispatch($pedido->id, 'cancelado', $pedido->mesa_id);

        return response()->json($pedido);
    }

    /**
     * Reglas del payload del cliente.
     *
     * `usuario_id` y `caja_id` NO se validan aquí: el servidor los deriva del
     * usuario autenticado y de su caja abierta en `store()`.
     * Ver docs/CONTRATO_API_FRONTEND.md.
     */
    protected function reglas(bool $parcial = false): array
    {
        $opcional = $parcial ? 'sometimes|' : '';

        return [
            'mesa_id' => "{$opcional}nullable|exists:mesas,id",
            'cliente_id' => "{$opcional}nullable|exists:clientes,id",
            'tipo_comprobante' => "{$opcional}nullable|in:ticket,boleta,factura",
            'metodo_pago' => "{$opcional}nullable|in:efectivo,tarjeta",
            'nombre_cliente' => "{$opcional}nullable|string|max:255",
            'documento_cliente' => "{$opcional}nullable|string|max:255",
            'notas' => "{$opcional}nullable|string",
        ];
    }
}
