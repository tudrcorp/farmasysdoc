<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El N° de factura del proveedor deja de quedar ocupado por compras anuladas o canceladas.
 *
 * Antes: único (supplier_id, supplier_invoice_number) para todas las compras, así que una factura
 * anulada no se podía volver a cargar. Ahora: único (supplier_id, active_supplier_invoice_number),
 * columna generada que vale el N° de factura salvo en compras anuladas/canceladas (NULL, y los NULL
 * no chocan en un índice único). Dos compras vigentes con la misma factura siguen siendo imposibles.
 * Lista de estados: {@see \App\Models\Purchase::SUPPLIER_DOCUMENT_RELEASING_STATUSES}.
 */
return new class extends Migration
{
    private const OLD_INDEX = 'purchases_supplier_id_invoice_number_unique';

    private const NEW_INDEX = 'purchases_supplier_id_active_invoice_number_unique';

    private const EXPRESSION = "CASE WHEN status IN ('anulada', 'cancelado') THEN NULL ELSE supplier_invoice_number END";

    public function up(): void
    {
        if (! Schema::hasColumn('purchases', 'active_supplier_invoice_number')) {
            // SQLite (tests) no deja agregar columnas STORED con ALTER TABLE; ahí va VIRTUAL, que también se indexa.
            $sqlite = Schema::getConnection()->getDriverName() === 'sqlite';

            Schema::table('purchases', function (Blueprint $table) use ($sqlite): void {
                $column = $table->string('active_supplier_invoice_number')->nullable();

                if ($sqlite) {
                    $column->virtualAs(self::EXPRESSION);
                } else {
                    $column->storedAs(self::EXPRESSION)
                        ->after('supplier_invoice_number')
                        ->comment('N° de factura si la compra no está anulada/cancelada (para el índice único)');
                }
            });
        }

        if (! Schema::hasIndex('purchases', self::NEW_INDEX)) {
            Schema::table('purchases', function (Blueprint $table): void {
                $table->unique(['supplier_id', 'active_supplier_invoice_number'], self::NEW_INDEX);
            });
        }

        // El nuevo índice también empieza por supplier_id: la llave foránea del proveedor sigue cubierta.
        if (Schema::hasIndex('purchases', self::OLD_INDEX)) {
            Schema::table('purchases', function (Blueprint $table): void {
                $table->dropUnique(self::OLD_INDEX);
            });
        }
    }

    public function down(): void
    {
        // Volver atrás falla a propósito si ya hay una factura repetida (anulada + nueva): no se borra nada.
        if (! Schema::hasIndex('purchases', self::OLD_INDEX)) {
            Schema::table('purchases', function (Blueprint $table): void {
                $table->unique(['supplier_id', 'supplier_invoice_number'], self::OLD_INDEX);
            });
        }

        if (Schema::hasIndex('purchases', self::NEW_INDEX)) {
            Schema::table('purchases', function (Blueprint $table): void {
                $table->dropUnique(self::NEW_INDEX);
            });
        }

        if (Schema::hasColumn('purchases', 'active_supplier_invoice_number')) {
            Schema::table('purchases', function (Blueprint $table): void {
                $table->dropColumn('active_supplier_invoice_number');
            });
        }
    }
};
