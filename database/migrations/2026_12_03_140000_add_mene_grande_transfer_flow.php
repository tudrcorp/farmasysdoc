<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos de reposición de IntegraCorp para MENE GRANDE: el pedido se marca con su canal y el
 * traslado que lo surte queda ligado al pedido, con la revisión y la aprobación de IntegraCorp.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders') && ! Schema::hasColumn('orders', 'fulfillment_channel')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('fulfillment_channel', 40)->nullable()->after('status')->index('orders_fulfillment_channel_idx')
                    ->comment('Canal especial del pedido (traslado-mene-grande)');
            });
        }

        if (! Schema::hasTable('product_transfers')) {
            return;
        }

        Schema::table('product_transfers', function (Blueprint $table) {
            if (! Schema::hasColumn('product_transfers', 'order_id')) {
                $table->unsignedBigInteger('order_id')->nullable()->after('client_id')->index('product_transfers_order_id_idx')
                    ->comment('Pedido de IntegraCorp que surte este traslado');
            }
            if (! Schema::hasColumn('product_transfers', 'partner_review_status')) {
                $table->string('partner_review_status', 20)->nullable()->comment('diferencia: IntegraCorp reportó que no coincide');
                $table->text('partner_review_note')->nullable();
                $table->char('partner_review_fingerprint', 64)->nullable();
                $table->timestamp('partner_reviewed_at')->nullable();
                $table->string('partner_reviewed_by')->nullable();
                $table->timestamp('partner_approved_at')->nullable();
                $table->string('partner_approved_by')->nullable();
                $table->char('partner_approved_fingerprint', 64)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('product_transfers') && Schema::hasColumn('product_transfers', 'partner_review_status')) {
            Schema::table('product_transfers', function (Blueprint $table) {
                $table->dropIndex('product_transfers_order_id_idx');
                $table->dropColumn([
                    'order_id', 'partner_review_status', 'partner_review_note', 'partner_review_fingerprint',
                    'partner_reviewed_at', 'partner_reviewed_by', 'partner_approved_at', 'partner_approved_by',
                    'partner_approved_fingerprint',
                ]);
            });
        }

        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'fulfillment_channel')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropIndex('orders_fulfillment_channel_idx');
                $table->dropColumn('fulfillment_channel');
            });
        }
    }
};
