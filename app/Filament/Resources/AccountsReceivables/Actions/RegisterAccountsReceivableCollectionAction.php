<?php

namespace App\Filament\Resources\AccountsReceivables\Actions;

use App\Models\AccountsReceivable;
use App\Models\User;
use App\Services\Finance\AccountsReceivableCollectionRegistrar;
use App\Support\Finance\AccountsReceivableStatus;
use App\Support\Purchases\PurchaseHistoryPaymentMethod;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * «Registrar cobro»: el cliente pagó (todo o una parte) y se adjunta el comprobante. Si cubre el
 * saldo, la cuenta pasa a «Cobrado»; si no, queda como abono y sigue «Por cobrar».
 */
final class RegisterAccountsReceivableCollectionAction
{
    public const NAME = 'registerCollection';

    public static function make(): Action
    {
        return Action::make(self::NAME)
            ->label('Registrar cobro')
            ->icon(Heroicon::Banknotes)
            ->color('success')
            ->modalIcon(Heroicon::Banknotes)
            ->modalWidth(Width::Large)
            ->modalHeading('Registrar cobro')
            ->modalDescription(fn (AccountsReceivable $record): string => ($record->client_name_snapshot ?: 'Cliente').' · venta '.$record->sale_number_snapshot
                .' · saldo pendiente '.number_format((float) $record->remaining_principal_usd, 2, ',', '.').' USD.'
                .' Si el cobro cubre todo el saldo, la cuenta queda «Cobrado»; si es menor, queda como abono.')
            ->modalSubmitActionLabel('Registrar cobro')
            ->visible(fn (AccountsReceivable $record): bool => AccountsReceivableCollectionRegistrar::mayCollect(self::user(), $record))
            ->fillForm(fn (AccountsReceivable $record): array => [
                'collected_at' => now()->toDateString(),
                'currency' => AccountsReceivableCollectionRegistrar::CURRENCY_USD,
                'amount' => round((float) $record->remaining_principal_usd, 2),
                'payment_method' => PurchaseHistoryPaymentMethod::TRANSFERENCIA,
            ])
            ->schema([
                FileUpload::make('proof_path')
                    ->label('Comprobante o notificación del pago')
                    ->helperText('Capture o PDF del pago. JPG, PNG, WebP o PDF, máximo 5 MB.')
                    ->disk('public')
                    ->directory('accounts-receivables/collection-proofs')
                    ->visibility('public')
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf'])
                    ->maxSize(5120)
                    ->required(),
                Grid::make(2)->schema([
                    DatePicker::make('collected_at')
                        ->label('Fecha del cobro')
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->maxDate(now())
                        ->required(),
                    Select::make('payment_method')
                        ->label('Método')
                        ->options(PurchaseHistoryPaymentMethod::options())
                        ->native(false)
                        ->required(),
                ]),
                Grid::make(2)->schema([
                    ToggleButtons::make('currency')
                        ->label('Pagó en')
                        ->options([
                            AccountsReceivableCollectionRegistrar::CURRENCY_USD => 'USD',
                            AccountsReceivableCollectionRegistrar::CURRENCY_VES => 'Bs',
                        ])
                        ->inline()
                        ->live()
                        ->required(),
                    TextInput::make('amount')
                        ->label(fn (Get $get): string => $get('currency') === AccountsReceivableCollectionRegistrar::CURRENCY_VES ? 'Monto cobrado (Bs)' : 'Monto cobrado (USD)')
                        ->helperText(fn (Get $get): ?string => $get('currency') === AccountsReceivableCollectionRegistrar::CURRENCY_VES
                            ? 'Se convierte a USD con la tasa BCV del día.'
                            : null)
                        ->numeric()
                        ->minValue(0.01)
                        ->required(),
                ]),
                TextInput::make('payment_reference')
                    ->label('Referencia')
                    ->helperText('Número de la transferencia o pago móvil. No puede repetirse con el mismo método.')
                    ->maxLength(255)
                    ->required(fn (Get $get): bool => in_array($get('payment_method'), [
                        PurchaseHistoryPaymentMethod::TRANSFERENCIA,
                        PurchaseHistoryPaymentMethod::PAGO_MOVIL,
                        PurchaseHistoryPaymentMethod::ZELLE_USD,
                    ], true)),
                Textarea::make('notes')
                    ->label('Nota')
                    ->rows(2)
                    ->maxLength(2000),
            ])
            ->action(function (AccountsReceivable $record, array $data, Action $action): void {
                $user = self::user();

                if (! $user instanceof User) {
                    $action->halt();

                    return;
                }

                try {
                    $collection = app(AccountsReceivableCollectionRegistrar::class)->register($record, $data, $user);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title('No se registró el cobro')
                        ->body(collect($exception->errors())->flatten()->first() ?: 'Revise los datos e intente de nuevo.')
                        ->danger()
                        ->send();

                    $action->halt();

                    return;
                }

                $record->refresh();
                $settled = $record->status === AccountsReceivableStatus::COBRADO;

                Notification::make()
                    ->title($settled ? 'Cuenta cobrada' : 'Abono registrado')
                    ->body('Se registró el cobro de '.number_format((float) $collection->amount_usd, 2, ',', '.').' USD.'
                        .($settled ? ' La cuenta quedó «Cobrado».' : ' Saldo pendiente: '.number_format((float) $record->remaining_principal_usd, 2, ',', '.').' USD.'))
                    ->success()
                    ->send();
            });
    }

    private static function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
