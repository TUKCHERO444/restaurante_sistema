import { toApiError } from './api';

/**
 * Devuelve el mensaje legible de un error de la API.
 *
 * El interceptor de Axios ya normaliza los errores a `ApiError`, por lo que
 * `error.response.data.message` no existe en este punto. Usar siempre este
 * helper evita que se muestre el texto genérico y se pierda el mensaje real
 * del backend (validaciones y reglas de negocio).
 */
export function mensajeError(error: unknown, porDefecto: string): string {
  return toApiError(error).message || porDefecto;
}
