<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pago móvil que gestiona el asistente (MariamIA): datos que se le dieron al cliente (sucursal, monto exacto
 * en Bs y tasa), lo leído de la captura y el resultado de la conciliación con el BDV.
 * Columna propia (no dentro de `state`) para que las actualizaciones de estado de n8n no la pisen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_conversations', 'pago_movil')) {
                $table->json('pago_movil')->nullable()->after('payment_method_note');
            }
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table): void {
            if (Schema::hasColumn('whatsapp_conversations', 'pago_movil')) {
                $table->dropColumn('pago_movil');
            }
        });
    }
};
