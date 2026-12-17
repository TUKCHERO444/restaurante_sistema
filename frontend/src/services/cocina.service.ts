import { api } from '@/lib/api';
import type {
  CocinaColaResponse,
  CocinaLoteResponse,
  CocinaTransicionResponse,
  EntregaLineaResponse,
  EntregaPedidoResponse,
  OrigenCocina,
} from '@/types';

/**
 * Operaciones del KDS y de la entrega en mesa desde el POS.
 * El cliente sólo envía la acción; el servidor deriva estado, fechas y usuario.
 */
export const cocinaService = {
  async cola(origen?: OrigenCocina, page = 1, perPage = 9): Promise<CocinaColaResponse> {
    const { data } = await api.get<CocinaColaResponse>('/cocina/cola', {
      params: { page, per_page: perPage, ...(origen ? { origen } : {}) },
    });
    return data;
  },

  async iniciarLinea(detalleId: number): Promise<CocinaTransicionResponse> {
    const { data } = await api.post<CocinaTransicionResponse>(
      `/cocina/detalle/${detalleId}/iniciar`,
    );
    return data;
  },

  async marcarPreparado(detalleId: number): Promise<CocinaTransicionResponse> {
    const { data } = await api.post<CocinaTransicionResponse>(
      `/cocina/detalle/${detalleId}/preparado`,
    );
    return data;
  },

  async marcarPrioridad(
    detalleId: number,
    prioridad: 0 | 1,
  ): Promise<void> {
    await api.post(`/cocina/detalle/${detalleId}/prioridad`, { prioridad });
  },

  async iniciarPedido(pedidoId: number): Promise<CocinaLoteResponse> {
    const { data } = await api.post<CocinaLoteResponse>(
      `/cocina/pedido/${pedidoId}/iniciar`,
    );
    return data;
  },

  async marcarPreparadoPedido(pedidoId: number): Promise<CocinaLoteResponse> {
    const { data } = await api.post<CocinaLoteResponse>(
      `/cocina/pedido/${pedidoId}/preparado`,
    );
    return data;
  },

  async entregarLinea(detalleId: number): Promise<EntregaLineaResponse> {
    const { data } = await api.post<EntregaLineaResponse>(
      `/pos/detalle/${detalleId}/entregar`,
    );
    return data;
  },

  async entregarPedido(pedidoId: number): Promise<EntregaPedidoResponse> {
    const { data } = await api.post<EntregaPedidoResponse>(
      `/pos/pedido/${pedidoId}/entregar`,
    );
    return data;
  },
};
