<?php

namespace App\Filament\Resources\WhatsappConversationEvents\Pages;

use App\Filament\Resources\WhatsappConversationEvents\WhatsappConversationEventResource;
use Filament\Resources\Pages\ListRecords;

class ListWhatsappConversationEvents extends ListRecords
{
    protected static string $resource = WhatsappConversationEventResource::class;

    protected static ?string $title = 'Bitácora de la bandeja WhatsApp';

    public function getSubheading(): ?string
    {
        return 'Quién vio cada caso, quién lo tomó, a quién se lo derivaron y quién lo rechazó o cerró el aviso sin atender.';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
