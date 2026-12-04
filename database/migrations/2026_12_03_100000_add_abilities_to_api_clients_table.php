<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permisos por endpoint del cliente API. NULL o vacío = sin permisos especiales: los endpoints
     * externos que no exigen permiso siguen funcionando igual que antes.
     */
    public function up(): void
    {
        if (! Schema::hasTable('api_clients') || Schema::hasColumn('api_clients', 'abilities')) {
            return;
        }

        Schema::table('api_clients', function (Blueprint $table) {
            $table->json('abilities')->nullable()->after('allowed_ips')->comment('Permisos por endpoint (ApiClientAbility)');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('api_clients') && Schema::hasColumn('api_clients', 'abilities')) {
            Schema::table('api_clients', function (Blueprint $table) {
                $table->dropColumn('abilities');
            });
        }
    }
};
