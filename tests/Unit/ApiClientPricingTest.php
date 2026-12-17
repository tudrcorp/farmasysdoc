<?php

use App\Models\ApiClient;
use App\Support\Inventory\ApiClientPricing;

/*
 * Precio del Inventario TDG para un cliente del API: costo + su % (+ IVA si aplica). 17/12/2026.
 */
test('precio = costo + % del cliente, con IVA solo si el producto lo lleva', function () {
    expect(ApiClientPricing::price(10.0, false, 25.0, 16.0))->toBe([
        'sale_price' => 12.5, 'sale_price_with_vat' => 12.5, 'price_source' => 'client_margin', 'profit_percentage' => 25.0,
    ])
        ->and(ApiClientPricing::price(10.0, true, 25.0, 16.0)['sale_price_with_vat'])->toBe(14.5)
        ->and(ApiClientPricing::price(1.4, false, 30.0, 16.0)['sale_price'])->toBe(1.82)
        ->and(ApiClientPricing::price(3.0, false, 0.0, 16.0)['sale_price'])->toBe(3.0);
});

test('sin % del cliente o sin costo no hay precio', function () {
    expect(ApiClientPricing::price(10.0, true, null, 16.0))->toMatchArray(['sale_price' => null, 'sale_price_with_vat' => null, 'price_source' => 'missing_margin'])
        ->and(ApiClientPricing::price(null, true, 25.0, 16.0))->toMatchArray(['sale_price' => null, 'price_source' => 'missing_cost'])
        ->and(ApiClientPricing::price(0.0, false, 25.0, 16.0)['price_source'])->toBe('missing_cost');
});

test('el % del cliente se lee solo si es válido', function () {
    expect(ApiClientPricing::percentage(new ApiClient(['profit_percentage' => '25.50'])))->toBe(25.5)
        ->and(ApiClientPricing::percentage(new ApiClient(['profit_percentage' => null])))->toBeNull()
        ->and(ApiClientPricing::percentage(new ApiClient(['profit_percentage' => -1])))->toBeNull()
        ->and(ApiClientPricing::percentage(null))->toBeNull();
});
