<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\Pages;

use App\Filament\Resources\WhatsappCustomerRecords\WhatsappCustomerRecordResource;
use Filament\Resources\Pages\ListRecords;

class ListWhatsappCustomerRecords extends ListRecords
{
    protected static string $resource = WhatsappCustomerRecordResource::class;

    protected static ?string $title = 'Expedientes de clientes';

    public function getSubheading(): ?string
    {
        return 'Clientes derivados desde Sol2 / Sol3: lo que ya entregaron (cédula, récipes, informes, direcciones) para no volver a pedirlo.';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
