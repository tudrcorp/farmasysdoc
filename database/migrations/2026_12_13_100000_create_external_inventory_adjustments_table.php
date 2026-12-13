<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ajustes de inventario solicitados por IntegraCorp (Ajustes de Inventario) sobre una sucursal visible.
 * Cada uno se aplica con el servicio normal de ajustes (InventoryAdjustmentApplyService) y queda en
 * «Ajustes de inventario»; aquí se guarda la referencia de IntegraCorp (única: repetir la petición nunca
 * ajusta dos veces) y el resultado por producto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('external_inventory_adjustments')) {
            return;
        }

        Schema::create('external_inventory_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 60)->unique('eia_reference_unique');
            $table->foreignId('api_client_id')->nullable()->index('eia_api_client_idx');
            $table->foreignId('branch_id')->index('eia_branch_idx');
            $table->string('reason', 60);
            $table->text('notes');
            $table->json('lines');
            $table->string('requested_by', 200);
            $table->string('created_by', 200)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_inventory_adjustments');
    }
};
