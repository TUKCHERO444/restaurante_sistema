import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import type { ConnectionStatus } from 'laravel-echo';

const envApiUrl = (import.meta.env.VITE_API_URL as string | undefined)?.trim();
const API_BASE_URL = envApiUrl || 'http://localhost:8000/api/v1';

function apiOrigin(): string {
  try {
    return new URL(API_BASE_URL).origin;
  } catch {
    return 'http://localhost:8000';
  }
}

const APP_KEY = (import.meta.env.VITE_REVERB_APP_KEY as string | undefined)?.trim();
const HOST = (import.meta.env.VITE_REVERB_HOST as string | undefined)?.trim() || 'localhost';
const PORT = Number(import.meta.env.VITE_REVERB_PORT ?? 8080);
const SCHEME =
  (import.meta.env.VITE_REVERB_SCHEME as string | undefined)?.trim() || 'http';
const FORCE_TLS = SCHEME === 'https';

export type EchoCliente = Echo<'reverb'>;

let instancia: EchoCliente | null = null;
let tokenActual: string | null = null;

export type EstadoConexion = ConnectionStatus | 'sin-configurar';

let estado: EstadoConexion = 'disconnected';
const oyentes = new Set<() => void>();
let dejarDeEscucharEstado: (() => void) | null = null;

function actualizarEstado(nuevo: EstadoConexion): void {
  if (estado === nuevo) return;
  estado = nuevo;
  oyentes.forEach((oyente) => oyente());
}

/** Suscripción para `useSyncExternalStore`. */
export function suscribirEstadoEcho(oyente: () => void): () => void {
  oyentes.add(oyente);
  return () => oyentes.delete(oyente);
}

/** Estado actual de la conexión (snapshot para `useSyncExternalStore`). */
export function obtenerEstadoEcho(): EstadoConexion {
  return estado;
}

/**
 * Devuelve el singleton de Echo autenticado con el token Bearer del usuario.
 *
 * Si Reverb no está configurado (falta `VITE_REVERB_APP_KEY`) devuelve `null`
 * y las pantallas siguen funcionando con polling de respaldo.
 */
export function getEcho(token: string | null): EchoCliente | null {
  if (!token || !APP_KEY) {
    actualizarEstado('sin-configurar');
    return null;
  }

  if (instancia && tokenActual === token) {
    return instancia;
  }

  dejarDeEscucharEstado?.();
  dejarDeEscucharEstado = null;
  instancia?.disconnect();

  instancia = new Echo<'reverb'>({
    broadcaster: 'reverb',
    key: APP_KEY,
    wsHost: HOST,
    wsPort: PORT,
    wssPort: PORT,
    forceTLS: FORCE_TLS,
    enabledTransports: ['ws', 'wss'],
    authEndpoint: `${apiOrigin()}/api/v1/broadcasting/auth`,
    auth: {
      headers: {
        Authorization: `Bearer ${token}`,
        Accept: 'application/json',
      },
    },
    Pusher,
  });

  tokenActual = token;

  dejarDeEscucharEstado = instancia.connector.onConnectionChange(actualizarEstado);
  actualizarEstado(instancia.connector.connectionStatus());

  return instancia;
}

/** Cierra la conexión y limpia el singleton (p. ej. al cerrar sesión). */
export function disconnectEcho(): void {
  dejarDeEscucharEstado?.();
  dejarDeEscucharEstado = null;
  instancia?.disconnect();
  instancia = null;
  tokenActual = null;
  actualizarEstado('disconnected');
}
