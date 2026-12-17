<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * % de ganancia del cliente del API: el Inventario TDG le muestra como precio el costo del producto
     * más este porcentaje (y el IVA si el producto lo lleva). NULL = sin configurar: no se envía precio.
     */
    public function up(): void
    {
        if (! Schema::hasTable('api_clients') || Schema::hasColumn('api_clients', 'profit_percentage')) {
            return;
        }

        Schema::table('api_clients', function (Blueprint $table) {
            $table->decimal('profit_percentage', 7, 2)->nullable()->after('allowed_branch_ids')->comment('% sobre el costo para el precio del Inventario TDG');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('api_clients') && Schema::hasColumn('api_clients', 'profit_percentage')) {
            Schema::table('api_clients', function (Blueprint $table) {
                $table->dropColumn('profit_percentage');
            });
        }
    }
};
