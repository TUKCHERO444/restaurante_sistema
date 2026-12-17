<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('categoria_id')->nullable()->constrained('categorias')->nullOnDelete();
            $table->string('nombre');
            $table->decimal('precio_venta', 10, 2);
            $table->string('imagen')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamp('creado_en')->nullable();
            $table->timestamp('actualizado_en')->nullable();
        });

        // Los productos vendibles existentes eran, en realidad, platos.
        if (Schema::hasTable('productos')) {
            DB::table('platos')->insertUsing(
                [
                    'id',
                    'categoria_id',
                    'nombre',
                    'precio_venta',
                    'imagen',
                    'activo',
                    'creado_en',
                    'actualizado_en',
                ],
                DB::table('productos')
                    ->where('vendible', true)
                    ->select([
                        'id',
                        'categoria_id',
                        'nombre',
                        'precio',
                        'imagen',
                        'activo',
                        'creado_en',
                        'actualizado_en',
                    ]),
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platos');
    }
};
