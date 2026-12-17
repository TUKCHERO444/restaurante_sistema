/**
 * Utilidades monetarias centralizadas.
 *
 * El backend (Laravel) castea los montos como `decimal:2`, por lo que la API
 * los serializa como string (p. ej. `"24.50"`). Estas funciones normalizan
 * cualquier valor recibido antes de mostrarlo o calcular con él, evitando
 * errores como `precio.toFixed is not a function`.
 *
 * Son genéricas y reutilizables en cualquier módulo (POS, caja, pedidos,
 * notas de crédito, reportes, etc.). No dependen del contexto del POS.
 */

/** Valor monetario tal como puede llegar desde la API o un formulario. */
export type MoneyValue = number | string | null | undefined;

/**
 * Convierte un valor monetario a número de forma segura.
 *
 * - Acepta `number` o `string` (incluido `""`).
 * - Devuelve `0` para `null`, `undefined`, `""` o valores no numéricos.
 *
 * @example
 * toNumber('24.50') // 24.5
 * toNumber(null)    // 0
 */
export function toNumber(value: MoneyValue): number {
  if (value === null || value === undefined || value === '') return 0;

  const numero = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(numero) ? numero : 0;
}

/**
 * Formatea un valor monetario con una cantidad fija de decimales, sin símbolo.
 *
 * @example
 * formatMoney('24.5') // "24.50"
 */
export function formatMoney(value: MoneyValue, decimals = 2): string {
  return toNumber(value).toFixed(decimals);
}

/**
 * Formatea un valor monetario en soles peruanos.
 *
 * @example
 * formatSoles('24.5') // "S/ 24.50"
 */
export function formatSoles(value: MoneyValue, decimals = 2): string {
  return `S/ ${formatMoney(value, decimals)}`;
}
