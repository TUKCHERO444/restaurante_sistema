<?php

namespace App\Models;

class Producto extends ModeloBase
{
    protected $table = 'productos';

    protected $fillable = [
        'categoria_id',
        'nombre',
        'codigo',
        'codigo_barras',
        'precio',
        'precio_promocional',
        'costo',
        'stock',
        'vendible',
        'imagen',
        'activo',
        'recomendado_chef',
        'nuevo',
    ];

    protected function casts(): array
    {
        return [
            'precio' => 'decimal:2',
            'precio_promocional' => 'decimal:2',
            'costo' => 'decimal:2',
            'stock' => 'integer',
            'vendible' => 'boolean',
            'activo' => 'boolean',
            'recomendado_chef' => 'boolean',
            'nuevo' => 'boolean',
        ];
    }

    public function categoria()
    {
        return $this->belongsTo(Categoria::class, 'categoria_id');
    }

    public function detalles()
    {
        return $this->hasMany(PedidoDetalle::class, 'producto_id');
    }

    public function movimientos()
    {
        return $this->hasMany(MovimientoInventario::class, 'producto_id');
    }

    /** Platos que usan este producto como insumo. */
    public function platos()
    {
        return $this->belongsToMany(
            Plato::class,
            'plato_ingredientes',
            'producto_id',
            'plato_id',
        )->withPivot('cantidad');
    }
}
