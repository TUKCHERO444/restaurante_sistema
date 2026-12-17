<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mesas', function (Blueprint $table) {
            $table->foreignId('mesa_principal_id')
                ->nullable()
                ->after('area_id')
                ->index()
                ->constrained('mesas')
                ->nullOnDelete();

            $table->timestamp('unida_en')->nullable()->after('estado');

            $table->foreignId('unida_por_id')
                ->nullable()
                ->after('unida_en')
                ->constrained('usuarios')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mesas', function (Blueprint $table) {
            $table->dropForeign(['unida_por_id']);
            $table->dropForeign(['mesa_principal_id']);
            $table->dropIndex(['mesa_principal_id']);
            $table->dropColumn(['mesa_principal_id', 'unida_en', 'unida_por_id']);
        });
    }
};
