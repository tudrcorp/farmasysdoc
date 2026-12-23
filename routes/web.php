<?php

use App\Http\Controllers\AiAgentReportController;
use App\Http\Controllers\Dev\BdvConciliationTestController;
use App\Http\Controllers\Finance\AccountsPayableBulkPaymentReportPdfController;
use App\Http\Controllers\Finance\AccountsPayablePaymentReportPdfController;
use App\Http\Controllers\Finance\AccountsReceivableInvoicePdfController;
use App\Http\Controllers\Fiscal\SalesBookReportController;
use App\Http\Controllers\FiscalAgentDownloadController;
use App\Http\Controllers\FiscalPrintStatusController;
use App\Http\Controllers\FiscalReceiptController;
use App\Http\Controllers\Hr\EmployeePortalCertificateController;
use App\Http\Controllers\Hr\EmployeePortalEntryController;
use App\Http\Controllers\Hr\EmployeePortalLogoutController;
use App\Http\Controllers\Hr\EmployeePortalManifestController;
use App\Http\Controllers\Hr\EmployeePortalNotificationCountController;
use App\Http\Controllers\Hr\EmployeePortalPayrollReceiptController;
use App\Http\Controllers\Hr\EmployeePortalRequestAttachmentController;
use App\Http\Controllers\Hr\EmployeePortalTrainingCertificateController;
use App\Http\Controllers\Hr\SeveranceDocumentController;
use App\Http\Controllers\Hr\TrainingCertificateController;
use App\Http\Controllers\Inventory\InventoryAuditDetailedReportPdfController;
use App\Http\Controllers\NominatimProxyController;
use App\Http\Controllers\Partners\PartnerAgreementDocumentController;
use App\Http\Controllers\Partners\PartnerCompanyDocumentController;
use App\Http\Controllers\Partners\PartnerDeliveryNoteController;
use App\Http\Controllers\PettyCash\PettyCashApprovalController;
use App\Http\Controllers\ProductTransfers\ProductTransferDocumentPdfController;
use App\Http\Controllers\ProductTransfers\ProductTransferReportPdfController;
use App\Http\Controllers\ProductTransfers\ProductTransferSaleReportPdfController;
use App\Http\Controllers\Public\PartnerGuestOrderPdfController;
use App\Http\Controllers\PublicProductSearchController;
use App\Http\Controllers\Purchases\MedicationQuotePdfController;
use App\Http\Controllers\Purchases\PurchaseAnnulmentApprovalController;
use App\Http\Controllers\Purchases\PurchaseBookRetentionVoucherPdfController;
use App\Http\Controllers\Purchases\PurchaseBookSeniatRetentionTxtController;
use App\Http\Controllers\Purchases\PurchaseDocumentPdfController;
use App\Http\Controllers\Purchases\PurchaseLedgerBookReportController;
use App\Http\Controllers\Purchases\SupplierDossierPdfController;
use App\Http\Controllers\Purchases\SupplierReturnAttachmentController;
use App\Http\Controllers\Recruitment\RecruitmentCvController;
use App\Http\Controllers\Reports\FinancialReportDownloadController;
use App\Http\Controllers\Reports\SystemReportsDownloadController;
use App\Http\Controllers\Sales\CashRegisterClosePdfController;
use App\Http\Controllers\Sales\PhysicalCashBoxClosePhotoController;
use App\Http\Controllers\Shop\ShopCatalogMediaController;
use App\Http\Controllers\Shop\ShopGoogleAuthController;
use App\Http\Controllers\Shop\ShopLogoutController;
use App\Http\Controllers\Shop\ShopManifestController;
use App\Http\Controllers\StorefrontCheckoutController;
use App\Http\Controllers\StorefrontHomeController;
use App\Http\Controllers\WhatsappAgent\WhatsappMessageMediaController;
use App\Http\Controllers\WhatsappAgent\WhatsappRecordDocumentController;
use App\Http\Middleware\EnsureSystemReportsAccess;
use App\Livewire\EmployeePortal\AbsenceRequestForm;
use App\Livewire\EmployeePortal\Account;
use App\Livewire\EmployeePortal\CertificateRequestForm;
use App\Livewire\EmployeePortal\FileEnrollment;
use App\Livewire\EmployeePortal\Home;
use App\Livewire\EmployeePortal\Login;
use App\Livewire\EmployeePortal\Profile;
use App\Livewire\EmployeePortal\Receipts;
use App\Livewire\EmployeePortal\Requests;
use App\Livewire\EmployeePortal\Trainings;
use App\Livewire\Public\PartnerGuestOrder;
use App\Livewire\Shop\Account as ShopAccount;
use App\Livewire\Shop\Auth\Login as ShopLogin;
use App\Livewire\Shop\Auth\Register as ShopRegister;
use App\Livewire\Shop\Auth\RegisterPassword as ShopRegisterPassword;
use App\Livewire\Shop\Auth\RegisterSuccess as ShopRegisterSuccess;
use App\Livewire\Shop\Auth\Welcome as ShopWelcome;
use App\Livewire\Shop\Cart as ShopCart;
use App\Livewire\Shop\Categories as ShopCategories;
use App\Livewire\Shop\Category as ShopCategory;
use App\Livewire\Shop\Checkout as ShopCheckout;
use App\Livewire\Shop\Home as ShopHome;
use App\Livewire\Shop\OrderConfirmation as ShopOrderConfirmation;
use App\Livewire\Shop\Product as ShopProduct;
use App\Livewire\Shop\Search as ShopSearch;
use App\Livewire\Storefront\Pay as StorefrontPay;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

