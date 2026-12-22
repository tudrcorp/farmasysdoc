<?php

namespace App\Filament\Resources\Roles;

use App\Filament\Resources\Rols\RolResource;

/**
 * Acceso alterno (/roles) a la misma pantalla de roles. No se repite en el menú: «Roles»
 * aparece una sola vez, desde {@see RolResource}.
 */
class RoleResource extends RolResource
{
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }
}
