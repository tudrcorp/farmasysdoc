<?php

namespace App\Filament\Resources\AccountsReceivables\Actions;

use App\Services\Finance\AccountsReceivableRangeReport;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DownloadAccountsReceivableRangeReportAction
{
    public static function make(): Action
    {
        return Action::make('downloadAccountsReceivableRange')
            ->label('Descargar')
            ->icon(Heroicon::ArrowDownTray)
            ->color('gray')
            ->modalHeading('Descargar cuentas por cobrar')
            ->modalDescription('El archivo incluye las cuentas emitidas entre las dos fechas, inclusive.')
            ->modalSubmitActionLabel('Descargar')
            ->schema([
                Grid::make(2)
                    ->schema([
                        DatePicker::make('from')
                            ->label('Desde')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->required(),
                        DatePicker::make('until')
                            ->label('Hasta')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->required()
                            ->minDate(fn (Get $get): mixed => $get('from')),
                    ]),
                Select::make('format')
                    ->label('Formato')
                    ->options([
                        'xlsx' => 'Excel',
                        'pdf' => 'PDF',
                        'csv' => 'CSV',
                    ])
                    ->default('xlsx')
                    ->required()
                    ->native(false),
            ])
            ->action(function (array $data): ?StreamedResponse {
                $from = Carbon::parse((string) $data['from'])->startOfDay();
                $until = Carbon::parse((string) $data['until'])->startOfDay();

                if ($until->lt($from)) {
                    Notification::make()
                        ->title('La fecha hasta no puede ser anterior a desde')
                        ->danger()
                        ->send();

                    return null;
                }

                return app(AccountsReceivableRangeReport::class)->download(
                    (string) $data['format'],
                    $from,
                    $until,
                );
            });
    }
}