Route::get('/', StorefrontHomeController::class)->name('home');

Route::prefix('portal')->name('employee-portal.')->group(function (): void {
    Route::get('ingresar/{employee}', EmployeePortalEntryController::class)->name('enter');
    Route::get('manifest.webmanifest', EmployeePortalManifestController::class)->name('manifest');

    Route::middleware('employee.portal.guest')->group(function (): void {
        Route::livewire('entrar', Login::class)->name('login');
    });

    Route::middleware('employee.portal')->group(function (): void {
        Route::get('salir', EmployeePortalLogoutController::class)->name('logout');
        Route::livewire('/', Home::class)->name('home');
        Route::livewire('perfil', Profile::class)->name('profile');
        Route::livewire('expediente', FileEnrollment::class)->name('file');
        Route::livewire('cuenta', Account::class)->name('account');
        Route::livewire('recibos', Receipts::class)->name('receipts');
        Route::get('recibos/{receipt}/descargar', EmployeePortalPayrollReceiptController::class)->name('receipts.download');
        Route::livewire('solicitudes', Requests::class)->name('requests');
        Route::livewire('solicitudes/nueva/constancia', CertificateRequestForm::class)->name('requests.certificate');
        Route::livewire('solicitudes/nueva/{tipo}', AbsenceRequestForm::class)
            ->whereIn('tipo', ['vacaciones', 'permiso', 'reposo'])
            ->name('requests.absence');
        Route::get('solicitudes/{employeeRequest}/constancia', EmployeePortalCertificateController::class)->name('requests.certificate.download');
        Route::get('solicitudes/adjuntos/{attachment}', EmployeePortalRequestAttachmentController::class)->name('requests.attachment');
        Route::livewire('capacitaciones', Trainings::class)->name('trainings');
        Route::get('capacitaciones/{enrollment}/certificado', EmployeePortalTrainingCertificateController::class)->name('trainings.certificate');
        Route::get('notificaciones/contador', EmployeePortalNotificationCountController::class)->name('notifications.count');
    });
});
Route::prefix('app')->name('shop.')->group(function (): void {
    Route::get('manifest.webmanifest', ShopManifestController::class)->name('manifest');
    Route::get('media/{directory}/{filename}', ShopCatalogMediaController::class)
        ->whereIn('directory', ['products', 'product-categories'])
        ->name('catalog-media');
    Route::view('offline', 'shop.offline')->name('offline');

    Route::middleware('shop.guest')->group(function (): void {
        Route::livewire('bienvenida', ShopWelcome::class)->name('welcome');
        Route::livewire('registro', ShopRegister::class)->name('register');
        Route::livewire('registro/clave', ShopRegisterPassword::class)->name('register.password');
        Route::livewire('entrar', ShopLogin::class)->name('login');
        Route::get('auth/google', [ShopGoogleAuthController::class, 'redirect'])->name('google.redirect');
        Route::get('auth/google/callback', [ShopGoogleAuthController::class, 'callback'])->name('google.callback');
    });

    Route::livewire('/', ShopHome::class)->name('home');

    Route::middleware('shop.auth')->group(function (): void {
        Route::livewire('registro/listo', ShopRegisterSuccess::class)->name('register.success');
        Route::post('salir', ShopLogoutController::class)->name('logout');
        Route::livewire('buscar', ShopSearch::class)->name('search');
        Route::livewire('categorias', ShopCategories::class)->name('categories');
        Route::livewire('categoria/{category}', ShopCategory::class)->name('category');
        Route::livewire('producto/{product}', ShopProduct::class)->whereNumber('product')->name('product');
        Route::livewire('carrito', ShopCart::class)->name('cart');
        Route::livewire('checkout', ShopCheckout::class)->name('checkout');
        Route::livewire('pedido/{order}', ShopOrderConfirmation::class)->name('order');
        Route::livewire('cuenta', ShopAccount::class)->name('account');
    });
});

