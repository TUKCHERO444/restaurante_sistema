<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índice para la consulta más caliente del POS: buscar el pedido pendiente
 * de una mesa y listar los pendientes del mapa de mesas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->index(['mesa_id', 'estado'], 'pedidos_mesa_id_estado_index');
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropIndex('pedidos_mesa_id_estado_index');
        });
    }
};
