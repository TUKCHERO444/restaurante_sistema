<?php

namespace App\Services\Cocina;

use App\Models\Configuracion;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\PedidoDetalle;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Construye la cola de cocina: pedidos activos con sus líneas pendientes,
 * en preparación o preparadas. No expone precios, costos ni stock.
 */
class ColaCocinaService
{
    private const ESTADOS_ACTIVOS = ['pendiente', 'en_cocina', 'preparado'];

    public const CANTIDAD_POR_PAGINA = 9;

    /**
     * @return array<string, mixed>
     */
    public function cola(?string $origen = null): array
    {
        $pedidos = $this->consulta($origen)->get();

        return $this->construirRespuesta($pedidos, null);
    }

    public function colaPaginada(?string $origen, int $pagina, int $cantidad): array
    {
        $paginacion = $this->consulta($origen)->paginate($cantidad, ['*'], 'page', $pagina);

        return $this->construirRespuesta(collect($paginacion->items()), $paginacion);
    }

    private function construirRespuesta(Collection $pedidos, ?LengthAwarePaginator $paginacion): array
    {
        $ahora = now();
        $lineas = $pedidos->flatMap(fn (Pedido $pedido) => $pedido->detalles);

        $respuesta = [
            'servidor_en' => $ahora->toIso8601String(),
            'configuracion' => $this->configuracion(),
            'resumen' => [
                'pendientes' => $lineas->where('estado', 'pendiente')->count(),
                'en_cocina' => $lineas->where('estado', 'en_cocina')->count(),
                'preparados' => $lineas->where('estado', 'preparado')->count(),
                'tiempo_medio_preparacion_seg' => $this->tiempoMedioPreparacion($lineas),
            ],
            'pedidos' => $pedidos->map(fn (Pedido $pedido) => $this->serializarPedido($pedido, $ahora))->values(),
        ];

        if ($paginacion) {
            $respuesta['meta'] = [
                'current_page' => $paginacion->currentPage(),
                'last_page' => $paginacion->lastPage(),
                'per_page' => $paginacion->perPage(),
                'total' => $paginacion->total(),
            ];
        }

        return $respuesta;
    }

    /**
     * Resumen de contadores para las respuestas de las transiciones.
     *
     * @return array{pendientes: int, en_cocina: int, preparados: int, tiempo_medio_preparacion_seg: int|null}
     */
    public function resumen(): array
    {
        $data = $this->cola();

        return $data['resumen'];
    }

