<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notas de entrega y de recibido de los traslados que surten pedidos de IntegraCorp (MENE GRANDE).
 *
 * Cada nota es una foto fija del momento en que se emitió (payload): no cambia aunque después cambien
 * productos o inventario. Una nota de entrega se anula si el traslado vuelve a «Pendiente» o se
 * cancela; `active_key` (null cuando está anulada) garantiza una sola vigente por traslado y tipo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_transfer_documents')) {
            return;
        }

        Schema::create('product_transfer_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_transfer_id')->index('ptd_transfer_idx');
            $table->unsignedBigInteger('order_id')->nullable()->index('ptd_order_idx');
            $table->string('type', 20)->comment('entrega | recibido');
            $table->unsignedInteger('sequence');
            $table->string('number', 20)->unique('ptd_number_unique');
            $table->string('status', 12)->default('vigente')->comment('vigente | anulado');
            $table->string('active_key', 60)->nullable()->unique('ptd_active_key_unique');
            $table->timestamp('issued_at');
            $table->string('issued_by')->nullable();
            $table->boolean('reconstructed')->default(false)->comment('Emitida después, con los datos que quedaban');
            $table->json('payload');
            $table->timestamp('voided_at')->nullable();
            $table->string('voided_by')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['type', 'sequence'], 'ptd_type_sequence_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_transfer_documents');
    }
};
