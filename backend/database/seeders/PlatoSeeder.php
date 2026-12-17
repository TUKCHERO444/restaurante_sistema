<?php

namespace Database\Seeders;

use App\Models\Categoria;
use App\Models\Plato;
use Illuminate\Database\Seeder;

/** Platos que se venden en el restaurante. */
class PlatoSeeder extends Seeder
{
    public function run(): void
    {
        $categorias = Categoria::pluck('id')->all();

        if ($categorias === []) {
            return;
        }

        $platos = [
            'Lomo saltado', 'Ceviche', 'Ají de gallina', 'Pollo a la brasa',
            'Arroz con pollo', 'Tallarines verdes', 'Pachamanca', 'Rocoto relleno',
            'Anticuchos', 'Papa a la huancaína', 'Causa limeña', 'Chicharrón',
            'Trucha frita', 'Seco de res', 'Carapulcra', 'Arroz chaufa',
            'Pollo broaster', 'Hamburguesa', 'Pizza familiar', 'Ensalada César',
            'Sopa criolla', 'Aguadito de pollo', 'Tallarín saltado', 'Pescado a lo macho',
        ];

        for ($i = 0; $i < 80; $i++) {
            $nombre = $platos[$i % count($platos)];

            if ($i >= count($platos)) {
                $nombre .= ' '.($i + 1);
            }

            Plato::create([
                'categoria_id' => $categorias[$i % count($categorias)],
                'nombre' => $nombre,
                'precio_venta' => fake()->randomFloat(2, 8, 60),
                'imagen' => null,
                'activo' => fake()->boolean(90),
            ]);
        }
    }
}
