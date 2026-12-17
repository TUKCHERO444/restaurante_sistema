import { api } from '../lib/api';
import type { Plato, PaginatedResponse } from '../types';

export const platosService = {
  getAll: () => api.get<PaginatedResponse<Plato>>('/platos').then((r: any) => r.data),
  get: (id: number) => api.get<Plato>(`/platos/${id}`).then((r: any) => r.data),
  create: (data: FormData) => api.post<Plato>('/platos', data, {
    headers: { 'Content-Type': 'multipart/form-data' }
  }).then((r: any) => r.data),
  update: (id: number, data: FormData) => api.put<Plato>(`/platos/${id}`, data, {
    headers: { 'Content-Type': 'multipart/form-data' }
  }).then((r: any) => r.data),
  delete: (id: number) => api.delete(`/platos/${id}`).then((r: any) => r.data),
  toggle: (id: number) => api.post<Plato>(`/platos/${id}/toggle`).then((r: any) => r.data),
  syncIngredientes: (id: number, data: { ingredientes: Array<{ id: number; cantidad: number }> }) =>
    api.post(`/platos/${id}/ingredientes`, data).then((r: any) => r.data),
};
