<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ENUM -> VARCHAR: evita ALTER ENUM frágiles y funciona igual en
        // MySQL y SQLite (tests). Los valores válidos se validan en el
        // servicio de dominio.
        Schema::table('pedido_detalles', function (Blueprint $table) {
            $table->string('estado', 20)->default('pendiente')->change();
        });

        Schema::table('pedido_detalles', function (Blueprint $table) {
            $table->timestamp('enviado_en')->nullable()->after('estado');
            $table->timestamp('inicio_en')->nullable()->after('enviado_en');
            $table->timestamp('preparado_en')->nullable()->after('inicio_en');
            $table->foreignId('preparado_por_id')->nullable()->after('preparado_en')
                ->constrained('usuarios')->nullOnDelete();
            $table->timestamp('servido_en')->nullable()->after('preparado_por_id');
            $table->foreignId('servido_por_id')->nullable()->after('servido_en')
                ->constrained('usuarios')->nullOnDelete();
            $table->unsignedTinyInteger('prioridad')->default(0)->after('servido_por_id');

            $table->index(['estado', 'creado_en']);
            $table->index(['pedido_id', 'estado']);
        });

        // Backfill: las líneas históricas entran a la cola con su fecha de creación.
        DB::table('pedido_detalles')
            ->whereNull('enviado_en')
            ->update([
                'enviado_en' => DB::raw('COALESCE(creado_en, actualizado_en, CURRENT_TIMESTAMP)'),
            ]);
    }

    public function down(): void
    {
        // La nueva semántica no cabe en el enum anterior: "preparado" pasa a
        // "servido" para no dejar valores inválidos.
        DB::table('pedido_detalles')
            ->where('estado', 'preparado')
            ->update(['estado' => 'servido']);

        Schema::table('pedido_detalles', function (Blueprint $table) {
            $table->dropIndex(['estado', 'creado_en']);
            $table->dropIndex(['pedido_id', 'estado']);
            $table->dropConstrainedForeignId('preparado_por_id');
            $table->dropConstrainedForeignId('servido_por_id');
            $table->dropColumn([
                'enviado_en',
                'inicio_en',
                'preparado_en',
                'servido_en',
                'prioridad',
            ]);
        });

        Schema::table('pedido_detalles', function (Blueprint $table) {
            $table->enum('estado', ['pendiente', 'en_cocina', 'servido'])
                ->default('pendiente')->change();
        });
    }
};
