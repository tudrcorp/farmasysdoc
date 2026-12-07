<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Traslados entre sucursales TDG solicitados desde IntegraCorp: número de IntegraCorp (llave de
     * idempotencia, único) y analista que lo pidió. Los aprueba Farmadoc con el flujo normal.
     */
    public function up(): void
    {
        if (! Schema::hasTable('product_transfers')) {
            return;
        }

        if (! Schema::hasColumn('product_transfers', 'external_reference')) {
            Schema::table('product_transfers', function (Blueprint $table) {
                $table->string('external_reference', 60)->nullable()->after('order_id')->comment('Número del traslado en IntegraCorp (TS-…)');
                $table->unique('external_reference', 'product_transfers_external_reference_unique');
            });
        }

        if (! Schema::hasColumn('product_transfers', 'external_requested_by')) {
            Schema::table('product_transfers', function (Blueprint $table) {
                $table->string('external_requested_by', 200)->nullable()->after('external_reference')->comment('Analista de IntegraCorp que lo solicitó');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('product_transfers')) {
            return;
        }

        if (Schema::hasColumn('product_transfers', 'external_requested_by')) {
            Schema::table('product_transfers', function (Blueprint $table) {
                $table->dropColumn('external_requested_by');
            });
        }

        if (Schema::hasColumn('product_transfers', 'external_reference')) {
            Schema::table('product_transfers', function (Blueprint $table) {
                $table->dropUnique('product_transfers_external_reference_unique');
                $table->dropColumn('external_reference');
            });
        }
    }
};
