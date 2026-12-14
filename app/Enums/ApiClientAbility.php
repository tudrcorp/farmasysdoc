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
    case BranchTransfers = 'traslados-sucursales-tdg';
    case BranchDispatches = 'despachos-telemedicina';
    case Sol2Handoffs = 'derivaciones-sol2';
    case InventoryAdjustments = 'ajustes-inventario-tdg';
    case InventoryKardex = 'kardex-inventario-tdg';

    public function label(): string
    {
        return match ($this) {
            self::MeneGrandeInventory => 'Inventario TDG (existencias de las sucursales visibles)',
            self::MeneGrandeOrders => 'Pedido de Medicamentos (catálogo, pedidos y aprobación de traslados a las sucursales visibles)',
            self::BranchTransfers => 'Traslados entre sucursales visibles (solicitarlos; los aprueba Farmadoc con el flujo normal)',
            self::BranchDispatches => 'Despachos y fallas de telemedicina (descontar de las sucursales visibles lo que IntegraCorp entrega al paciente y registrar sus fallas de existencia)',
            self::InventoryAdjustments => 'Ajustes de inventario de las sucursales visibles (aumentar o disminuir existencias con motivo; se aplican al instante y quedan en Ajustes de inventario)',
            self::InventoryKardex => 'Kardex de inventario de las sucursales visibles (solo lectura: movimientos de un producto con su saldo, para la bitácora de IntegraCorp)',
            self::Sol2Handoffs => 'Derivaciones de Sol2 (Tu Dr. En Casa): recibir en la Bandeja de WhatsApp los casos de «Gestión de medicamentos», con sus documentos',
        };
    }
}
