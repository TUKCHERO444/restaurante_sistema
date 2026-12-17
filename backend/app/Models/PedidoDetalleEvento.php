<?php

namespace App\Models;

/**
 * Historial de transiciones de una línea de pedido.
 *
 * Cada cambio de estado (iniciar, preparado, entregar) deja un registro
 * con estado anterior, estado nuevo, usuario, origen y fecha.
 */
class PedidoDetalleEvento extends ModeloBase
{
    public const UPDATED_AT = null;

    protected $table = 'pedido_detalle_eventos';

    protected $fillable = [
        'pedido_detalle_id',
        'estado_anterior',
        'estado_nuevo',
        'usuario_id',
        'origen',
        'motivo',
    ];

    protected function casts(): array
    {
        return [
            'creado_en' => 'datetime',
        ];
    }

    public function detalle()
    {
        return $this->belongsTo(PedidoDetalle::class, 'pedido_detalle_id');
    }

    public function usuario()
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }
}
