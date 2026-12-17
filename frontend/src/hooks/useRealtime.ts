import { useEffect, useRef, useSyncExternalStore } from 'react';
import {
  getEcho,
  obtenerEstadoEcho,
  suscribirEstadoEcho,
} from '@/lib/echo';
import { getToken } from '@/hooks/useAuth';

/**
 * Suscribe la pantalla actual a un canal privado de Reverb.
 *
 * - Devuelve `true` mientras el WebSocket está conectado, para que las
 *   consultas puedan bajar la frecuencia de polling.
 * - Agrupa ráfagas de eventos (p. ej. iniciar un pedido completo) en una sola
 *   invalidación de caché.
 */
export function useRealtime(
  canal: string | null,
  eventos: readonly string[],
  onEvento: () => void,
): boolean {
  const estado = useSyncExternalStore(suscribirEstadoEcho, obtenerEstadoEcho);
  const onEventoRef = useRef(onEvento);

  useEffect(() => {
    onEventoRef.current = onEvento;
  }, [onEvento]);

  useEffect(() => {
    if (!canal) return;

    const echo = getEcho(getToken());
    if (!echo) return;

    let temporizador: number | undefined;
    const programar = () => {
      if (temporizador !== undefined) {
        window.clearTimeout(temporizador);
      }
      temporizador = window.setTimeout(() => {
        onEventoRef.current();
      }, 200);
    };

    const channel = echo.private(canal);
    eventos.forEach((evento) => channel.listen(`.${evento}`, programar));

    return () => {
      if (temporizador !== undefined) {
        window.clearTimeout(temporizador);
      }
      eventos.forEach((evento) => channel.stopListening(`.${evento}`, programar));
      echo.leave(canal);
    };
  }, [canal, eventos]);

  return estado === 'connected';
}
