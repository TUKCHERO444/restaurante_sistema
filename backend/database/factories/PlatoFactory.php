<?php

namespace Database\Factories;

use App\Models\Categoria;
use App\Models\Plato;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Plato> */
class PlatoFactory extends Factory
{
    protected $model = Plato::class;

    public function definition(): array
    {
        return [
            'categoria_id' => Categoria::factory(),
            'nombre' => fake()->unique()->words(2, true),
            'precio_venta' => fake()->randomFloat(2, 8, 60),
            'imagen' => null,
            'activo' => true,
        ];
    }
}
