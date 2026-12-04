<?php

use App\Http\Middleware\AuthenticateApiClient;
use App\Http\Middleware\EnsureApiClientAbility;
use App\Http\Middleware\AuthenticateFiscalAgent;
use App\Http\Middleware\AuthenticateWhatsappAgent;
use App\Http\Middleware\ConditionalConvertEmptyStringsToNull;
use App\Http\Middleware\ConditionalTrimStrings;
use App\Http\Middleware\EnsureEmployeePortalAccess;
use App\Http\Middleware\EnsureEmployeePortalGuest;
use App\Http\Middleware\EnsureLocalEnvironment;
use App\Http\Middleware\EnsureShopCustomerAuthenticated;
use App\Http\Middleware\EnsureShopCustomerGuest;
use App\Http\Middleware\LogInventoryAuditLivewireRequest;
use App\Http\Middleware\LogLivewireSaveFailures;
use App\Http\Middleware\RestoreLivewireTemporaryUploads;
use App\Support\Livewire\LivewireRequestPayload;
use App\Support\Shop\ShopTheme;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;
use Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('pos-held-sales:remind')
            ->everyMinute()
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('orders:sync-partner-receipts')
            ->everyMinute()
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('whatsapp-agent:shift-start-digest')
            ->everyTenMinutes()
            ->timezone('America/Caracas')
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('accounts-payable:recalculate-current-balances')
            ->dailyAt('07:00')
            ->timezone('America/Caracas');

        $schedule->command('accounts-payable:due-notices')
            ->dailyAt((string) config('accounts_payable.due_notice_time', '07:00'))
            ->timezone('America/Caracas')
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('partner-agreements:process')
            ->dailyAt((string) config('partner_agreements.daily_run_at', '00:30'))
            ->timezone('America/Caracas')
            ->withoutOverlapping()
            ->onOneServer();
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $skipLivewireNormalization = static fn (Request $request): bool => LivewireRequestPayload::shouldSkipNormalization($request);

        $middleware->encryptCookies(except: [
            ShopTheme::COOKIE,
        ]);

        $middleware->trimStrings(except: [$skipLivewireNormalization]);
        $middleware->convertEmptyStringsToNull(except: [$skipLivewireNormalization]);

        $middleware->remove([
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
        ]);

        $middleware->prependToGroup('web', [
            LogInventoryAuditLivewireRequest::class,
            RestoreLivewireTemporaryUploads::class,
        ]);

        $middleware->prependToGroup('web', LogLivewireSaveFailures::class);

        $middleware->appendToGroup('web', [
            ConditionalTrimStrings::class,
            ConditionalConvertEmptyStringsToNull::class,
        ]);

        $middleware->appendToGroup('api', [
            ConditionalTrimStrings::class,
            ConditionalConvertEmptyStringsToNull::class,
        ]);

        $middleware->alias([
            'api.client' => AuthenticateApiClient::class,
            'api.ability' => EnsureApiClientAbility::class,
            'fiscal.agent' => AuthenticateFiscalAgent::class,
            'whatsapp.agent' => AuthenticateWhatsappAgent::class,
            'local' => EnsureLocalEnvironment::class,
            'employee.portal' => EnsureEmployeePortalAccess::class,
            'employee.portal.guest' => EnsureEmployeePortalGuest::class,
            'shop.auth' => EnsureShopCustomerAuthenticated::class,
            'shop.guest' => EnsureShopCustomerGuest::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (CorruptComponentPayloadException $exception, Request $request) {
            if ($request->headers->has('X-Livewire') || LivewireRequestPayload::shouldSkipNormalization($request)) {
                return response('', 419);
            }

            return null;
        });

        $exceptions->report(function (CorruptComponentPayloadException $exception): void {
            $request = request();

            logger()->error('Livewire checksum failed with request context.', [
                'path' => $request->path(),
                'route' => $request->route()?->getName(),
                'host' => gethostname(),
                'app_key_fingerprint' => hash('sha256', (string) config('app.key')),
                'x_livewire' => $request->headers->has('X-Livewire'),
                'detected_as_livewire' => LivewireRequestPayload::shouldSkipNormalization($request),
            ]);
        });
    })->create();
