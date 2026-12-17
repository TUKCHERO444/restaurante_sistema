<?php

namespace Database\Seeders;

use App\Models\Plato;
use App\Models\Producto;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Recetas: cada plato consume insumos de la tabla productos. */
class PlatoIngredienteSeeder extends Seeder
{
    public function run(): void
    {
        $platos = Plato::pluck('id')->all();
        $insumos = Producto::pluck('id')->all();

        if ($platos === [] || $insumos === []) {
            return;
        }

        $existentes = [];
        $creadas = 0;
        $intentos = 0;

        while ($creadas < 100 && $intentos < 1000) {
            $intentos++;
            $plato = $platos[array_rand($platos)];
            $insumo = $insumos[array_rand($insumos)];
            $clave = $plato.'-'.$insumo;

            if (isset($existentes[$clave])) {
                continue;
            }

            $existentes[$clave] = true;

            DB::table('plato_ingredientes')->insert([
                'plato_id' => $plato,
                'producto_id' => $insumo,
                'cantidad' => fake()->randomFloat(2, 0.1, 5),
                'creado_en' => now(),
                'actualizado_en' => now(),
            ]);

            $creadas++;
        }
    }
}
