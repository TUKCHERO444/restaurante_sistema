<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedido_detalles', function (Blueprint $table) {
            $table->foreignId('plato_id')
                ->nullable()
                ->after('producto_id')
                ->constrained('platos')
                ->nullOnDelete();
        });

        DB::table('pedido_detalles')
            ->whereIn('producto_id', DB::table('platos')->select('id'))
            ->update(['plato_id' => DB::raw('producto_id')]);

        // Las l��neas nuevas referencian platos; producto_id queda solo para
        // compatibilidad de datos hist��ricos de insumos.
        Schema::table('pedido_detalles', function (Blueprint $table) {
            $table->unsignedBigInteger('producto_id')->nullable()->change();
        });

        DB::table('pedido_detalles')
            ->whereNotNull('plato_id')
            ->update(['producto_id' => null]);

        // Los platos ya viven en `platos`: se eliminan de `productos`.
        DB::table('productos')->where('vendible', true)->delete();
    }

    public function down(): void
    {
        Schema::table('pedido_detalles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plato_id');
        });
    }
};
