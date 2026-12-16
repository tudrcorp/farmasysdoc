<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos de Medicamentos de IntegraCorp:
 * - `external_additions`: líneas que IntegraCorp agregó después de crear el pedido (desde Fallas de
 *   inventario), cada envío con su referencia única: repetir la petición nunca agrega dos veces.
 * - `manual_resolved_at` / `manual_resolved_by` / `manual_resolution_note`: un pedido solo con productos
 *   no catalogados no tiene traslado; el analista de Farmadoc lo marca como atendido y así se cierra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('orders', 'external_additions')) {
                $table->json('external_additions')->nullable()->after('manual_items');
            }

            if (! Schema::hasColumn('orders', 'manual_resolved_at')) {
                $table->timestamp('manual_resolved_at')->nullable()->after('external_additions');
                $table->string('manual_resolved_by', 200)->nullable()->after('manual_resolved_at');
                $table->string('manual_resolution_note', 1000)->nullable()->after('manual_resolved_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            foreach (['manual_resolution_note', 'manual_resolved_by', 'manual_resolved_at', 'external_additions'] as $column) {
                if (Schema::hasColumn('orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
