import { api } from '../lib/api';
import type {
  Mesa,
  PaginatedResponse,
  UnirMesasResponse,
} from '../types';

export const mesasService = {
  getAll: (params?: Record<string, unknown>) =>
    api.get<PaginatedResponse<Mesa>>('/mesas', { params }).then((r) => r.data),
  get: (id: number) => api.get<Mesa>(`/mesas/${id}`).then((r) => r.data),
  create: (data: Partial<Mesa>) => api.post<Mesa>('/mesas', data).then((r) => r.data),
  update: (id: number, data: Partial<Mesa>) => api.put<Mesa>(`/mesas/${id}`, data).then((r) => r.data),
  delete: (id: number) => api.delete(`/mesas/${id}`).then((r) => r.data),
  updatePositions: (posiciones: Array<{ id: number; x: number; y: number }>) =>
    api.post('/mesas/posiciones', { posiciones }).then((r) => r.data),
  unir: (mesaPrincipalId: number, mesaIds: number[]) =>
    api
      .post<UnirMesasResponse>('/mesas/unir', {
        mesa_principal_id: mesaPrincipalId,
        mesa_ids: mesaIds,
      })
      .then((r) => r.data),
  separar: (mesaId: number) =>
    api
      .post<UnirMesasResponse>(`/mesas/${mesaId}/separar`)
      .then((r) => r.data),
};