Route::view('/docs/api', 'public.api-docs')->name('public.api-docs');
Route::livewire('/pedido-aliado', PartnerGuestOrder::class)->name('public.partner-order');
Route::get('/pedido-aliado/{order}/pdf', PartnerGuestOrderPdfController::class)
    ->middleware('signed')
    ->name('public.partner-order.pdf');
Route::get('/buscar-productos', PublicProductSearchController::class)->name('public.products.search');
Route::post('/realizar-pago', StorefrontCheckoutController::class)->name('storefront.checkout');
Route::livewire('/pagar', StorefrontPay::class)->name('storefront.pay');
Route::get('/sitemap.xml', function () {
    $urls = [
        route('home'),
        route('public.api-docs'),
    ];

    $lastModified = now()->toAtomString();

    $xml = view('public.sitemap', [
        'urls' => $urls,
        'lastModified' => $lastModified,
    ])->render();

    return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
})->name('sitemap');

Route::middleware(['auth'])->group(function (): void {
    Route::get('caja-fisica/{box}/fotos-cierre/{kind}', PhysicalCashBoxClosePhotoController::class)
        ->whereIn('kind', ['usd', 'pos'])
        ->name('physical-cash-box.close-photo');
    Route::get('reclutamiento/candidatos/{candidate}/cv', [RecruitmentCvController::class, 'candidate'])
        ->name('recruitment.candidate-cv');
    Route::get('rrhh/empleados/{employee}/cv', [RecruitmentCvController::class, 'employee'])
        ->name('recruitment.employee-cv');
    Route::get('aliados/documentos/{document}', PartnerCompanyDocumentController::class)
        ->name('partner-companies.document');
    Route::get('aliados/convenios/{agreement}/contrato', PartnerAgreementDocumentController::class)
        ->name('partner-agreements.document');
    Route::get('compras/devoluciones/adjuntos/{attachment}', SupplierReturnAttachmentController::class)
        ->name('supplier-returns.attachment');
    Route::get('capacitaciones/inscripciones/{enrollment}/certificado', TrainingCertificateController::class)
        ->name('training.certificate');
    Route::get('egresos/liquidaciones/{settlement}/pdf', [SeveranceDocumentController::class, 'settlement'])
        ->name('severance.settlement-pdf');
    Route::get('egresos/{exit}/soporte', [SeveranceDocumentController::class, 'exitDocument'])
        ->name('severance.exit-document');
    Route::get('agente-ia/reportes/{report}/{format}', AiAgentReportController::class)
        ->whereIn('format', ['xlsx', 'pdf'])
        ->name('ai-agent.report');
    Route::get('whatsapp/mensajes/{message}/archivo', WhatsappMessageMediaController::class)
        ->name('whatsapp-agent.message-media');
    Route::get('whatsapp/expedientes/documentos/{document}', WhatsappRecordDocumentController::class)
        ->middleware('signed')
        ->name('whatsapp-agent.record-document');
});

