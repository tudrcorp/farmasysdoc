<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\Pages;

use App\Filament\Resources\WhatsappCustomerRecords\WhatsappCustomerRecordResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewWhatsappCustomerRecord extends ViewRecord
{
    protected static string $resource = WhatsappCustomerRecordResource::class;

    public function getTitle(): string
    {
        return 'Expediente de '.$this->getRecord()->displayName();
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('Editar datos'),
        ];
    }
}
