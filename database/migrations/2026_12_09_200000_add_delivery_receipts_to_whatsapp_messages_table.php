<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doble check de los mensajes salientes: cuándo llegó al teléfono del cliente y cuándo lo leyó.
 * Lo informa el proveedor de WhatsApp (Evolution: evento MESSAGES_UPDATE).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_messages', 'delivered_at')) {
                $table->timestamp('delivered_at')->nullable()->after('delivery_status')
                    ->comment('Llegó al teléfono del cliente (doble check gris)');
            }

            if (! Schema::hasColumn('whatsapp_messages', 'read_at')) {
                $table->timestamp('read_at')->nullable()->after('delivered_at')
                    ->comment('El cliente lo leyó o escuchó (doble check azul)');
            }
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table): void {
            foreach (['read_at', 'delivered_at'] as $column) {
                if (Schema::hasColumn('whatsapp_messages', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
