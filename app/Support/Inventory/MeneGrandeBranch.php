<?php

namespace App\Support\Inventory;

use App\Models\Branch;

/**
 * Sucursal «MENE GRANDE - MAPFRE TDG». El id cambia entre entornos, así que se resuelve por nombre.
 */
final class MeneGrandeBranch
{
    public static function resolve(): ?Branch
    {
        return Branch::query()
            ->where('is_active', true)
            ->where('name', 'like', '%MENE GRANDE%')
            ->orderBy('id')
            ->first();
    }
}
