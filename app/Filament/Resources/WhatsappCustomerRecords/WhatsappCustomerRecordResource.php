<?php

namespace App\Filament\Resources\WhatsappCustomerRecords;

use App\Filament\Resources\WhatsappCustomerRecords\Pages\EditWhatsappCustomerRecord;
use App\Filament\Resources\WhatsappCustomerRecords\Pages\ListWhatsappCustomerRecords;
use App\Filament\Resources\WhatsappCustomerRecords\Pages\ViewWhatsappCustomerRecord;
use App\Filament\Resources\WhatsappCustomerRecords\RelationManagers\AddressesRelationManager;
use App\Filament\Resources\WhatsappCustomerRecords\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\WhatsappCustomerRecords\RelationManagers\PatientsRelationManager;
use App\Filament\Resources\WhatsappCustomerRecords\Schemas\WhatsappCustomerRecordForm;
use App\Filament\Resources\WhatsappCustomerRecords\Schemas\WhatsappCustomerRecordInfolist;
use App\Filament\Resources\WhatsappCustomerRecords\Tables\WhatsappCustomerRecordsTable;
use App\Models\User;
use App\Models\WhatsappCustomerRecord;
use App\Services\WhatsappAgent\WhatsappCustomerRecords;
use App\Support\Filament\FarmaadminDeliveryUserAccess;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Expedientes de los clientes derivados desde Sol2 / Sol3: documentos, pacientes y direcciones.
 * Los ve quien atiende la bandeja de WhatsApp (o tiene el permiso «Expedientes de clientes»).
 */
class WhatsappCustomerRecordResource extends Resource
{
    protected static ?string $model = WhatsappCustomerRecord::class;

    protected static ?string $navigationLabel = 'Expedientes';

    protected static ?string $modelLabel = 'Expediente';

    protected static ?string $pluralModelLabel = 'Expedientes de clientes';

    protected static ?string $recordTitleAttribute = 'full_name';

    protected static ?int $navigationSort = 6;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::FolderOpen;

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

        return $user instanceof User && $user->canAccessFarmaadminMenuKey(WhatsappCustomerRecords::MENU_KEY);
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
        return static::canViewAny();
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return WhatsappCustomerRecordForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return WhatsappCustomerRecordInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return WhatsappCustomerRecordsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            DocumentsRelationManager::class,
            PatientsRelationManager::class,
            AddressesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWhatsappCustomerRecords::route('/'),
            'view' => ViewWhatsappCustomerRecord::route('/{record}'),
            'edit' => EditWhatsappCustomerRecord::route('/{record}/editar'),
        ];
    }
}
