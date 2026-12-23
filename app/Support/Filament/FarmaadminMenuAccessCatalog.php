<?php

namespace App\Support\Filament;

use App\Support\Sales\PosManualDiscount;

class FarmaadminMenuAccessCatalog
{
    /**
     * Catálogo central de ítems visibles del menú Farmaadmin.
     *
     * @return array<string, array{label: string, route_name_fragment: string, group: string}>
     */
    public static function items(): array
    {
        return [
            'dashboard' => ['label' => 'Inicio / Dashboard', 'route_name_fragment' => 'pages.dashboard', 'group' => 'General'],
            'orders' => ['label' => 'Ordenes', 'route_name_fragment' => 'resources.orders.', 'group' => 'Operaciones'],
            'order_services' => ['label' => 'Ordenes de servicio', 'route_name_fragment' => 'resources.order-services.', 'group' => 'Operaciones'],
            'sales' => ['label' => 'Ventas', 'route_name_fragment' => 'resources.sales.', 'group' => 'Operaciones'],
            'sales_void' => ['label' => 'Anular ventas', 'route_name_fragment' => '__permission_sales_void__', 'group' => 'Operaciones'],
            'partner_agreement_sales' => ['label' => 'Ventas por convenio', 'route_name_fragment' => 'resources.partner-agreement-sales.', 'group' => 'Operaciones'],
            PosManualDiscount::SALE_PERMISSION => ['label' => 'Descuento sobre el total (caja)', 'route_name_fragment' => '__permission_pos_sale_discount__', 'group' => 'Operaciones'],
            PosManualDiscount::LINE_PERMISSION => ['label' => 'Descuento por producto (caja)', 'route_name_fragment' => '__permission_pos_line_discount__', 'group' => 'Operaciones'],
            'physical_cash_box' => ['label' => 'Caja física (vueltos)', 'route_name_fragment' => 'pages.caja-fisica', 'group' => 'Operaciones'],
            'physical_cash_box_movements' => ['label' => 'Movimientos caja física', 'route_name_fragment' => 'resources.physical-cash-box-movements.', 'group' => 'Operaciones'],
            'physical_cash_box_close_reports' => ['label' => 'Reportes de cierre de caja', 'route_name_fragment' => 'resources.physical-cash-box-close-reports.', 'group' => 'Operaciones'],
            'fiscal_documents' => ['label' => 'Documentos fiscales', 'route_name_fragment' => 'resources.fiscal-documents.', 'group' => 'Operaciones'],
            'cachea_conciliations' => ['label' => 'Conciliaciones Cashea', 'route_name_fragment' => 'resources.conciliation-cacheas.', 'group' => 'Operaciones'],
            'bdv_pagomovil_conciliation' => ['label' => 'Conciliaciones BDV', 'route_name_fragment' => 'pages.conciliacion-pagomovil-bdv', 'group' => 'Operaciones'],
            'purchases' => ['label' => 'Compras', 'route_name_fragment' => 'resources.purchases.', 'group' => 'Compras y Cuentas por pagar'],
            'supplier_returns' => ['label' => 'Devoluciones a proveedor', 'route_name_fragment' => 'resources.supplier-returns.', 'group' => 'Compras y Cuentas por pagar'],
            'accounts_receivable' => ['label' => 'Cuentas por cobrar', 'route_name_fragment' => 'resources.accounts-receivables.', 'group' => 'Operaciones'],
            'accounts_payable' => ['label' => 'Cuentas por pagar', 'route_name_fragment' => 'resources.accounts-payables.', 'group' => 'Compras y Cuentas por pagar'],
            'purchase_histories' => ['label' => 'Histórico de compras', 'route_name_fragment' => 'resources.purchase-histories.', 'group' => 'Compras y Cuentas por pagar'],
            'purchase_ledgers' => ['label' => 'Libro de Compras', 'route_name_fragment' => 'resources.purchase-ledgers.', 'group' => 'Compras y Cuentas por pagar'],
            'purchase_books' => ['label' => 'Retenciones a proveedores', 'route_name_fragment' => 'resources.purchase-books.', 'group' => 'Compras y Cuentas por pagar'],
            'sales_book' => ['label' => 'Libro de Ventas', 'route_name_fragment' => 'pages.libro-de-ventas', 'group' => 'Ventas y Facturación'],
            'sales_book_close' => ['label' => 'Cerrar Libro de Ventas y leer reportes Z', 'route_name_fragment' => '__permission_sales_book_close__', 'group' => 'Ventas y Facturación'],
            'fiscal_x_reports' => ['label' => 'Reportes X', 'route_name_fragment' => 'resources.fiscal-x-reports.', 'group' => 'Ventas y Facturación'],
            'fiscal_z_reports' => ['label' => 'Reportes Z', 'route_name_fragment' => 'resources.fiscal-z-reports.', 'group' => 'Ventas y Facturación'],
            'sales_vat_retentions' => ['label' => 'Retenciones IVA (clientes)', 'route_name_fragment' => 'resources.sales-vat-retentions.', 'group' => 'Compras y Cuentas por pagar'],
            'medication_quotes' => ['label' => 'Cotizador de medicamentos', 'route_name_fragment' => 'resources.medication-quotes.', 'group' => 'Aliados Comerciales'],
            'deliveries' => ['label' => 'Entregas', 'route_name_fragment' => 'resources.deliveries.', 'group' => 'Operaciones'],
            'whatsapp_inbox' => ['label' => 'Bandeja WhatsApp (pedidos)', 'route_name_fragment' => 'resources.whatsapp-conversations.', 'group' => 'Operaciones'],
            'whatsapp_inbox_log' => ['label' => 'Bitácora de la bandeja WhatsApp', 'route_name_fragment' => 'resources.whatsapp-conversation-events.', 'group' => 'Operaciones'],
            'whatsapp_customer_records' => ['label' => 'Expedientes de clientes (Sol2 / Sol3)', 'route_name_fragment' => 'resources.whatsapp-customer-records.', 'group' => 'Operaciones'],
            'clients' => ['label' => 'Clientes', 'route_name_fragment' => 'resources.clients.', 'group' => 'Ventas y Facturación'],
            'client_discounts' => ['label' => 'Descuentos de clientes', 'route_name_fragment' => 'descuentos-clientes', 'group' => 'Operaciones'],
            'partner_companies' => ['label' => 'Compañias aliadas', 'route_name_fragment' => 'resources.partner-companies.', 'group' => 'Aliados Comerciales'],
            'partner_agreements' => ['label' => 'Convenios y renovaciones', 'route_name_fragment' => 'resources.partner-agreements.', 'group' => 'Aliados Comerciales'],
            'plans' => ['label' => 'Planes', 'route_name_fragment' => 'resources.plans.', 'group' => 'Aliados Comerciales'],
            'partner_plan_affiliates' => ['label' => 'Afiliados de convenios', 'route_name_fragment' => 'resources.partner-plan-affiliates.', 'group' => 'Aliados Comerciales'],
            'plan_services' => ['label' => 'Servicios de planes', 'route_name_fragment' => 'resources.plan-services.', 'group' => 'Aliados Comerciales'],
            'formularies' => ['label' => 'Catálogos de principios activos', 'route_name_fragment' => 'resources.formularies.', 'group' => 'Aliados Comerciales'],
            'formulary_categories' => ['label' => 'Categorías de catálogo', 'route_name_fragment' => 'resources.formulary-categories.', 'group' => 'Aliados Comerciales'],
            'products' => ['label' => 'Productos', 'route_name_fragment' => 'resources.products.', 'group' => 'Inventario'],
            'products_edit' => ['label' => 'Editar producto', 'route_name_fragment' => 'resources.products.edit', 'group' => 'Inventario'],
            'product_direct_price' => ['label' => 'Ver precio directo (productos)', 'route_name_fragment' => '__permission_product_direct_price__', 'group' => 'Inventario'],
            'inventory_branch_special_price' => ['label' => 'Asignar precio especial por sucursal', 'route_name_fragment' => '__permission_inventory_branch_special_price__', 'group' => 'Inventario'],
            'product_categories' => ['label' => 'Categorias de productos', 'route_name_fragment' => 'resources.product-categories.', 'group' => 'Inventario'],
            'inventories' => ['label' => 'Inventario', 'route_name_fragment' => 'resources.inventories.', 'group' => 'Inventario'],
            'inventory_movements' => ['label' => 'Movimientos de inventario', 'route_name_fragment' => 'resources.inventory-movements.', 'group' => 'Inventario'],
            'inventory_adjustments' => ['label' => 'Ajustes de inventario', 'route_name_fragment' => 'resources.inventory-adjustments.', 'group' => 'Inventario'],
            'inventory_audits' => ['label' => 'Auditoría de inventario', 'route_name_fragment' => 'resources.inventory-audits.', 'group' => 'Inventario'],
            'inventory_audit_updates' => ['label' => 'Productos actualizados (auditoría)', 'route_name_fragment' => 'resources.inventory-audit-updates.', 'group' => 'Inventario'],
            'inventory_stock_failures' => ['label' => 'Fallas de existencia', 'route_name_fragment' => 'resources.inventory-stock-failures.', 'group' => 'Inventario'],
            'fefo_pos_alert_logs' => ['label' => 'Alertas FEFO en caja', 'route_name_fragment' => 'resources.fefo-pos-alert-logs.', 'group' => 'Inventario'],
            'product_transfers' => ['label' => 'Traslados de productos', 'route_name_fragment' => 'resources.product-transfers.', 'group' => 'Inventario'],
            'product_transfer_sales' => ['label' => 'Traslados de venta', 'route_name_fragment' => 'resources.product-transfer-sales.', 'group' => 'Inventario'],
            'suppliers' => ['label' => 'Proveedores', 'route_name_fragment' => 'resources.suppliers.', 'group' => 'Compras y Cuentas por pagar'],
            'branches' => ['label' => 'Sucursales', 'route_name_fragment' => 'resources.branches.', 'group' => 'Configuración'],
            'pos_terminals' => ['label' => 'Puntos de venta', 'route_name_fragment' => 'resources.pos-terminals.', 'group' => 'Configuración'],
            'fiscal_printers' => ['label' => 'Máquinas fiscales', 'route_name_fragment' => 'resources.fiscal-printers.', 'group' => 'Configuración'],
            'roles' => ['label' => 'Roles', 'route_name_fragment' => 'resources.roles.', 'group' => 'Configuración'],
            'branch_sales_goals' => ['label' => 'Metas de ventas', 'route_name_fragment' => 'resources.branch-sales-goals.', 'group' => 'Configuración'],
            'users' => ['label' => 'Usuarios', 'route_name_fragment' => 'resources.users.', 'group' => 'Configuración'],
            'audit_logs' => ['label' => 'Auditoría y trazas', 'route_name_fragment' => 'resources.audit-logs.', 'group' => 'Configuración'],
            'otp_codes' => ['label' => 'Claves OTP', 'route_name_fragment' => 'resources.otp-codes.', 'group' => 'Configuración'],
            'otp_self_apply' => ['label' => 'Usar OTP automática (sin esperar autorización)', 'route_name_fragment' => '__permission_otp_self_apply__', 'group' => 'Configuración'],
            'bdv_conciliations' => ['label' => 'Conciliaciones BDV', 'route_name_fragment' => 'resources.conciliation-bdvs.', 'group' => 'Configuración'],
            'api_clients' => ['label' => 'Clientes API', 'route_name_fragment' => 'resources.api-clients.', 'group' => 'Configuración'],
            'fiscal_company_settings' => ['label' => 'Datos fiscales de la empresa', 'route_name_fragment' => 'pages.datos-fiscales-empresa', 'group' => 'Configuración'],
            'financial_settings' => ['label' => 'Administración financiera', 'route_name_fragment' => 'pages.administracion-financiera', 'group' => 'Configuración'],
            'whatsapp_agent_settings' => ['label' => 'Asistente WhatsApp (configuración)', 'route_name_fragment' => 'pages.asistente-whatsapp', 'group' => 'Configuración'],
            'petty_cash' => ['label' => 'Caja chica', 'route_name_fragment' => 'resources.petty-cash-funds.', 'group' => 'Configuración'],
            'cashier_shift_access' => ['label' => 'Acceso cajeros (turno)', 'route_name_fragment' => 'pages.acceso-cajeros-turno', 'group' => 'Configuración'],
            'farma_express_cost_structures' => ['label' => 'Estructura de costos Express', 'route_name_fragment' => 'resources.farma-express-cost-structures.', 'group' => 'Configuración'],
            'bdv_playground' => ['label' => 'BDV — APIs (pruebas)', 'route_name_fragment' => 'pages.bdv-conciliation-playground', 'group' => 'Configuración'],
            'hr_org_chart' => ['label' => 'Organigrama', 'route_name_fragment' => 'pages.organigrama', 'group' => 'Recursos Humanos'],
            'hr_employees' => ['label' => 'Empleados', 'route_name_fragment' => 'resources.hr.employees.', 'group' => 'Recursos Humanos'],
            'hr_employee_requests' => ['label' => 'Solicitudes de empleados', 'route_name_fragment' => 'resources.hr.employee-requests.', 'group' => 'Recursos Humanos'],
            'hr_recruitment_requests' => ['label' => 'Reclutamiento: solicitudes de personal', 'route_name_fragment' => 'reclutamiento.resources.solicitudes-personal', 'group' => 'Recursos Humanos'],
            'hr_recruitment_candidates' => ['label' => 'Reclutamiento: candidatos', 'route_name_fragment' => 'reclutamiento.resources.candidatos', 'group' => 'Recursos Humanos'],
            'hr_recruitment_selection' => ['label' => 'Reclutamiento: selección', 'route_name_fragment' => 'reclutamiento.resources.seleccion', 'group' => 'Recursos Humanos'],
            'hr_training_catalog' => ['label' => 'Capacitaciones: catálogo', 'route_name_fragment' => 'capacitaciones.resources.catalogo', 'group' => 'Recursos Humanos'],
            'hr_training_sessions' => ['label' => 'Capacitaciones: programación', 'route_name_fragment' => 'capacitaciones.resources.programacion', 'group' => 'Recursos Humanos'],
            'hr_training_records' => ['label' => 'Capacitaciones: asistencia y resultados', 'route_name_fragment' => 'capacitaciones.resources.asistencia', 'group' => 'Recursos Humanos'],
            'hr_exits' => ['label' => 'Egresos: registro de egresos', 'route_name_fragment' => 'egresos.resources.registro', 'group' => 'Recursos Humanos'],
            'hr_settlements' => ['label' => 'Egresos: liquidaciones', 'route_name_fragment' => 'egresos.resources.liquidaciones', 'group' => 'Recursos Humanos'],
            'hr_severance_parameters' => ['label' => 'Egresos: parámetros legales', 'route_name_fragment' => 'egresos.pages.parametros', 'group' => 'Recursos Humanos'],
            'hr_certificate_template' => ['label' => 'Plantilla de constancia', 'route_name_fragment' => 'pages.plantilla-constancia-trabajo', 'group' => 'Recursos Humanos'],
            'hr_payroll_concepts' => ['label' => 'Conceptos de Nómina', 'route_name_fragment' => 'resources.hr.payroll-concepts.', 'group' => 'Recursos Humanos'],
            'hr_loans' => ['label' => 'Préstamos', 'route_name_fragment' => 'resources.hr.loans.hr-loans.', 'group' => 'Recursos Humanos'],
            'hr_payroll' => ['label' => 'Nómina', 'route_name_fragment' => 'resources.hr.payroll-periods.', 'group' => 'Recursos Humanos'],
            'marketing_hub' => ['label' => 'Panel de marketing', 'route_name_fragment' => 'pages.marketing-hub-page', 'group' => 'Marketing'],
            'marketing_campaigns' => ['label' => 'Campañas de marketing', 'route_name_fragment' => 'resources.marketing.campaigns.marketing-campaigns.', 'group' => 'Marketing'],
            'marketing_broadcasts' => ['label' => 'Broadcasts de marketing', 'route_name_fragment' => 'resources.marketing.broadcasts.marketing-broadcasts.', 'group' => 'Marketing'],
            'marketing_contents' => ['label' => 'Contenidos de marketing', 'route_name_fragment' => 'resources.marketing.contents.marketing-contents.', 'group' => 'Marketing'],
            'marketing_coupons' => ['label' => 'Cupones de marketing', 'route_name_fragment' => 'resources.marketing.coupons.marketing-coupons.', 'group' => 'Marketing'],
            'marketing_segments' => ['label' => 'Segmentos de marketing', 'route_name_fragment' => 'resources.marketing.segments.marketing-segments.', 'group' => 'Marketing'],
            'marketing_utm_links' => ['label' => 'UTM links de marketing', 'route_name_fragment' => 'resources.marketing.utm-links.marketing-utm-links.', 'group' => 'Marketing'],
            'ai_agent' => ['label' => 'Agente IA', 'route_name_fragment' => 'pages.agente-ia', 'group' => 'Reportes'],
            'system_reports' => ['label' => 'Reportes del sistema', 'route_name_fragment' => 'pages.reportes-del-sistema', 'group' => 'Reportes'],
            'financial_report' => ['label' => 'Reporte financiero', 'route_name_fragment' => 'reporteria.pages.reporte-financiero', 'group' => 'Operaciones'],
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function groupedOptions(): array
    {
        $grouped = [];
        foreach (self::items() as $key => $item) {
            $grouped[$item['group']][$key] = $item['label'];
        }

        return $grouped;
    }

    /**
     * @return list<string>
     */
    public static function groups(): array
    {
        return array_keys(self::groupedOptions());
    }

    /**
     * @return array<string, string>
     */
    public static function optionsForGroup(string $group): array
    {
        return self::groupedOptions()[$group] ?? [];
    }

    /**
     * @return array<string, string>
     */
    public static function flatOptions(): array
    {
        $flat = [];

        foreach (self::items() as $key => $item) {
            $flat[$key] = $item['group'].' · '.$item['label'];
        }

        return $flat;
    }

    /**
     * @return list<string>
     */
    public static function allKeys(): array
    {
        return array_keys(self::items());
    }

    /**
     * Permiso que controla una ruta del panel. Gana la coincidencia más exacta: así
     * «sales-vat-retentions» no se confunde con «sales», ni «products.edit» con «products».
     */
    public static function resolveMenuKeyByRouteName(?string $routeName): ?string
    {
        if (! is_string($routeName) || $routeName === '') {
            return null;
        }

        if (str_contains($routeName, 'pages.farmaadmin-dashboard') || str_contains($routeName, 'pages.dashboard')) {
            return 'dashboard';
        }

        $bestKey = null;
        $bestScore = -1;

        foreach (self::items() as $key => $item) {
            $fragment = (string) $item['route_name_fragment'];

            if ($fragment === '' || str_starts_with($fragment, '__')) {
                continue;
            }

            // Coincidencia por segmentos completos del nombre de ruta (separados por punto).
            $baseFragment = rtrim($fragment, '.');

            if ($baseFragment === '' || preg_match('/(^|\.)'.preg_quote($baseFragment, '/').'(\.|$)/', $routeName) !== 1) {
                continue;
            }

            $score = strlen($baseFragment);

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestKey = $key;
            }
        }

        return $bestKey;
    }
}
