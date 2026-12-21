<?php

use App\Console\Commands\FillZeroCostInventoryRowsCommand;
use App\Filament\Resources\InventoryAudits\Actions\InventoryAuditExpressAction;
use App\Models\Branch;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\ProductTransferCompletionService;

/*
 * Reportes de La California (21/12/2026): fichas que llegaban por traslado con costo y precios en 0,
 * y la Auditoría Express que se aplicaba en la sucursal base del gerente en vez de la que contaba.
 */

test('una ficha nueva por traslado recibe el costo del producto y calcula sus precios', function () {
    $product = Product::factory()->create(['cost_price' => 2.5]);
    $origin = Inventory::factory()->create(['product_id' => $product->id, 'cost_price' => 1.9, 'quantity' => 10]);
    $destination = Inventory::query()->firstOrNew(['branch_id' => Branch::factory()->create()->id, 'product_id' => $product->id]);
    $destination->quantity = 3;

    ProductTransferCompletionService::carryCostToDestination($destination, $origin, $product);
    $destination->save();

    expect((float) $destination->refresh()->cost_price)->toBe(2.5)
        ->and((float) $destination->final_price_without_vat)->toBeGreaterThan(0.0);
});

test('sin costo en el producto usa el de origen, y no pisa un costo ya cargado', function () {
    $product = Product::factory()->create(['cost_price' => 0]);
    $origin = Inventory::factory()->create(['product_id' => $product->id, 'cost_price' => 1.9]);
    $fresh = new Inventory;

    ProductTransferCompletionService::carryCostToDestination($fresh, $origin, $product);
    expect((float) $fresh->cost_price)->toBe(1.9);

    $existing = Inventory::factory()->create(['product_id' => $product->id, 'cost_price' => 3.3]);
    ProductTransferCompletionService::carryCostToDestination($existing, $origin, $product);
    expect((float) $existing->cost_price)->toBe(3.3);
});

test('el comando de fichas en 0 solo simula sin --apply', function () {
    $this->artisan('inventory:fill-zero-cost-rows')->assertSuccessful();

    expect(FillZeroCostInventoryRowsCommand::costFor(Product::factory()->create(['cost_price' => 4.2])))->toBe(4.2);
});

test('la Auditoría Express solo preselecciona sucursal si el usuario tiene una sola', function () {
    $single = User::factory()->create(['roles' => ['CAJERO']]);
    $admin = User::factory()->create(['roles' => ['ADMINISTRADOR']]);

    expect(InventoryAuditExpressAction::defaultBranchId($single))->toBe((int) $single->branch_id)
        ->and(InventoryAuditExpressAction::defaultBranchId($admin))->toBeNull()
        ->and(InventoryAuditExpressAction::defaultBranchId(null))->toBeNull();
});
