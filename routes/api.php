<?php

use App\Http\Controllers\Api\Delivery\DeliveryActiveJobsController;
use App\Http\Controllers\Api\Delivery\DeliveryAuthController;
use App\Http\Controllers\Api\Delivery\DeliveryCompleteOrderController;
use App\Http\Controllers\Api\Delivery\DeliveryOrderDetailController;
use App\Http\Controllers\Api\Delivery\DeliveryOrderNavigationController;
use App\Http\Controllers\Api\Delivery\DeliveryPendingOrdersController;
use App\Http\Controllers\Api\Delivery\DeliveryTakeOrderController;
use App\Http\Controllers\Api\Delivery\DeliveryTransferDetailController;
use App\Http\Controllers\Api\Delivery\DeliveryTransferNavigationController;
use App\Http\Controllers\Api\Delivery\DeliveryTransferTakeController;
use App\Http\Controllers\Api\ExternalApiStatusController;
use App\Http\Controllers\Api\ExternalBranchesController;
use App\Http\Controllers\Api\ExternalBranchDispatchController;
use App\Http\Controllers\Api\ExternalStockFailureController;
use App\Http\Controllers\Api\ExternalWhatsappHandoffController;
use App\Http\Controllers\Api\ExternalBranchTransferController;
use App\Http\Controllers\Api\ExternalInventoryAdjustmentController;
use App\Http\Controllers\Api\ExternalInventoryKardexController;
use App\Http\Controllers\Api\ExternalBranchInventoryController;
use App\Http\Controllers\Api\ExternalInventoryController;
use App\Http\Controllers\Api\ExternalMeneGrandeCatalogController;
use App\Http\Controllers\Api\ExternalMeneGrandeInventoryController;
use App\Http\Controllers\Api\ExternalMeneGrandeOrderController;
use App\Http\Controllers\Api\ExternalVisibleBranchesController;
use App\Http\Controllers\Api\ExternalOrderAcceptanceNoteController;
use App\Http\Controllers\Api\ExternalOrderController;
use App\Http\Controllers\Api\ExternalOrderStatusController;
use App\Http\Controllers\Api\ExternalPrincipalInventoryController;
use App\Http\Controllers\Api\ExternalServiceOrderController;
use App\Http\Controllers\Api\FiscalAgent\FiscalAgentController;
use App\Http\Controllers\Api\WhatsappAgent\EvolutionWebhookController;
use App\Http\Controllers\Api\WhatsappAgent\UltramsgWebhookController;
use App\Http\Controllers\Api\WhatsappAgent\WhatsappAgentCartController;
use App\Http\Controllers\Api\WhatsappAgent\WhatsappAgentConversationController;
use App\Http\Controllers\Api\WhatsappAgent\WhatsappAgentMessageController;
use App\Http\Controllers\Api\WhatsappAgent\WhatsappAgentPagoMovilController;
use App\Http\Controllers\Api\WhatsappAgent\WhatsappAgentPrescriptionController;
use App\Http\Controllers\Api\WhatsappAgent\WhatsappAgentProductController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/delivery/auth')
    ->group(function (): void {
        Route::post('/login', [DeliveryAuthController::class, 'login'])
            ->name('api.v1.delivery.auth.login');
    });

Route::prefix('v1/delivery/auth')
    ->middleware(['auth:sanctum'])
    ->group(function (): void {
        Route::post('/logout', [DeliveryAuthController::class, 'logout'])
            ->name('api.v1.delivery.auth.logout');
    });

Route::middleware(['auth:sanctum'])
    ->prefix('v1/delivery')
    ->group(function (): void {
        Route::get('/orders/pending', DeliveryPendingOrdersController::class)
            ->name('api.v1.delivery.orders.pending');
        Route::get('/jobs/active', DeliveryActiveJobsController::class)
            ->name('api.v1.delivery.jobs.active');
        Route::get('/orders/{id}/navigation', DeliveryOrderNavigationController::class)
            ->whereNumber('id')
            ->name('api.v1.delivery.orders.navigation');
        Route::get('/orders/{id}', DeliveryOrderDetailController::class)
            ->whereNumber('id')
            ->name('api.v1.delivery.orders.show');
        Route::post('/orders/{id}/take', DeliveryTakeOrderController::class)
            ->whereNumber('id')
            ->name('api.v1.delivery.orders.take');
        Route::post('/orders/{id}/complete', DeliveryCompleteOrderController::class)
            ->whereNumber('id')
            ->name('api.v1.delivery.orders.complete');
        Route::get('/transfers/{id}', DeliveryTransferDetailController::class)
            ->whereNumber('id')
            ->name('api.v1.delivery.transfers.show');
        Route::post('/transfers/{id}/take', DeliveryTransferTakeController::class)
            ->whereNumber('id')
            ->name('api.v1.delivery.transfers.take');
        Route::get('/transfers/{id}/navigation', DeliveryTransferNavigationController::class)
            ->whereNumber('id')
            ->name('api.v1.delivery.transfers.navigation');
    });

