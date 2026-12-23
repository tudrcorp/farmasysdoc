<?php

namespace App\Filament\Resources\WhatsappCustomerRecords\Pages;

use App\Filament\Resources\WhatsappCustomerRecords\WhatsappCustomerRecordResource;
use App\Models\WhatsappCustomerRecord;
use App\Services\Audit\AuditLogger;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditWhatsappCustomerRecord extends EditRecord
{
    protected static string $resource = WhatsappCustomerRecordResource::class;

    public function getTitle(): string
    {
        return 'Editar expediente';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['document_number'] = filled($data['document_number'] ?? null) ? (string) preg_replace('/\D+/', '', (string) $data['document_number']) : null;
        $data['alternate_phones'] = array_values(array_filter(array_map(fn (mixed $phone): string => trim((string) $phone), (array) ($data['alternate_phones'] ?? []))));
        $data['updated_by_user_id'] = Auth::id();

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var WhatsappCustomerRecord $record */
        $record = $this->getRecord();

        AuditLogger::record(
            'whatsapp_record_updated',
            'Expediente WhatsApp · Datos editados',
            WhatsappCustomerRecord::class,
            $record->getKey(),
            $record->full_name,
            ['module' => 'whatsapp_agent', 'fields' => array_keys($record->getChanges())],
        );
    }

    protected function getRedirectUrl(): string
    {
        return WhatsappCustomerRecordResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
