<?php

namespace Database\Seeders;

use App\Models\Categoria;
use App\Models\Producto;
use Illuminate\Database\Seeder;

/** Productos genéricos de comida usados como insumos de inventario. */
class ProductoSeeder extends Seeder
{
    public function run(): void
    {
        $categorias = Categoria::pluck('id')->all();

        if ($categorias === []) {
            return;
        }

        $insumos = [
            'Arroz', 'Pollo entero', 'Carne de res', 'Pescado', 'Papa',
            'Cebolla', 'Tomate', 'Aceite', 'Leche', 'Queso',
            'Huevos', 'Harina', 'Azúcar', 'Sal', 'Pimienta',
            'Ají amarillo', 'Limón', 'Culantro', 'Fideos', 'Gaseosa',
            'Lechuga', 'Zanahoria', 'Ajo', 'Jengibre', 'Sillao',
            'Vinagre', 'Mayonesa', 'Kétchup', 'Mostaza', 'Pan',
            'Mantequilla', 'Crema de leche', 'Champiñones', 'Pimiento', 'Poroto',
            'Lenteja', 'Garbanzo', 'Maíz', 'Camote', 'Yuca',
        ];

        foreach ($insumos as $i => $nombre) {
            Producto::create([
                'categoria_id' => $categorias[$i % count($categorias)],
                'nombre' => $nombre,
                'codigo' => 'I-'.(1000 + $i),
                'codigo_barras' => null,
                'precio' => 0,
                'precio_promocional' => null,
                'costo' => fake()->randomFloat(2, 1, 20),
                'stock' => fake()->numberBetween(10, 200),
                'vendible' => false,
                'imagen' => null,
                'activo' => true,
                'recomendado_chef' => false,
                'nuevo' => false,
            ]);
        }
    }
}
