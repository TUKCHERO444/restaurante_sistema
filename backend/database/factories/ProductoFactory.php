<?php

namespace Database\Factories;

use App\Models\Categoria;
use App\Models\Producto;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Producto> */
class ProductoFactory extends Factory
{
    protected $model = Producto::class;

    public function definition(): array
    {
        return [
            'categoria_id' => Categoria::factory(),
            'nombre' => fake()->unique()->words(2, true),
            'codigo' => 'I-'.fake()->unique()->numberBetween(1000, 99999),
            'codigo_barras' => fake()->boolean(30) ? fake()->unique()->ean13() : null,
            'precio' => 0,
            'precio_promocional' => null,
            'costo' => fake()->randomFloat(2, 1, 40),
            'stock' => fake()->numberBetween(0, 200),
            'vendible' => false,
            'imagen' => null,
            'activo' => true,
            'recomendado_chef' => false,
            'nuevo' => false,
        ];
    }
}
