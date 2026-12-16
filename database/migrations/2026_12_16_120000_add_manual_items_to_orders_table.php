<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Productos no catalogados de un Pedido de Medicamentos de IntegraCorp: el analista los escribe a mano
 * (nombre, principio activo y/o código, con su cantidad) porque no existen en Farmadoc. Son solo
 * informativos: no entran al traslado ni a la huella de aprobación; el analista de Farmadoc los gestiona.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('orders', 'manual_items')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->json('manual_items')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('orders', 'manual_items')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('manual_items');
        });
    }
};
