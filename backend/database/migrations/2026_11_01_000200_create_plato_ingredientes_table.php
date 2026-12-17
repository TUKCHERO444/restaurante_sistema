<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plato_ingredientes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plato_id')->constrained('platos')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->decimal('cantidad', 10, 2);
            $table->timestamp('creado_en')->nullable();
            $table->timestamp('actualizado_en')->nullable();
        });

        if (Schema::hasTable('producto_ingredientes')) {
            DB::table('plato_ingredientes')->insertUsing(
                ['plato_id', 'producto_id', 'cantidad', 'creado_en', 'actualizado_en'],
                DB::table('producto_ingredientes')
                    ->whereIn('producto_id', DB::table('platos')->select('id'))
                    ->select([
                        'producto_id',
                        'ingrediente_id',
                        'cantidad',
                        'creado_en',
                        'actualizado_en',
                    ]),
            );

            Schema::drop('producto_ingredientes');
        }
    }

    public function down(): void
    {
        Schema::create('producto_ingredientes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->foreignId('ingrediente_id')->constrained('productos')->cascadeOnDelete();
            $table->decimal('cantidad', 10, 2);
            $table->timestamp('creado_en')->nullable();
            $table->timestamp('actualizado_en')->nullable();
        });

        DB::table('producto_ingredientes')->insertUsing(
            ['producto_id', 'ingrediente_id', 'cantidad', 'creado_en', 'actualizado_en'],
            DB::table('plato_ingredientes')->select([
                'plato_id',
                'producto_id',
                'cantidad',
                'creado_en',
                'actualizado_en',
            ]),
        );

        Schema::dropIfExists('plato_ingredientes');
    }
};
