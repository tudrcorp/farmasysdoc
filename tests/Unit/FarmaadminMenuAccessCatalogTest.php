<?php

declare(strict_types=1);

use App\Filament\Resources\Rols\Schemas\RolForm;
use App\Support\Filament\FarmaadminMenuAccessCatalog;

/*
 * Permisos de menú por rol (22/12/2026): todos los grupos del catálogo se pueden asignar,
 * cada ruta se controla con su permiso más exacto y guardar un rol no borra permisos ocultos.
 */

it('la ficha del rol muestra un grupo por cada grupo del catálogo', function (): void {
    expect(array_values(RolForm::groupStatePaths()))->toBe(FarmaadminMenuAccessCatalog::groups())
        ->and(RolForm::groupStatePaths())->toHaveKey('menu_group_compras_y_cuentas_por_pagar')
        ->and(FarmaadminMenuAccessCatalog::optionsForGroup('Compras y Cuentas por pagar'))->toHaveKey('accounts_payable');
});

it('cada ruta se controla con el permiso más exacto', function (string $route, ?string $key): void {
    expect(FarmaadminMenuAccessCatalog::resolveMenuKeyByRouteName($route))->toBe($key);
})->with([
    'retenciones IVA no es Ventas' => ['filament.farmaadmin.resources.sales-vat-retentions.index', 'sales_vat_retentions'],
    'ventas' => ['filament.farmaadmin.resources.sales.index', 'sales'],
    'editar producto' => ['filament.farmaadmin.resources.products.edit', 'products_edit'],
    'listar productos' => ['filament.farmaadmin.resources.products.index', 'products'],
    'cuentas por pagar' => ['filament.farmaadmin.resources.accounts-payables.index', 'accounts_payable'],
    'datos fiscales' => ['filament.farmaadmin.pages.datos-fiscales-empresa', 'fiscal_company_settings'],
    'administración financiera' => ['filament.farmaadmin.pages.administracion-financiera', 'financial_settings'],
    'reporte financiero' => ['filament.farmaadmin.reporteria.pages.reporte-financiero', 'financial_report'],
    'estructura de costos Express' => ['filament.farmaadmin.resources.farma-express-cost-structures.index', 'farma_express_cost_structures'],
    'descuentos de clientes' => ['filament.farmaadmin.descuentos-clientes.resources.grupos.index', 'client_discounts'],
    'roles queda solo para administradores' => ['filament.farmaadmin.resources.rols.index', null],
]);

it('guardar un rol conserva los permisos que no se pueden marcar y quita los desmarcados', function (): void {
    $saved = RolForm::collapseGroupedPermissions(
        ['name' => 'CAJERO', 'menu_group_operaciones' => ['sales'], 'menu_group_compras_y_cuentas_por_pagar' => ['accounts_payable']],
        ['sales', 'purchases', 'roles', 'branch_sales_goals'],
    );

    expect($saved['allowed_menu_items'])->toEqualCanonicalizing(['sales', 'accounts_payable', 'roles', 'branch_sales_goals'])
        ->and($saved)->not->toHaveKey('menu_group_operaciones');
});