    private function consulta(?string $origen)
    {
        $prioridad = PedidoDetalle::query()
            ->selectRaw('MAX(prioridad)')
            ->whereColumn('pedido_detalles.pedido_id', 'pedidos.id')
            ->whereIn('estado', self::ESTADOS_ACTIVOS);

        // Las líneas heredadas pueden no tener `enviado_en`; se usa la fecha de
        // creación para que el contador del pedido no se quede en 00:00.
        $antigua = PedidoDetalle::query()
            ->selectRaw('MIN(COALESCE(enviado_en, creado_en))')
            ->whereColumn('pedido_detalles.pedido_id', 'pedidos.id')
            ->whereIn('estado', self::ESTADOS_ACTIVOS);

        return Pedido::query()
            ->select('pedidos.*')
            ->selectSub($prioridad, 'prioridad_efectiva')
            ->selectSub($antigua, 'linea_mas_antigua_en')
            ->where('estado', 'pendiente')
            ->whereHas('detalles', fn ($query) => $query->whereIn('estado', self::ESTADOS_ACTIVOS))
            ->when($origen === 'mesa', fn ($query) => $query->whereNotNull('mesa_id'))
            ->when($origen === 'delivery', fn ($query) => $query
                ->whereNull('mesa_id')
                ->whereHas('reparto'))
            ->when($origen === 'mostrador', fn ($query) => $query
                ->whereNull('mesa_id')
                ->whereDoesntHave('reparto'))
            ->with([
                'mesa:id,nombre,area_id,mesa_principal_id',
                'mesa.area:id,nombre',
                'mesa.principal:id,nombre,mesa_principal_id',
                'mesa.principal.unidas:id,nombre,mesa_principal_id',
                'mesa.unidas:id,nombre,mesa_principal_id',
                'usuario:id,nombre',
                'reparto:id,pedido_id',
                'detalles' => fn ($query) => $query
                    ->whereIn('estado', self::ESTADOS_ACTIVOS)
                    ->orderBy('enviado_en')
                    ->orderBy('id'),
                'detalles.plato:id,nombre',
            ])
            ->orderByDesc('prioridad_efectiva')
            ->orderBy('linea_mas_antigua_en')
            ->orderBy('pedidos.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function serializarPedido(Pedido $pedido, Carbon $ahora): array
    {
        $origen = $pedido->mesa_id
            ? 'mesa'
            : ($pedido->reparto ? 'delivery' : 'mostrador');

        return [
            'id' => $pedido->id,
            'origen' => $origen,
            'mesa' => $pedido->mesa ? $this->serializarMesa($pedido->mesa) : null,
            'usuario' => $pedido->usuario ? [
                'id' => $pedido->usuario->id,
                'nombre' => $pedido->usuario->nombre,
            ] : null,
            'creado_en' => $this->iso($pedido->creado_en),
            'prioridad' => (int) ($pedido->prioridad_efectiva ?? 0),
            'linea_mas_antigua_en' => $this->iso($pedido->linea_mas_antigua_en),
            'detalles' => $pedido->detalles->map(
                fn (PedidoDetalle $detalle) => $this->serializarLinea($detalle, $ahora),
            )->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializarMesa(Mesa $mesa): array
    {
        $principal = $mesa->mesa_principal_id && $mesa->principal
            ? $mesa->principal
            : $mesa;

        $mesas = collect([$principal])
            ->merge($principal->unidas)
            ->unique('id')
            ->values()
            ->map(fn (Mesa $item) => [
                'id' => $item->id,
                'nombre' => $item->nombre,
                'es_principal' => $item->id === $principal->id,
            ]);

        return [
            'id' => $mesa->id,
            'nombre' => $mesa->nombre,
            'nombre_grupo' => $mesa->nombre_grupo,
            'area' => $mesa->area?->nombre,
            'mesas' => $mesas,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializarLinea(PedidoDetalle $detalle, Carbon $ahora): array
    {
        $enviado = $detalle->enviado_en ?? $detalle->creado_en;

        $preparacion = $detalle->inicio_en && $detalle->preparado_en
            ? (int) $detalle->inicio_en->diffInSeconds($detalle->preparado_en)
            : null;

        $esperaEntrega = $detalle->estado === 'preparado' && $detalle->preparado_en
            ? (int) $detalle->preparado_en->diffInSeconds($ahora)
            : null;

        return [
            'id' => $detalle->id,
            'plato' => $detalle->plato ? [
                'id' => $detalle->plato->id,
                'nombre' => $detalle->plato->nombre,
            ] : null,
            'cantidad' => $detalle->cantidad,
            'nota' => $detalle->nota,
            'estado' => $detalle->estado,
            'prioridad' => $detalle->prioridad,
            'enviado_en' => $this->iso($enviado),
            'inicio_en' => $this->iso($detalle->inicio_en),
            'preparado_en' => $this->iso($detalle->preparado_en),
            'servido_en' => $this->iso($detalle->servido_en),
            'espera_segundos' => $enviado ? max(0, (int) $enviado->diffInSeconds($ahora)) : null,
            'preparacion_segundos' => $preparacion,
            'espera_entrega_segundos' => $esperaEntrega,
        ];
    }

    private function tiempoMedioPreparacion(Collection $lineas): ?int
    {
        $tiempos = $lineas
            ->filter(fn (PedidoDetalle $linea) => $linea->inicio_en && $linea->preparado_en)
            ->map(fn (PedidoDetalle $linea) => (int) $linea->inicio_en->diffInSeconds($linea->preparado_en));

        return $tiempos->isEmpty() ? null : (int) round($tiempos->avg());
    }

    /**
     * @return array{refresco_segundos: int, umbral_verde_min: int, umbral_ambar_min: int, alerta_preparado_min: int}
     */
    private function configuracion(): array
    {
        $valores = Configuracion::query()
            ->whereIn('clave', [
                'kds_refresco_segundos',
                'kds_umbral_verde_min',
                'kds_umbral_ambar_min',
                'kds_alerta_preparado_min',
            ])
            ->pluck('valor', 'clave');

        return [
            'refresco_segundos' => $this->entero($valores, 'kds_refresco_segundos', 5),
            'umbral_verde_min' => $this->entero($valores, 'kds_umbral_verde_min', 10),
            'umbral_ambar_min' => $this->entero($valores, 'kds_umbral_ambar_min', 20),
            'alerta_preparado_min' => $this->entero($valores, 'kds_alerta_preparado_min', 5),
        ];
    }

    private function entero(Collection $valores, string $clave, int $default): int
    {
        $valor = $valores->get($clave);

        return is_numeric($valor) ? (int) $valor : $default;
    }

    private function iso(mixed $fecha): ?string
    {
        if (! $fecha) {
            return null;
        }

        return Carbon::parse($fecha)->toIso8601String();
    }
}