Route::get('external/status', ExternalApiStatusController::class)
    ->name('api.external.status');

Route::prefix('external')
    ->middleware('api.client')
    ->group(function (): void {
        Route::get('/branches', [ExternalBranchesController::class, 'index'])
            ->name('api.external.branches.index');
        Route::get('/inventory', [ExternalInventoryController::class, 'index'])
            ->name('api.external.inventory.index');
        Route::get('/inventory-by-branch', [ExternalBranchInventoryController::class, 'index'])
            ->name('api.external.inventory-by-branch.index');
        Route::get('/inventory/las-delicias', ExternalPrincipalInventoryController::class)
            ->name('api.external.inventory.las-delicias');
        Route::get('/visible-branches', ExternalVisibleBranchesController::class)
            ->middleware(['api.ability:inventario-mene-grande,pedidos-mene-grande,traslados-sucursales-tdg,ajustes-inventario-tdg', 'throttle:60,1'])
            ->name('api.external.visible-branches');
        Route::get('/inventory/mene-grande', ExternalMeneGrandeInventoryController::class)
            ->middleware(['api.ability:inventario-mene-grande', 'throttle:30,1'])
            ->name('api.external.inventory.mene-grande');

        Route::prefix('mene-grande')
            ->middleware(['api.ability:pedidos-mene-grande', 'throttle:60,1'])
            ->group(function (): void {
                Route::get('/catalog', ExternalMeneGrandeCatalogController::class)
                    ->name('api.external.mene-grande.catalog');
                Route::post('/orders', [ExternalMeneGrandeOrderController::class, 'store'])
                    ->name('api.external.mene-grande.orders.store');
                Route::get('/orders/{order}', [ExternalMeneGrandeOrderController::class, 'show'])
                    ->where('order', 'MG-[A-Z0-9-]{6,40}')
                    ->name('api.external.mene-grande.orders.show');
                Route::post('/orders/{order}/items', [ExternalMeneGrandeOrderController::class, 'append'])
                    ->where('order', 'MG-[A-Z0-9-]{6,40}')
                    ->name('api.external.mene-grande.orders.append');
                Route::post('/orders/{order}/approve', [ExternalMeneGrandeOrderController::class, 'approve'])
                    ->where('order', 'MG-[A-Z0-9-]{6,40}')
                    ->name('api.external.mene-grande.orders.approve');
                Route::post('/orders/{order}/difference', [ExternalMeneGrandeOrderController::class, 'difference'])
                    ->where('order', 'MG-[A-Z0-9-]{6,40}')
                    ->name('api.external.mene-grande.orders.difference');
            });
        Route::prefix('branch-dispatches')
            ->middleware(['api.ability:despachos-telemedicina', 'throttle:600,1'])
            ->group(function (): void {
                Route::post('/', [ExternalBranchDispatchController::class, 'store'])
                    ->name('api.external.branch-dispatches.store');
                Route::get('/{reference}', [ExternalBranchDispatchController::class, 'show'])
                    ->where('reference', '[A-Z0-9][A-Z0-9-]{3,79}')
                    ->name('api.external.branch-dispatches.show');
            });
        Route::prefix('stock-failures')
            ->middleware(['api.ability:despachos-telemedicina', 'throttle:600,1'])
            ->group(function (): void {
                Route::post('/', [ExternalStockFailureController::class, 'store'])
                    ->name('api.external.stock-failures.store');
            });
        Route::prefix('whatsapp-handoffs')
            ->middleware(['api.ability:derivaciones-sol2', 'throttle:120,1'])
            ->group(function (): void {
                Route::post('/', [ExternalWhatsappHandoffController::class, 'store'])
                    ->name('api.external.whatsapp-handoffs.store');
                Route::post('/{reference}/files', [ExternalWhatsappHandoffController::class, 'storeFile'])
                    ->where('reference', 'SOL2-[A-Za-z0-9-]{1,60}')
                    ->name('api.external.whatsapp-handoffs.files');
            });

        Route::prefix('inventory-adjustments')
            ->middleware(['api.ability:ajustes-inventario-tdg', 'throttle:30,1'])
            ->group(function (): void {
                Route::post('/', [ExternalInventoryAdjustmentController::class, 'store'])
                    ->name('api.external.inventory-adjustments.store');
                Route::get('/{reference}', [ExternalInventoryAdjustmentController::class, 'show'])
                    ->where('reference', 'AJ-[A-Z0-9-]{6,40}')
                    ->name('api.external.inventory-adjustments.show');
            });
        Route::get('/inventory-kardex/{inventory}', ExternalInventoryKardexController::class)
            ->whereNumber('inventory')
            ->middleware(['api.ability:kardex-inventario-tdg', 'throttle:60,1'])
            ->name('api.external.inventory-kardex.show');
        Route::prefix('branch-transfers')
            ->middleware(['api.ability:traslados-sucursales-tdg', 'throttle:60,1'])
            ->group(function (): void {
                Route::post('/', [ExternalBranchTransferController::class, 'store'])
                    ->name('api.external.branch-transfers.store');
                Route::get('/{transfer}', [ExternalBranchTransferController::class, 'show'])
                    ->where('transfer', 'TS-[A-Z0-9-]{6,40}')
                    ->name('api.external.branch-transfers.show');
            });
        Route::get('/orders/{order}/nota-de-entrega', ExternalOrderAcceptanceNoteController::class)
            ->where('order', '[A-Za-z0-9][A-Za-z0-9._-]{0,254}')
            ->name('api.external.orders.delivery-note');
        Route::get('/orders/{order}', ExternalOrderStatusController::class)
            ->where('order', '[A-Za-z0-9][A-Za-z0-9._-]{0,254}')
            ->name('api.external.orders.show');
        Route::post('/orders', [ExternalOrderController::class, 'store'])
            ->name('api.external.orders.store');
        Route::post('/service-orders', [ExternalServiceOrderController::class, 'store'])
            ->name('api.external.service-orders.store');
    });

