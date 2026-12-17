<?php

use App\Enums\ApiClientAbility;
use App\Models\ApiClient;
use App\Models\Branch;
use App\Models\Inventory;
use App\Models\Product;

/*
 * Inventario TDG: el precio que recibe el cliente del API es costo + su % de ganancia (+ IVA si
 * aplica), no el precio de caja. 17/12/2026.
 */
function tdgPricingClient(Branch $branch, ?float $percentage): string
{
    $token = 'tdg-pricing-'.uniqid();

    ApiClient::query()->create([
        'name' => 'IntegraCorp precios',
        'token_hash' => ApiClient::hashToken($token),
        'is_active' => true,
        'abilities' => [ApiClientAbility::MeneGrandeInventory->value],
        'allowed_branch_ids' => [$branch->id],
        'profit_percentage' => $percentage,
    ]);

    return $token;
}

test('el inventario TDG trae el precio del cliente: costo + % y no el precio de caja', function () {
    $branch = Branch::factory()->create();
    $product = Product::factory()->create(['applies_vat' => false, 'sale_price' => 99, 'direct_price' => 77, 'cost_price' => 10]);
    Inventory::factory()->create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 5, 'cost_price' => 10]);

    $response = $this->withToken(tdgPricingClient($branch, 25))
        ->getJson(route('api.external.inventory.mene-grande', ['branch_id' => $branch->id]))
        ->assertOk()
        ->assertJsonPath('pricing.mode', 'cost_plus_margin')
        ->assertJsonPath('pricing.profit_percentage', 25);

    $row = $response->json('data.0');

    expect($row['sale_price'])->toBe(12.5)
        ->and($row['sale_price_with_vat'])->toBe(12.5)
        ->and($row['price_source'])->toBe('client_margin')
        ->and($row['cost_price'])->toEqual(10);
});

test('sin % configurado en el cliente no envía precios', function () {
    $branch = Branch::factory()->create();
    $product = Product::factory()->create(['applies_vat' => false, 'sale_price' => 99, 'cost_price' => 10]);
    Inventory::factory()->create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 5, 'cost_price' => 10]);

    $row = $this->withToken(tdgPricingClient($branch, null))
        ->getJson(route('api.external.inventory.mene-grande', ['branch_id' => $branch->id]))
        ->assertOk()
        ->json('data.0');

    expect($row['sale_price'])->toBeNull()
        ->and($row['sale_price_with_vat'])->toBeNull()
        ->and($row['price_source'])->toBe('missing_margin');
});
