<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedido_detalle_eventos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_detalle_id')
                ->constrained('pedido_detalles')->cascadeOnDelete();
            $table->string('estado_anterior', 20)->nullable();
            $table->string('estado_nuevo', 20);
            $table->foreignId('usuario_id')->nullable()
                ->constrained('usuarios')->nullOnDelete();
            $table->string('origen', 10)->default('sistema');
            $table->string('motivo', 255)->nullable();
            $table->timestamp('creado_en')->nullable();

            $table->index(['pedido_detalle_id', 'creado_en']);
            $table->index('creado_en');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_detalle_eventos');
    }
};
