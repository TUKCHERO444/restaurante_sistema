<?php

namespace App\Models;

class Plato extends ModeloBase
{
    protected $table = 'platos';

    protected $fillable = [
        'categoria_id',
        'nombre',
        'precio_venta',
        'imagen',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'precio_venta' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }

    public function categoria()
    {
        return $this->belongsTo(Categoria::class, 'categoria_id');
    }

    public function detalles()
    {
        return $this->hasMany(PedidoDetalle::class, 'plato_id');
    }

    /** Insumos de la receta de este plato. */
    public function ingredientes()
    {
        return $this->belongsToMany(
            Producto::class,
            'plato_ingredientes',
            'plato_id',
            'producto_id',
        )->withPivot('cantidad');
    }

    /** Costo de la receta: suma(costo insumo x cantidad). */
    public function getCostoRecetaAttribute(): float
    {
        return (float) $this->ingredientes->sum(
            fn (Producto $insumo) => (float) $insumo->costo * (float) $insumo->pivot->cantidad,
        );
    }
}