Route::prefix('fiscal-agent/v1')
    ->middleware('fiscal.agent')
    ->group(function (): void {
        Route::post('/jobs/claim', [FiscalAgentController::class, 'claim'])
            ->name('api.fiscal-agent.v1.jobs.claim');
        Route::post('/jobs/{uuid}/started', [FiscalAgentController::class, 'started'])
            ->whereUuid('uuid')
            ->name('api.fiscal-agent.v1.jobs.started');
        Route::post('/jobs/{uuid}/result', [FiscalAgentController::class, 'result'])
            ->whereUuid('uuid')
            ->name('api.fiscal-agent.v1.jobs.result');
        Route::post('/heartbeat', [FiscalAgentController::class, 'heartbeat'])
            ->name('api.fiscal-agent.v1.heartbeat');
    });

Route::post('webhooks/whatsapp/ultramsg/{secret}', UltramsgWebhookController::class)
    ->where('secret', '[A-Za-z0-9]+')
    ->middleware('throttle:600,1')
    ->name('api.whatsapp.ultramsg.webhook');

Route::post('webhooks/whatsapp/evolution/{secret}', EvolutionWebhookController::class)
    ->where('secret', '[A-Za-z0-9]+')
    ->middleware('throttle:600,1')
    ->name('api.whatsapp.evolution.webhook');

Route::prefix('whatsapp-agent/v1')
    ->middleware('whatsapp.agent')
    ->group(function (): void {
        Route::get('/conversations/{conversation}/context', [WhatsappAgentConversationController::class, 'context'])
            ->name('api.whatsapp-agent.conversations.context');
        Route::post('/conversations/{conversation}/reply', [WhatsappAgentConversationController::class, 'reply'])
            ->name('api.whatsapp-agent.conversations.reply');
        Route::patch('/conversations/{conversation}/state', [WhatsappAgentConversationController::class, 'updateState'])
            ->name('api.whatsapp-agent.conversations.state');
        Route::post('/conversations/{conversation}/customer', [WhatsappAgentConversationController::class, 'registerCustomer'])
            ->name('api.whatsapp-agent.conversations.customer');
        Route::post('/conversations/{conversation}/confirm-order', [WhatsappAgentConversationController::class, 'confirmOrder'])
            ->name('api.whatsapp-agent.conversations.confirm-order');
        Route::post('/conversations/{conversation}/pago-movil/quote', [WhatsappAgentPagoMovilController::class, 'quote'])
            ->name('api.whatsapp-agent.conversations.pago-movil.quote');
        Route::post('/conversations/{conversation}/pago-movil/conciliate', [WhatsappAgentPagoMovilController::class, 'conciliate'])
            ->middleware('throttle:20,1')
            ->name('api.whatsapp-agent.conversations.pago-movil.conciliate');
        Route::post('/conversations/{conversation}/escalate', [WhatsappAgentConversationController::class, 'escalate'])
            ->name('api.whatsapp-agent.conversations.escalate');
        Route::post('/conversations/{conversation}/items', [WhatsappAgentCartController::class, 'store'])
            ->name('api.whatsapp-agent.conversations.items.store');
        Route::delete('/conversations/{conversation}/items/{item}', [WhatsappAgentCartController::class, 'destroy'])
            ->whereNumber('item')
            ->name('api.whatsapp-agent.conversations.items.destroy');
        Route::post('/conversations/{conversation}/prescription-readings', [WhatsappAgentPrescriptionController::class, 'store'])
            ->name('api.whatsapp-agent.conversations.prescription-readings.store');
        Route::get('/messages/{message}/media', [WhatsappAgentMessageController::class, 'media'])
            ->name('api.whatsapp-agent.messages.media');
        Route::post('/messages/{message}/transcription', [WhatsappAgentMessageController::class, 'transcription'])
            ->name('api.whatsapp-agent.messages.transcription');
        Route::get('/products/search', [WhatsappAgentProductController::class, 'search'])
            ->name('api.whatsapp-agent.products.search');
    });
