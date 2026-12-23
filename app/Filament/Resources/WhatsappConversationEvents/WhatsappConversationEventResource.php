<?php

namespace App\Filament\Resources\WhatsappConversationEvents;

use App\Filament\Resources\WhatsappConversationEvents\Pages\ListWhatsappConversationEvents;
use App\Filament\Resources\WhatsappConversationEvents\Tables\WhatsappConversationEventsTable;
use App\Models\User;
use App\Models\WhatsappConversationEvent;
use App\Support\Filament\FarmaadminDeliveryUserAccess;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Bitácora de la bandeja WhatsApp: quién vio, tomó, rechazó, derivó o dejó pasar cada caso.
 * Solo lectura; se asigna por rol con el permiso «Bitácora de la bandeja WhatsApp».
 */
class WhatsappConversationEventResource extends Resource
{
    public const MENU_KEY = 'whatsapp_inbox_log';

    protected static ?string $model = WhatsappConversationEvent::class;

    protected static ?string $navigationLabel = 'Bitácora WhatsApp';

    protected static ?string $modelLabel = 'Registro de la bandeja WhatsApp';

    protected static ?string $pluralModelLabel = 'Bitácora de la bandeja WhatsApp';

    protected static ?int $navigationSort = 6;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::ClipboardDocumentList;

    public static function getNavigationGroup(): ?string
    {
        $user = auth()->user();

        return $user instanceof User ? $user->navigationOperationsGroupLabel() : 'Farmadoc®';
    }

    public static function canAccess(): bool
    {
        return static::canViewAny();
    }

    public static function canViewAny(): bool
    {
        if (FarmaadminDeliveryUserAccess::denies(static::class)) {
            return false;
        }

        $user = Auth::user();

        return $user instanceof User && $user->canAccessFarmaadminMenuKey(self::MENU_KEY);
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return WhatsappConversationEventsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWhatsappConversationEvents::route('/'),
        ];
    }
}
