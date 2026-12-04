<?php

use App\Enums\ApiClientAbility;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sucursales que una clave del API puede ver en Inventario TDG y Pedido de Medicamentos.
     * NULL o vacío = ninguna. A las claves que ya usaban esos permisos se les asigna MENE GRANDE,
     * la única sucursal que veían hasta hoy, para que nada se corte al desplegar.
     */
    public function up(): void
    {
        if (! Schema::hasTable('api_clients')) {
            return;
        }

        if (! Schema::hasColumn('api_clients', 'allowed_branch_ids')) {
            Schema::table('api_clients', function (Blueprint $table) {
                $table->json('allowed_branch_ids')->nullable()->after('abilities')->comment('Sucursales visibles para Inventario TDG y Pedido de Medicamentos');
            });
        }

        $meneGrande = DB::table('branches')
            ->where('is_active', true)
            ->where('name', 'like', '%MENE GRANDE%')
            ->orderBy('id')
            ->value('id');

        if ($meneGrande === null) {
            return;
        }

        $abilities = [ApiClientAbility::MeneGrandeInventory->value, ApiClientAbility::MeneGrandeOrders->value];

        DB::table('api_clients')->whereNull('allowed_branch_ids')->whereNotNull('abilities')->orderBy('id')
            ->get(['id', 'abilities'])
            ->each(function (object $client) use ($abilities, $meneGrande): void {
                $granted = json_decode((string) $client->abilities, true);

                if (is_array($granted) && array_intersect($abilities, $granted) !== []) {
                    DB::table('api_clients')->where('id', $client->id)->update(['allowed_branch_ids' => json_encode([(int) $meneGrande])]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('api_clients') && Schema::hasColumn('api_clients', 'allowed_branch_ids')) {
            Schema::table('api_clients', function (Blueprint $table) {
                $table->dropColumn('allowed_branch_ids');
            });
        }
    }
};
