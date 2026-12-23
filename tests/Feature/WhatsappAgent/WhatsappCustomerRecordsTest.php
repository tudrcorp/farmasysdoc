<?php

use App\Enums\WhatsappConversationHandler;
use App\Enums\WhatsappConversationStatus;
use App\Enums\WhatsappMessageAuthor;
use App\Enums\WhatsappMessageType;
use App\Enums\WhatsappRecordDocumentType;
use App\Models\Rol;
use App\Models\User;
use App\Models\WhatsappContact;
use App\Models\WhatsappConversation;
use App\Models\WhatsappCustomerRecord;
use App\Models\WhatsappMessage;
use App\Models\WhatsappRecordDocument;
use App\Services\WhatsappAgent\WhatsappCustomerRecords;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/*
 * Expediente de los clientes derivados desde Sol2 / Sol3 (23/12/2026): documentos, pacientes y
 * direcciones para no volver a pedir lo que el cliente ya entregó.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('farmaadmin');
    Storage::fake('local');
    Rol::query()->create(['name' => 'ANALISTA WHATSAPP', 'is_active' => true, 'allowed_menu_items' => ['whatsapp_inbox']]);
    Rol::query()->create(['name' => 'CAJERO', 'is_active' => true, 'allowed_menu_items' => ['sales']]);

    $this->analyst = User::factory()->create(['roles' => ['ANALISTA WHATSAPP']]);
    $this->cashier = User::factory()->create(['roles' => ['CAJERO']]);
    $this->records = app(WhatsappCustomerRecords::class);
});

function solCase(array $contact = [], array $state = []): WhatsappConversation
{
    $contact = WhatsappContact::factory()->create(['full_name' => 'María Pérez', 'document_type' => 'V', 'document_number' => '12345678', ...$contact]);

    return WhatsappConversation::factory()->create([
        'whatsapp_contact_id' => $contact->getKey(),
        'status' => WhatsappConversationStatus::NeedsAnalyst,
        'handled_by' => WhatsappConversationHandler::Analyst,
        'state' => ['stage' => 'enviado_analista', 'agent_locked' => 'sol2', 'sol2_reference' => 'SOL2-1', ...$state],
    ]);
}

function customerPhoto(WhatsappConversation $conversation): WhatsappMessage
{
    $path = 'whatsapp-agent/media/'.uniqid().'.png';
    Storage::disk('local')->put($path, 'png');

    return WhatsappMessage::query()->create([
        'whatsapp_conversation_id' => $conversation->getKey(),
        'author' => WhatsappMessageAuthor::Customer,
        'type' => WhatsappMessageType::Image,
        'media_path' => $path,
        'media_mime' => 'image/png',
    ]);
}

test('solo los casos derivados desde Sol2 / Sol3 llevan expediente', function (): void {
    $sol = solCase(state: ['sol_line' => 'sol3']);
    $own = WhatsappConversation::factory()->create();

    expect(WhatsappCustomerRecords::appliesTo($sol))->toBeTrue()
        ->and(WhatsappCustomerRecords::lineLabel($sol))->toBe('Sol3')
        ->and(WhatsappCustomerRecords::appliesTo($own))->toBeFalse()
        ->and(fn () => $this->records->fileMessage(customerPhoto($own), WhatsappRecordDocumentType::Recipe, null, $this->analyst))
        ->toThrow(ValidationException::class);
});

test('guardar una foto del chat crea el expediente con el titular y el récipe con vigencia de 30 días', function (): void {
    $conversation = solCase();
    $message = customerPhoto($conversation);

    $document = $this->records->fileMessage($message, WhatsappRecordDocumentType::Recipe, null, $this->analyst, 'chat', ['issued_at' => now()->subDays(5)->toDateString()]);
    $record = $document->record;

    expect($record->full_name)->toBe('María Pérez')
        ->and($record->patients()->count())->toBe(1)
        ->and($document->whatsapp_record_patient_id)->toBe($record->patients()->value('id'))
        ->and($document->valid_until->toDateString())->toBe(now()->subDays(5)->addDays(30)->toDateString())
        ->and($document->statusLabel())->toBe('Vigente');
});

test('guardar dos veces el mismo mensaje no duplica el documento', function (): void {
    $message = customerPhoto(solCase());

    $first = $this->records->fileMessage($message, WhatsappRecordDocumentType::Recipe, null, $this->analyst);
    $second = $this->records->fileMessage($message, WhatsappRecordDocumentType::Recipe, null, $this->analyst);

    expect($second->is($first))->toBeTrue()
        ->and(WhatsappRecordDocument::query()->count())->toBe(1);
});

test('otro número con la misma cédula no ve el expediente hasta que el analista confirma que es la misma persona', function (): void {
    $first = $this->records->forContact(solCase()->contact, $this->analyst);
    $otherNumber = WhatsappContact::factory()->create(['full_name' => 'Otra persona', 'document_type' => 'V', 'document_number' => '12345678']);

    expect($this->records->peek($otherNumber))->toBeNull()
        ->and($this->records->possibleMatch($otherNumber)?->is($first))->toBeTrue();

    $this->records->linkContact($otherNumber, $first, $this->analyst);

    expect($this->records->peek($otherNumber->refresh())?->is($first))->toBeTrue()
        ->and($this->records->possibleMatch($otherNumber))->toBeNull();
});

test('no se une a otro expediente un número que ya tiene documentos propios', function (): void {
    $first = $this->records->forContact(solCase()->contact, $this->analyst);
    $other = solCase(['full_name' => 'Pedro', 'document_number' => '12345678', 'phone' => '584241112233']);
    $this->records->fileMessage(customerPhoto($other), WhatsappRecordDocumentType::Recipe, null, $this->analyst);

    expect(fn () => $this->records->linkContact($other->contact->refresh(), $first, $this->analyst))->toThrow(ValidationException::class);
});

test('un archivo que ya pertenece a otro documento no se puede volver a usar ni se borra', function (): void {
    $record = $this->records->forContact(solCase()->contact, $this->analyst);
    $path = WhatsappCustomerRecords::DIRECTORY.'/2026/12/qa.pdf';
    Storage::disk('local')->put($path, 'pdf');
    $this->records->attachStoredFile($record, $path, 'qa.pdf', WhatsappRecordDocumentType::MedicalReport, null, $this->analyst);

    expect(fn () => $this->records->attachStoredFile($record, $path, 'qa.pdf', WhatsappRecordDocumentType::Recipe, null, $this->analyst))->toThrow(ValidationException::class)
        ->and(Storage::disk('local')->exists($path))->toBeTrue();
});

test('una cédula nueva deja la anterior como reemplazada y el récipe vencido se marca', function (): void {
    $conversation = solCase();
    $old = $this->records->fileMessage(customerPhoto($conversation), WhatsappRecordDocumentType::IdCard, null, $this->analyst);
    $this->records->fileMessage(customerPhoto($conversation), WhatsappRecordDocumentType::IdCard, null, $this->analyst);
    $recipe = $this->records->fileMessage(customerPhoto($conversation), WhatsappRecordDocumentType::Recipe, null, $this->analyst, 'chat', ['valid_until' => now()->subDay()->toDateString()]);

    $summary = $this->records->summary($recipe->record);

    expect($old->refresh()->statusLabel())->toBe('Reemplazado')
        ->and($recipe->isExpired())->toBeTrue()
        ->and($summary['has_id_card'])->toBeTrue()
        ->and($summary['valid_recipe'])->toBeNull()
        ->and($summary['expired_recipe'])->not->toBeNull();
});

test('archivar exige motivo y no borra el documento', function (): void {
    $document = $this->records->fileMessage(customerPhoto(solCase()), WhatsappRecordDocumentType::MedicalReport, null, $this->analyst);

    expect(fn () => $this->records->archive($document, '', $this->analyst))->toThrow(ValidationException::class);

    $this->records->archive($document, 'Foto borrosa', $this->analyst);

    expect($document->refresh()->archived_at)->not->toBeNull()
        ->and($document->archive_reason)->toBe('Foto borrosa')
        ->and(WhatsappRecordDocument::query()->count())->toBe(1);
});

test('la dirección del pedido con delivery se guarda una vez y cuenta sus usos', function (): void {
    $conversation = solCase();
    $conversation->forceFill(['delivery_address' => 'Av. Principal, Edif. Sol', 'delivery_reference' => 'Frente a la plaza'])->save();

    $this->records->rememberAddress($conversation, $this->analyst);
    $address = $this->records->rememberAddress($conversation, $this->analyst);

    expect($address->record->addresses()->count())->toBe(1)
        ->and($address->uses_count)->toBe(2);
});

test('los pacientes guardan alergias y tratamiento y salen en el resumen', function (): void {
    $record = $this->records->forContact(solCase()->contact, $this->analyst);

    $this->records->savePatient($record, ['full_name' => 'Rosa Pérez', 'relationship' => 'madre', 'allergies' => 'Penicilina', 'usual_treatment' => 'Losartán 50 mg'], $this->analyst);
    $patients = collect($this->records->summary($record)['patients']);

    expect($patients)->toHaveCount(2)
        ->and($patients->firstWhere('name', 'Rosa Pérez')['allergies'])->toBe('Penicilina');
});

test('el documento solo se abre con enlace firmado y con permiso de la bandeja', function (): void {
    $document = $this->records->fileMessage(customerPhoto(solCase()), WhatsappRecordDocumentType::Recipe, null, $this->analyst);

    $this->actingAs($this->analyst)->get($document->temporaryUrl())->assertOk();
    $this->actingAs($this->analyst)->get(route('whatsapp-agent.record-document', ['document' => $document]))->assertForbidden();
    $this->actingAs($this->cashier)->get($document->temporaryUrl())->assertForbidden();
});

test('quien tiene la bandeja WhatsApp ve los expedientes sin permiso aparte', function (): void {
    expect($this->analyst->canAccessFarmaadminMenuKey(WhatsappCustomerRecords::MENU_KEY))->toBeTrue()
        ->and($this->cashier->canAccessFarmaadminMenuKey(WhatsappCustomerRecords::MENU_KEY))->toBeFalse();
});
