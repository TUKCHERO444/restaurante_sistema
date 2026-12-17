<?php

namespace App\Models;

class PedidoDetalle extends ModeloBase
{
    protected $table = 'pedido_detalles';

    protected $fillable = [
        'pedido_id',
        'producto_id',
        'plato_id',
        'cantidad',
        'precio',
        'nota',
        'estado',
        'enviado_en',
        'inicio_en',
        'preparado_en',
        'preparado_por_id',
        'servido_en',
        'servido_por_id',
        'prioridad',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'integer',
            'precio' => 'decimal:2',
            'enviado_en' => 'datetime',
            'inicio_en' => 'datetime',
            'preparado_en' => 'datetime',
            'servido_en' => 'datetime',
            'prioridad' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $detalle): void {
            // Las líneas en borrador viven solo en el carrito del POS.
            // Se envían a cocina después, al confirmar la comanda.
            if ($detalle->estado !== 'borrador') {
                $detalle->enviado_en ??= now();
            }
        });
    }

    public function pedido()
    {
        return $this->belongsTo(Pedido::class, 'pedido_id');
    }

    public function plato()
    {
        return $this->belongsTo(Plato::class, 'plato_id');
    }

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function preparadoPor()
    {
        return $this->belongsTo(Usuario::class, 'preparado_por_id');
    }

    public function servidoPor()
    {
        return $this->belongsTo(Usuario::class, 'servido_por_id');
    }

    public function eventos()
    {
        return $this->hasMany(PedidoDetalleEvento::class, 'pedido_detalle_id');
    }
}
