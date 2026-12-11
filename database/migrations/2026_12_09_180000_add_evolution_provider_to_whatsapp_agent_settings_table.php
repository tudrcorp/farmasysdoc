<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Evolution API como canal del asistente (MariamIA), al lado de Ultramsg.
 *
 * - whatsapp_agent_settings: proveedor elegido y credenciales de Evolution (la clave va cifrada).
 * - whatsapp_contacts.chat_jid: chat privado de WhatsApp (…@lid) cuando WhatsApp no entrega el número;
 *   las respuestas salen a ese chat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_agent_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_agent_settings', 'provider')) {
                $table->string('provider', 20)->default('ultramsg')->after('agent_name')
                    ->comment('Canal de WhatsApp del asistente: ultramsg | evolution');
            }

            if (! Schema::hasColumn('whatsapp_agent_settings', 'evolution_url')) {
                $table->string('evolution_url', 255)->nullable()->after('ultramsg_token');
            }

            if (! Schema::hasColumn('whatsapp_agent_settings', 'evolution_api_key')) {
                $table->text('evolution_api_key')->nullable()->after('evolution_url');
            }

            if (! Schema::hasColumn('whatsapp_agent_settings', 'evolution_instance')) {
                $table->string('evolution_instance', 60)->nullable()->after('evolution_api_key');
            }
        });

        Schema::table('whatsapp_contacts', function (Blueprint $table): void {
            if (! Schema::hasColumn('whatsapp_contacts', 'chat_jid')) {
                $table->string('chat_jid', 100)->nullable()->after('phone')
                    ->comment('Chat privado de WhatsApp (…@lid) cuando no se conoce el número');
            }
        });

        DB::table('whatsapp_agent_settings')
            ->where(fn ($query) => $query->whereNull('agent_name')->orWhere('agent_name', 'Isabella'))
            ->update(['agent_name' => 'MariamIA']);
    }

    public function down(): void
    {
        Schema::table('whatsapp_contacts', function (Blueprint $table): void {
            if (Schema::hasColumn('whatsapp_contacts', 'chat_jid')) {
                $table->dropColumn('chat_jid');
            }
        });

        Schema::table('whatsapp_agent_settings', function (Blueprint $table): void {
            foreach (['provider', 'evolution_url', 'evolution_api_key', 'evolution_instance'] as $column) {
                if (Schema::hasColumn('whatsapp_agent_settings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
