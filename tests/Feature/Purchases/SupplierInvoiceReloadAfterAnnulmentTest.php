<?php

use App\Enums\PurchaseStatus;
use App\Models\Purchase;
use App\Models\Supplier;
use Illuminate\Database\UniqueConstraintViolationException;

/*
 * Una factura de compra anulada o cancelada se puede volver a cargar (21/12/2026): el formulario
 * no la cuenta y el índice único de la base solo cubre las compras vigentes.
 */

function purchaseWithInvoice(Supplier $supplier, PurchaseStatus $status, string $invoice = '00-1925660', ?string $control = '00-CTRL-1'): Purchase
{
    return Purchase::factory()->create([
        'supplier_id' => $supplier->id,
        'status' => $status,
        'supplier_invoice_number' => $invoice,
        'supplier_control_number' => $control,
    ]);
}

test('dos compras vigentes del mismo proveedor no pueden compartir el N° de factura', function () {
    $supplier = Supplier::factory()->create();
    purchaseWithInvoice($supplier, PurchaseStatus::Received);

    expect(fn () => purchaseWithInvoice($supplier, PurchaseStatus::Draft))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('una factura anulada o cancelada se puede volver a cargar', function (PurchaseStatus $released) {
    $supplier = Supplier::factory()->create();
    $old = purchaseWithInvoice($supplier, PurchaseStatus::Received);
    $old->forceFill(['status' => $released])->save();

    $new = purchaseWithInvoice($supplier, PurchaseStatus::Received);

    expect($new->exists)->toBeTrue()
        ->and($old->refresh()->status)->toBe($released)
        ->and($old->supplier_invoice_number)->toBe('00-1925660')
        ->and(Purchase::query()->holdingSupplierDocument()->where('supplier_invoice_number', '00-1925660')->pluck('id')->all())->toBe([$new->id]);
})->with([
    'anulada' => PurchaseStatus::Annulled,
    'cancelada' => PurchaseStatus::Cancelled,
]);

test('la anulada no se puede reactivar mientras exista la factura recargada', function () {
    $supplier = Supplier::factory()->create();
    $old = purchaseWithInvoice($supplier, PurchaseStatus::Annulled);
    purchaseWithInvoice($supplier, PurchaseStatus::Received);

    expect(fn () => $old->forceFill(['status' => PurchaseStatus::Received])->save())
        ->toThrow(UniqueConstraintViolationException::class);
});

test('el mismo N° de factura de otro proveedor no choca', function () {
    purchaseWithInvoice(Supplier::factory()->create(), PurchaseStatus::Received);

    expect(purchaseWithInvoice(Supplier::factory()->create(), PurchaseStatus::Received)->exists)->toBeTrue();
});

test('al buscar por N° de factura se prefiere la compra vigente sobre la anulada', function () {
    $supplier = Supplier::factory()->create();
    purchaseWithInvoice($supplier, PurchaseStatus::Annulled);
    $current = purchaseWithInvoice($supplier, PurchaseStatus::Received);
    $laterAnnulled = purchaseWithInvoice(Supplier::factory()->create(), PurchaseStatus::Annulled);

    $found = Purchase::query()
        ->where('supplier_invoice_number', '00-1925660')
        ->holdingSupplierDocumentFirst()
        ->latest('id')
        ->first();

    expect($found->id)->toBe($current->id)
        ->and($laterAnnulled->id)->toBeGreaterThan($current->id);
});

test('el formulario de compras solo cuenta las compras vigentes para factura y control', function () {
    $form = (string) file_get_contents(app_path('Filament/Resources/Purchases/Schemas/PurchaseForm.php'));

    expect(substr_count($form, '->holdingSupplierDocument()'))->toBe(2)
        ->and($form)->toContain('Solo se puede repetir si esa compra está anulada o cancelada.');
});

test('la columna generada del índice usa los mismos estados que el modelo', function () {
    $migration = (string) file_get_contents(database_path('migrations/2026_12_21_100000_release_annulled_supplier_invoice_numbers_on_purchases_table.php'));
    $statuses = array_map(fn (PurchaseStatus $status): string => "'".$status->value."'", Purchase::SUPPLIER_DOCUMENT_RELEASING_STATUSES);

    expect($migration)->toContain('status IN ('.implode(', ', $statuses).')');
});
