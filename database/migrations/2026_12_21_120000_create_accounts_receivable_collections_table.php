<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cobros de una cuenta por cobrar (abonos o cobro total), cada uno con su comprobante.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('accounts_receivable_collections')) {
            return;
        }

        Schema::create('accounts_receivable_collections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('accounts_receivable_id')->constrained('accounts_receivables')->restrictOnDelete();
            $table->date('collected_at');
            $table->string('payment_method', 40);
            $table->string('payment_reference', 255)->nullable();
            $table->string('currency', 3)->comment('USD o VES: moneda en que pagó el cliente');
            $table->decimal('amount_usd', 14, 2);
            $table->decimal('amount_ves', 18, 2)->nullable();
            $table->decimal('bcv_rate', 18, 6)->nullable()->comment('Tasa BCV del día usada para convertir');
            $table->decimal('remaining_after_usd', 14, 2)->comment('Saldo en USD que quedó después de este cobro');
            $table->string('proof_path', 512);
            $table->text('notes')->nullable();
            $table->string('created_by')->nullable();
            $table->timestamps();

            $table->index(['payment_method', 'payment_reference'], 'ar_collections_method_reference_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts_receivable_collections');
    }
};
