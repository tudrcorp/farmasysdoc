<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de la bandeja WhatsApp: quién vio, tomó, rechazó, derivó o dejó pasar cada caso.
 * Solo se agrega (no se edita ni se borra).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('whatsapp_conversation_events')) {
            return;
        }

        Schema::create('whatsapp_conversation_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('whatsapp_conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete()
                ->comment('Analista que hizo la acción (null = sistema)');
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete()
                ->comment('Analista al que se derivó o asignó');
            $table->string('event', 40);
            $table->string('source', 20)->default('bandeja')->comment('modal, bandeja, sistema, sol2, asistente');
            $table->string('reason', 500)->nullable();
            $table->json('meta')->nullable();
            $table->string('dedupe_key', 120)->nullable()->unique();
            $table->timestamp('created_at', 3)->useCurrent();

            $table->index(['whatsapp_conversation_id', 'created_at'], 'wa_conv_events_conversation_idx');
            $table->index(['user_id', 'created_at'], 'wa_conv_events_user_idx');
            $table->index(['event', 'created_at'], 'wa_conv_events_event_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_conversation_events');
    }
};