Route::middleware(['auth'])->prefix('geo')->name('geo.')->group(function (): void {
    Route::get('nominatim/search', [NominatimProxyController::class, 'search'])->name('nominatim.search');
    Route::get('nominatim/reverse', [NominatimProxyController::class, 'reverse'])->name('nominatim.reverse');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');

    Route::get('sales/{sale}/fiscal-receipt', [FiscalReceiptController::class, 'show'])
        ->name('sales.fiscal-receipt');

    Route::get('sales/{sale}/fiscal-receipt/print', [FiscalReceiptController::class, 'print'])
        ->name('sales.fiscal-receipt.print');

    Route::get('sales/{sale}/fiscal-receipt/whatsapp-image.jpg', [FiscalReceiptController::class, 'fiscalReceiptWhatsappImage'])
        ->name('sales.fiscal-receipt.whatsapp-image');

    Route::get('sales/{sale}/credit-note', [FiscalReceiptController::class, 'showCreditNote'])
        ->name('sales.credit-note');

    Route::get('sales/{sale}/credit-note/print', [FiscalReceiptController::class, 'printCreditNote'])
        ->name('sales.credit-note.print');

    Route::get('sales/{sale}/credit-note/whatsapp-image.jpg', [FiscalReceiptController::class, 'creditNoteWhatsappImage'])
        ->name('sales.credit-note.whatsapp-image');

    Route::get('fiscal-agent/download', FiscalAgentDownloadController::class)
        ->name('fiscal-agent.download');

    Route::get('sales/{sale}/fiscal-print', [FiscalPrintStatusController::class, 'show'])
        ->name('sales.fiscal-print.show');

    Route::get('sales/{sale}/fiscal-print/status', [FiscalPrintStatusController::class, 'status'])
        ->name('sales.fiscal-print.status');

    Route::post('sales/{sale}/fiscal-print/retry', [FiscalPrintStatusController::class, 'retry'])
        ->name('sales.fiscal-print.retry');

    Route::get('sales/{sale}/delivery-note/print', [FiscalReceiptController::class, 'printDeliveryNote'])
        ->name('sales.delivery-note.print');

    Route::get('partner-agreement-sales/{partnerAgreementSale}/delivery-note', PartnerDeliveryNoteController::class)
        ->name('partner-agreement-sales.delivery-note');

    Route::get('sales/cash-close-pdf', CashRegisterClosePdfController::class)
        ->middleware('signed')
        ->name('sales.cash-close-pdf');

    Route::get('inventory-audits/detailed-report-pdf', InventoryAuditDetailedReportPdfController::class)
        ->middleware('signed')
        ->name('inventory-audits.detailed-report-pdf');

    Route::get('product-transfers/report-pdf', ProductTransferReportPdfController::class)
        ->middleware('signed')
        ->name('product-transfers.report-pdf');

    Route::get('product-transfer-documents/{document}/pdf', ProductTransferDocumentPdfController::class)
        ->whereNumber('document')
        ->name('product-transfer-documents.pdf');

    Route::get('product-transfer-sales/report-pdf', ProductTransferSaleReportPdfController::class)
        ->middleware('signed')
        ->name('product-transfer-sales.report-pdf');

    Route::get('purchases/{purchase}/document-pdf', PurchaseDocumentPdfController::class)
        ->name('purchases.document-pdf');

    Route::get('purchase-books/retention-voucher-pdf', PurchaseBookRetentionVoucherPdfController::class)
        ->middleware('signed')
        ->name('purchase-books.retention-voucher-pdf');

    Route::get('medication-quotes/{medicationQuote}/pdf', MedicationQuotePdfController::class)
        ->middleware('signed')
        ->name('medication-quotes.pdf');

    Route::get('purchase-books/seniat-retention-txt', PurchaseBookSeniatRetentionTxtController::class)
        ->middleware('signed')
        ->name('purchase-books.seniat-retention-txt');

    Route::get('purchase-ledgers/book-report', PurchaseLedgerBookReportController::class)
        ->middleware('signed')
        ->name('purchase-ledgers.book-report');

    Route::get('sales-books/report', SalesBookReportController::class)
        ->middleware('signed')
        ->name('sales-books.report');

    Route::get('accounts-payables/{accountsPayable}/payment-report-pdf', AccountsPayablePaymentReportPdfController::class)
        ->middleware('signed')
        ->name('accounts-payables.payment-report-pdf');

    Route::get('accounts-receivables/{accountsReceivable}/invoice-pdf', AccountsReceivableInvoicePdfController::class)
        ->middleware('signed')
        ->name('accounts-receivables.invoice-pdf');

    Route::get('accounts-payables/bulk-payment-report-pdf', AccountsPayableBulkPaymentReportPdfController::class)
        ->middleware('signed')
        ->name('accounts-payables.bulk-payment-report-pdf');

    Route::get('suppliers/{supplier}/dossier-pdf', SupplierDossierPdfController::class)
        ->middleware('signed')
        ->name('suppliers.dossier-pdf');

    Route::get('purchases/{purchase}/annulment-approve', [PurchaseAnnulmentApprovalController::class, 'show'])
        ->middleware('signed')
        ->name('purchases.annulment.show');

    Route::post('purchases/{purchase}/annulment-confirm', [PurchaseAnnulmentApprovalController::class, 'confirm'])
        ->middleware('signed')
        ->name('purchases.annulment.confirm');

    Route::get('purchases/{purchase}/annulment-complete', [PurchaseAnnulmentApprovalController::class, 'complete'])
        ->name('purchases.annulment.complete');

    Route::get('caja-chica/{fund}/aprobar', [PettyCashApprovalController::class, 'show'])
        ->middleware('signed')
        ->name('petty-cash.approval.show');

    Route::post('caja-chica/{fund}/aprobar', [PettyCashApprovalController::class, 'approve'])
        ->middleware('signed')
        ->name('petty-cash.approval.approve');

    Route::post('caja-chica/{fund}/rechazar', [PettyCashApprovalController::class, 'reject'])
        ->middleware('signed')
        ->name('petty-cash.approval.reject');

    Route::get('caja-chica/{fund}/listo', [PettyCashApprovalController::class, 'complete'])
        ->name('petty-cash.approval.complete');

    Route::middleware([EnsureSystemReportsAccess::class])
        ->prefix('system-reports')
        ->name('system-reports.')
        ->group(function (): void {
            Route::get('download/{slug}', [SystemReportsDownloadController::class, 'download'])->name('download');
        });

    Route::get('reporte-financiero/descargar', FinancialReportDownloadController::class)
        ->middleware('signed')
        ->name('reports.financial.download');
});

