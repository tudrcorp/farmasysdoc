<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

final class WhatsappCustomerRecordForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Datos del cliente')
                ->description('Quien escribe por WhatsApp. Los pacientes (para quien compra) se gestionan abajo, en la ficha.')
                ->columnSpanFull()
                ->schema([
                    TextInput::make('full_name')
                        ->label('Nombre y apellido')
                        ->required()
                        ->minLength(3)
                        ->maxLength(160),
                    Grid::make(3)->schema([
                        Select::make('document_type')
                            ->label('Tipo')
                            ->options(['V' => 'V', 'E' => 'E', 'J' => 'J', 'P' => 'P'])
                            ->native(false),
                        TextInput::make('document_number')
                            ->label('Cédula')
                            ->regex('/^\d{5,10}$/')
                            ->validationMessages(['regex' => 'Solo números, entre 5 y 10 dígitos.'])
                            ->columnSpan(2),
                    ]),
                    TagsInput::make('alternate_phones')
                        ->label('Teléfonos alternos')
                        ->placeholder('Escriba un número y presione Enter')
                        ->nestedRecursiveRules(['regex:/^[\d+() .-]{7,20}$/']),
                    Textarea::make('notes')
                        ->label('Notas del expediente')
                        ->placeholder('Ej.: prefiere que le escriban en la tarde; paga siempre con pago móvil.')
                        ->rows(3)
                        ->maxLength(2000),
                ]),
        ]);
    }
}
