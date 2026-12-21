<?php

use App\Models\AccountsReceivable;
use App\Models\AccountsReceivableCollection;
use App\Models\Branch;
use App\Models\Sale;
use App\Models\User;
use App\Services\Finance\AccountsReceivableCollectionRegistrar;
use App\Support\Finance\AccountsReceivableStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/*
 * «Registrar cobro» en cuentas por cobrar (21/12/2026): abonos y cobro total con comprobante.
 */

beforeEach(function () {
    Cache::flush();
    Http::fake(['ve.dolarapi.com/*' => Http::response([['fecha' => now()->toDateString(), 'promedio' => 40.0]])]);

    $this->branch = Branch::factory()->create();
    $this->admin = User::factory()->create(['roles' => ['ADMINISTRADOR']]);
    $this->receivable = AccountsReceivable::query()->create([
        'sale_id' => Sale::factory()->create(['branch_id' => $this->branch->id])->id,
        'branch_id' => $this->branch->id,
        'status' => AccountsReceivableStatus::POR_COBRAR,
        'sale_number_snapshot' => 'V-QA-1',
        'client_name_snapshot' => 'Cliente QA',
        'issued_at' => now()->toDateString(),
        'sale_total_usd' => 50,
        'remaining_principal_usd' => 50,
    ]);
    $this->collect = fn (array $data) => app(AccountsReceivableCollectionRegistrar::class)->register($this->receivable, [
        'collected_at' => now()->toDateString(),
        'payment_method' => 'pago_movil',
        'currency' => 'USD',
        'proof_path' => 'accounts-receivables/collection-proofs/qa.pdf',
        ...$data,
    ], $this->admin);
});

test('un abono baja el saldo y la cuenta sigue por cobrar', function () {
    ($this->collect)(['amount' => 20, 'payment_reference' => 'R-1']);

    $this->receivable->refresh();

    expect($this->receivable->status)->toBe(AccountsReceivableStatus::POR_COBRAR)
        ->and((float) $this->receivable->remaining_principal_usd)->toBe(30.0)
        ->and((float) $this->receivable->paid_equivalent_usd)->toBe(20.0)
        ->and((float) $this->receivable->current_balance_ves)->toBe(1200.0)
        ->and(AccountsReceivableCollection::query()->count())->toBe(1);
});

test('el cobro del saldo completo deja la cuenta cobrada y ya no admite otro', function () {
    ($this->collect)(['amount' => 20, 'payment_reference' => 'R-1']);
    ($this->collect)(['amount' => 30, 'payment_reference' => 'R-2']);

    $this->receivable->refresh();

    expect($this->receivable->status)->toBe(AccountsReceivableStatus::COBRADO)
        ->and((float) $this->receivable->remaining_principal_usd)->toBe(0.0)
        ->and(AccountsReceivableCollectionRegistrar::mayCollect($this->admin, $this->receivable))->toBeFalse()
        ->and(fn () => ($this->collect)(['amount' => 1, 'payment_reference' => 'R-3']))->toThrow(ValidationException::class);
});

test('un cobro en Bs se convierte con la tasa BCV del día', function () {
    $collection = ($this->collect)(['currency' => 'VES', 'amount' => 400, 'payment_reference' => 'R-BS']);

    expect((float) $collection->amount_usd)->toBe(10.0)
        ->and((float) $collection->amount_ves)->toBe(400.0)
        ->and((float) $this->receivable->refresh()->remaining_principal_usd)->toBe(40.0);
});

test('rechaza montos mayores al saldo, referencias repetidas y cobros sin comprobante', function () {
    expect(fn () => ($this->collect)(['amount' => 60]))->toThrow(ValidationException::class);

    ($this->collect)(['amount' => 5, 'payment_reference' => 'R-1']);

    expect(fn () => ($this->collect)(['amount' => 5, 'payment_reference' => 'R-1']))->toThrow(ValidationException::class)
        ->and(fn () => ($this->collect)(['amount' => 5, 'proof_path' => null]))->toThrow(ValidationException::class)
        ->and(AccountsReceivableCollection::query()->count())->toBe(1);
});

test('solo administradores y gerentes de esa sucursal pueden cobrar', function () {
    $manager = User::factory()->create(['roles' => ['GERENCIA'], 'branch_id' => $this->branch->id]);
    $otherManager = User::factory()->create(['roles' => ['GERENCIA']]);
    $cashier = User::factory()->create(['roles' => ['CAJERO'], 'branch_id' => $this->branch->id]);

    expect(AccountsReceivableCollectionRegistrar::mayCollect($this->admin, $this->receivable))->toBeTrue()
        ->and(AccountsReceivableCollectionRegistrar::mayCollect($manager, $this->receivable))->toBeTrue()
        ->and(AccountsReceivableCollectionRegistrar::mayCollect($otherManager, $this->receivable))->toBeFalse()
        ->and(AccountsReceivableCollectionRegistrar::mayCollect($cashier, $this->receivable))->toBeFalse();
});
