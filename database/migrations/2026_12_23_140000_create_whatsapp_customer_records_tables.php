<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expediente del cliente de la bandeja WhatsApp: pacientes, documentos (cédula, récipes, informes…)
 * y direcciones de entrega, para no volver a pedir lo que el cliente ya entregó.
 * Nada se borra: los documentos y direcciones se archivan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('whatsapp_customer_records')) {
            Schema::create('whatsapp_customer_records', function (Blueprint $table): void {
                $table->id();
                $table->string('full_name', 160)->nullable();
                $table->string('document_type', 2)->nullable();
                $table->string('document_number', 20)->nullable()->index();
                $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
                $table->json('alternate_phones')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('whatsapp_contacts', 'whatsapp_customer_record_id')) {
            Schema::table('whatsapp_contacts', function (Blueprint $table): void {
                $table->foreignId('whatsapp_customer_record_id')->nullable()->after('client_id')
                    ->constrained('whatsapp_customer_records')->nullOnDelete()
                    ->comment('Expediente que comparten los números de la misma persona');
            });
        }

        if (! Schema::hasTable('whatsapp_record_patients')) {
            Schema::create('whatsapp_record_patients', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('whatsapp_customer_record_id')->constrained('whatsapp_customer_records')->cascadeOnDelete();
                $table->string('full_name', 160);
                $table->string('relationship', 30)->default('titular');
                $table->string('document_type', 2)->nullable();
                $table->string('document_number', 20)->nullable();
                $table->date('birth_date')->nullable();
                $table->text('allergies')->nullable();
                $table->text('conditions')->nullable();
                $table->text('usual_treatment')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('archived_at')->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['whatsapp_customer_record_id', 'archived_at'], 'wa_record_patients_record_idx');
            });
        }

        if (! Schema::hasTable('whatsapp_record_documents')) {
            Schema::create('whatsapp_record_documents', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('whatsapp_customer_record_id')->constrained('whatsapp_customer_records')->cascadeOnDelete();
                $table->foreignId('whatsapp_record_patient_id')->nullable()->constrained('whatsapp_record_patients')->nullOnDelete();
                $table->string('type', 30);
                $table->string('title', 160)->nullable();
                $table->string('disk', 30)->default('local');
                $table->string('path', 255);
                $table->string('mime', 120)->nullable();
                $table->unsignedBigInteger('size')->nullable();
                $table->string('original_name', 160)->nullable();
                $table->foreignId('whatsapp_message_id')->nullable()->constrained('whatsapp_messages')->nullOnDelete();
                $table->foreignId('whatsapp_conversation_id')->nullable()->constrained('whatsapp_conversations')->nullOnDelete();
                $table->foreignId('prescription_reading_id')->nullable()->constrained('prescription_readings')->nullOnDelete();
                $table->date('issued_at')->nullable();
                $table->date('valid_until')->nullable();
                $table->string('doctor_name', 160)->nullable();
                $table->text('notes')->nullable();
                $table->string('source', 20)->default('chat')->comment('chat, sol2, asistente, manual');
                $table->foreignId('replaced_by_id')->nullable()->constrained('whatsapp_record_documents')->nullOnDelete();
                $table->timestamp('archived_at')->nullable();
                $table->string('archive_reason', 500)->nullable();
                $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('archived_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['whatsapp_customer_record_id', 'whatsapp_message_id'], 'wa_record_documents_message_unique');
                $table->index(['whatsapp_customer_record_id', 'type', 'archived_at'], 'wa_record_documents_type_idx');
            });
        }

        if (! Schema::hasTable('whatsapp_record_addresses')) {
            Schema::create('whatsapp_record_addresses', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('whatsapp_customer_record_id')->constrained('whatsapp_customer_records')->cascadeOnDelete();
                $table->string('label', 60)->nullable();
                $table->string('address', 500)->nullable();
                $table->string('reference', 255)->nullable();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->string('recipient_name', 160)->nullable();
                $table->string('recipient_phone', 30)->nullable();
                $table->string('address_key', 64)->comment('Huella de la dirección para no repetirla');
                $table->unsignedInteger('uses_count')->default(0);
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('archived_at')->nullable();
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['whatsapp_customer_record_id', 'address_key'], 'wa_record_addresses_key_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_record_addresses');
        Schema::dropIfExists('whatsapp_record_documents');
        Schema::dropIfExists('whatsapp_record_patients');

        if (Schema::hasColumn('whatsapp_contacts', 'whatsapp_customer_record_id')) {
            Schema::table('whatsapp_contacts', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('whatsapp_customer_record_id');
            });
        }

        Schema::dropIfExists('whatsapp_customer_records');
    }
};
