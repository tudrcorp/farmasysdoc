<?php

namespace App\Enums;

use App\Enums\Concerns\HasSpanishLabels;

/**
 * Permisos por endpoint de un cliente API externo. Un endpoint que exige un permiso solo responde
 * a los clientes que lo tienen marcado (middleware `api.ability`).
 */
enum ApiClientAbility: string
{
    use HasSpanishLabels;

    case MeneGrandeInventory = 'inventario-mene-grande';
    case MeneGrandeOrders = 'pedidos-mene-grande';

    public function label(): string
    {
        return match ($this) {
            self::MeneGrandeInventory => 'Inventario de MENE GRANDE - MAPFRE TDG (solo existencias)',
            self::MeneGrandeOrders => 'Pedidos de reposición para MENE GRANDE (catálogo, pedidos y aprobación de traslados)',
        };
    }
}
