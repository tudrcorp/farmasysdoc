<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fallas de existencia de telemedicina (IntegraCorp) en la misma tabla que las de caja.
 *
 * - Producto y usuario pasan a ser opcionales: un medicamento agregado a mano en la consulta no está en
 *   el catálogo, y la falla la registra el sistema, no un cajero.
 * - La referencia externa es única: IntegraCorp puede reenviar sin duplicar.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fallas_existencia')) {
            return;
        }

        Schema::table('fallas_existencia', function (Blueprint $table): void {
            $table->unsignedBigInteger('product_id')->nullable()->comment('Producto consultado (vacío si el medicamento no está en el catálogo)')->change();
            $table->unsignedBigInteger('user_id')->nullable()->comment('Usuario (cajero) que intentó agregar el producto; vacío si viene de IntegraCorp')->change();
        });

        Schema::table('fallas_existencia', function (Blueprint $table): void {
            if (! Schema::hasColumn('fallas_existencia', 'origin')) {
                $table->string('origin', 20)->default('CAJA')->after('id')->comment('CAJA o TELEMEDICINA (IntegraCorp)');
                $table->string('external_reference', 80)->nullable()->after('origin')->comment('Referencia de IntegraCorp (IC-FALLA-{id}); única');
                $table->unsignedBigInteger('api_client_id')->nullable()->after('external_reference')->comment('Cliente API que la envió');
                $table->string('reason', 40)->nullable()->after('quantity')->comment('Motivo informado por IntegraCorp');
                $table->string('stage', 20)->nullable()->after('reason')->comment('RECETA (al recetar) o ENTREGA (al entregar)');
                $table->decimal('requested_quantity', 15, 3)->nullable()->after('stage')->comment('Cantidad indicada por el médico o entregada');
                $table->boolean('is_covered')->nullable()->after('requested_quantity')->comment('Medicamento cubierto por el plan');
                $table->string('case_code', 60)->nullable()->after('is_covered');
                $table->string('patient_name', 200)->nullable()->after('case_code');
                $table->string('patient_identification', 40)->nullable()->after('patient_name');
                $table->string('doctor_name', 200)->nullable()->after('patient_identification');
                $table->string('service_order', 60)->nullable()->after('doctor_name')->comment('Orden de servicio de IntegraCorp');
                $table->string('reported_by', 200)->nullable()->after('service_order')->comment('Quien la registró en IntegraCorp');
                $table->timestamp('occurred_at')->nullable()->after('reported_by')->comment('Fecha de la falla en IntegraCorp');
                $table->string('review_status', 20)->nullable()->after('occurred_at')->comment('PENDIENTE o REVISADA en IntegraCorp');
                $table->timestamp('reviewed_at')->nullable()->after('review_status');
                $table->string('reviewed_by', 200)->nullable()->after('reviewed_at');
                $table->text('review_notes')->nullable()->after('reviewed_by');

                $table->unique('external_reference', 'fallas_existencia_external_reference_unique');
                $table->index(['origin', 'created_at'], 'fallas_existencia_origin_created_index');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('fallas_existencia') || ! Schema::hasColumn('fallas_existencia', 'origin')) {
            return;
        }

        Schema::table('fallas_existencia', function (Blueprint $table): void {
            $table->dropUnique('fallas_existencia_external_reference_unique');
            $table->dropIndex('fallas_existencia_origin_created_index');
            $table->dropColumn([
                'origin', 'external_reference', 'api_client_id', 'reason', 'stage', 'requested_quantity', 'is_covered',
                'case_code', 'patient_name', 'patient_identification', 'doctor_name', 'service_order', 'reported_by',
                'occurred_at', 'review_status', 'reviewed_at', 'reviewed_by', 'review_notes',
            ]);
        });
    }
};
