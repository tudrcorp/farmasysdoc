<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Despachos de telemedicina: lo que IntegraCorp entrega al paciente desde una sucursal visible y que
 * Farmadoc descuenta de su inventario. La referencia es única (una por orden de servicio de
 * IntegraCorp): repetir la misma petición nunca descuenta dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('external_branch_dispatches')) {
            return;
        }

        Schema::create('external_branch_dispatches', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 80)->unique('ebd_reference_unique');
            $table->foreignId('api_client_id')->nullable()->index('ebd_api_client_idx');
            $table->foreignId('branch_id')->index('ebd_branch_idx');
            $table->json('context')->nullable();
            $table->json('lines');
            $table->decimal('requested_total', 14, 3)->default(0);
            $table->decimal('dispatched_total', 14, 3)->default(0);
            $table->string('requested_by', 200)->nullable();
            $table->string('created_by', 200)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_branch_dispatches');
    }
};
