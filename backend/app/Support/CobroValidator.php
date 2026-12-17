<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Reglas compartidas del cobro de un pedido.
 */
final class CobroValidator
{
    /**
     * Reglas del documento del cliente según el comprobante.
     *
     * @return array<int, string>
     */
    public static function reglasDocumento(string $tipoComprobante): array
    {
        return match ($tipoComprobante) {
            'boleta' => ['required', 'string', 'regex:/^\d{8}$/'],
            'factura' => ['required', 'string', 'regex:/^\d{11}$/'],
            default => ['nullable', 'string', 'max:255'],
        };
    }

    /**
     * @return array<string, string>
     */
    public static function mensajesDocumento(): array
    {
        return [
            'documento_cliente.required' => 'El documento del cliente es obligatorio para boleta o factura.',
            'documento_cliente.regex' => 'El documento no tiene el formato correcto (DNI 8 dígitos, RUC 11 dígitos).',
        ];
    }

    /**
     * El monto recibido debe coincidir exactamente con el total a cobrar.
     * En tarjeta el monto puede omitirse porque se cobra el total.
     */
    public static function validarMontoExacto(
        ?float $montoRecibido,
        float $total,
        string $metodoPago,
    ): void {
        if ($metodoPago !== 'efectivo' && $montoRecibido === null) {
            return;
        }

        if ($montoRecibido === null) {
            throw ValidationException::withMessages([
                'monto_recibido' => 'Debes ingresar el monto recibido.',
            ]);
        }

        $total = round($total, 2);
        $monto = round($montoRecibido, 2);

        if ($monto < $total) {
            throw ValidationException::withMessages([
                'monto_recibido' => 'El monto recibido no puede ser menor al total a cobrar: S/ '
                    .number_format($total, 2, '.', '').'.',
            ]);
        }

        if ($monto > $total) {
            throw ValidationException::withMessages([
                'monto_recibido' => 'El monto recibido no puede exceder el total a cobrar: S/ '
                    .number_format($total, 2, '.', '').'.',
            ]);
        }
    }
}
