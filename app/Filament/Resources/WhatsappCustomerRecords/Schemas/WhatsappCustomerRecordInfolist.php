<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\Schemas;

use App\Models\WhatsappCustomerRecord;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class WhatsappCustomerRecordInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Cliente')
                ->columnSpanFull()
                ->columns(4)
                ->schema([
                    TextEntry::make('full_name')
                        ->label('Nombre')
                        ->state(fn (WhatsappCustomerRecord $record): string => $record->displayName()),
                    TextEntry::make('document_number')
                        ->label('Cédula')
                        ->state(fn (WhatsappCustomerRecord $record): ?string => $record->formattedDocument())
                        ->placeholder('Sin cédula'),
                    TextEntry::make('phones')
                        ->label('Teléfonos')
                        ->state(fn (WhatsappCustomerRecord $record): string => $record->contacts->map(fn ($contact): string => (string) $contact->localPhone())
                            ->merge($record->alternate_phones ?? [])
                            ->filter()
                            ->unique()
                            ->implode(' · ') ?: '—'),
                    TextEntry::make('client.name')
                        ->label('Cliente en caja')
                        ->placeholder('Sin registrar'),
                    TextEntry::make('notes')
                        ->label('Notas')
                        ->placeholder('—')
                        ->columnSpanFull(),
                    TextEntry::make('created_at')
                        ->label('Expediente desde')
                        ->dateTime('d/m/Y'),
                    TextEntry::make('updated_at')
                        ->label('Última actualización')
                        ->since(),
                ]),
        ]);
    }
}