Route::get('/pp', function () {
    /**
     * POST /api/external/service-orders
     * Body: partner_company (code), paciente, diagnosis, items[name+indicacion]
     */
    $baseUrl = 'https://farmasysdoc.test';
    $token = 'fd_ba51587cdaee4df907ef3a5441206484b5573378ee0f6fbdb7f98256e2c0f52f';

    $payload = [
        'partner_company' => 'ALDO-2026-001',
        'status' => 'en-proceso',
        'priority' => 'media',
        'service_type' => 'consulta',
        'external_reference' => 'EXT-REF-001',
        'patient_name' => 'Maria Gomez',
        'patient_document' => '1234567890',
        'patient_phone' => '3001234567',
        'patient_email' => 'maria@example.com',
        'diagnosis' => 'Control',
        'items' => [
            [
                'name' => 'Paracetamol 500 mg',
                'indicacion' => '1 tableta cada 10 horas',
            ],
            [
                'name' => 'Ibuprofeno 400 mg',
                'indicacion' => '2 tabletas cada 8 horas',
            ],
        ],
    ];

    $url = rtrim($baseUrl, '/').'/api/external/service-orders';
    // dd($url);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Bearer '.$token,
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
    ]);

    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    echo 'HTTP '.$status.PHP_EOL;
    echo $body.PHP_EOL;
})->name('pp');

Route::get('/dev/test-external-branches', function () {
    if (! app()->environment('local')) {
        abort(404);
    }

    /**
     * GET /api/external/branches?partner_company=...
     * Query opcional: ?token=fd_... (si no, edita $token abajo).
     */
    $baseUrl = rtrim((string) config('app.url'), '/');
    $token = request()->query('token', 'fd_ba51587cdaee4df907ef3a5441206484b5573378ee0f6fbdb7f98256e2c0f52f');
    $partnerCompany = request()->query('partner_company', 'ALDO-2026-001');

    $response = Http::withToken($token)
        ->acceptJson()
        ->get($baseUrl.'/api/external/branches', [
            'partner_company' => $partnerCompany,
        ]);

    return response()->json([
        'http_status' => $response->status(),
        'successful' => $response->successful(),
        'body' => $response->json() ?? $response->body(),
    ], $response->status());
})->name('dev.test-external-branches');

Route::middleware('local')->prefix('dev/bdv-conciliation')->group(function (): void {
    Route::get('/', [BdvConciliationTestController::class, 'index'])->name('dev.bdv-conciliation.index');
    Route::get('/get-movement', [BdvConciliationTestController::class, 'getMovementGet'])->name('dev.bdv-conciliation.get-movement.get');
    Route::post('/get-movement', [BdvConciliationTestController::class, 'getMovement'])->name('dev.bdv-conciliation.get-movement');
    Route::get('/try-sample-qa', [BdvConciliationTestController::class, 'trySampleQa'])->name('dev.bdv-conciliation.try-sample-qa');
});

Route::get('/bcv', function () {
    // $response = Http::timeout(5)->get('https://ve.dolarapi.com/v1/dolares');
    // dd($response->json());
    try {
        $response = Http::timeout(config('dolar.timeout', 8))
            ->acceptJson()
            ->get(rtrim((string) config('dolar.base_url'), '/').'/v1/estado');

        if (! $response->successful()) {
            return false;
        }

        $estado = $response->json('estado');

        return is_string($estado) && strcasecmp(trim($estado), 'Disponible') !== 0;
    } catch (Throwable) {
        return false;
    }
})->name('bcv');

require __DIR__.'/settings.php';
