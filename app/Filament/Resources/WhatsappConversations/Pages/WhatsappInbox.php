<?php

namespace App\Filament\Resources\WhatsappConversations\Pages;

use App\Enums\WhatsappConversationHandler;
use App\Enums\WhatsappConversationStatus;
use App\Enums\WhatsappMessageAuthor;
use App\Enums\WhatsappMessageType;
use App\Enums\WhatsappRecordDocumentType;
use App\Filament\Resources\WhatsappConversations\Actions\WhatsappConversationActions;
use App\Filament\Resources\WhatsappConversations\WhatsappConversationResource;
use App\Filament\Resources\WhatsappCustomerRecords\Schemas\WhatsappRecordForms;
use App\Models\User;
use App\Models\WhatsappAgentSetting;
use App\Models\WhatsappConversation;
use App\Models\WhatsappCustomerRecord;
use App\Models\WhatsappMessage;
use App\Models\WhatsappRecordDocument;
use App\Services\Audit\AuditLogger;
use App\Services\WhatsappAgent\WhatsappConversationWorkflow;
use App\Services\WhatsappAgent\WhatsappCustomerRecords;
use App\Services\WhatsappAgent\WhatsappOutboundMessenger;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Bandeja tipo CRM: lista de chats, conversación directa con el cliente y panel de gestión del pedido.
 */
class WhatsappInbox extends Page
{
    use WithFileUploads;

    public const ATTACHMENT_MAX_KB = 12288;

    /**
     * @var list<string>
     */
    public const ATTACHMENT_MIMES = ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx'];

    protected static string $resource = WhatsappConversationResource::class;

    protected string $view = 'filament.whatsapp-conversations.inbox';

    /**
     * Pantalla completa: la bandeja no muestra el menú lateral ni la barra superior del panel.
     */
    protected static string $layout = 'filament.whatsapp-conversations.layout';

    protected Width|string|null $maxContentWidth = Width::Full;

    public const LIST_LIMIT = 100;

    /**
     * @var array<string, array{label: string, icon: string}>
     */
    public const FOLDERS = [
        'por_atender' => ['label' => 'Por atender', 'icon' => 'heroicon-o-bell-alert'],
        'mios' => ['label' => 'Mis chats', 'icon' => 'heroicon-o-user'],
        'en_gestion' => ['label' => 'En gestión', 'icon' => 'heroicon-o-users'],
        'asistente' => ['label' => 'Con el asistente', 'icon' => 'heroicon-o-sparkles'],
        'cerradas' => ['label' => 'Finalizadas', 'icon' => 'heroicon-o-archive-box'],
    ];

    #[Url(as: 'conversacion')]
    public ?int $selectedId = null;

    #[Url(as: 'bandeja')]
    public string $folder = 'por_atender';

    public string $search = '';

    /**
     * Foto o archivo que el analista va a enviar (subida temporal de Livewire).
     */
    public ?TemporaryUploadedFile $attachment = null;

    public function mount(): void
    {
        if (! array_key_exists($this->folder, self::FOLDERS)) {
            $this->folder = 'por_atender';
        }
    }

    public static function canAccess(array $parameters = []): bool
    {
        return WhatsappConversationResource::canViewAny();
    }

    public function getTitle(): string|Htmlable
    {
        return 'Bandeja WhatsApp';
    }

    public function getHeading(): string|Htmlable
    {
        return '';
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    /**
     * Antes de pintar, la conversación abierta queda como leída.
     */
    public function rendering(): void
    {
        $this->selectedConversation?->markReadByAnalyst();
    }

    public function selectFolder(string $folder): void
    {
        if (array_key_exists($folder, self::FOLDERS)) {
            $this->folder = $folder;
        }
    }

    public function selectConversation(int $conversationId): void
    {
        $this->selectedId = $conversationId;
        unset($this->selectedConversation);
    }

    public function closeConversationPanel(): void
    {
        $this->selectedId = null;
        unset($this->selectedConversation);
    }

    /**
     * El texto llega desde el compositor (Alpine): el mensaje se guarda al instante con ⏱ y sale por la cola.
     */
    public function sendMessage(string $body): void
    {
        $conversation = $this->selectedConversation;
        $user = Auth::user();
        $body = trim($body);

        if (! $conversation instanceof WhatsappConversation || ! $user instanceof User || $body === '') {
            return;
        }

        if (mb_strlen($body) > 4000) {
            Notification::make()->title('El mensaje es muy largo')->body('Máximo 4000 caracteres.')->warning()->send();

            return;
        }

        try {
            app(WhatsappConversationWorkflow::class)->reply($conversation, $user, $body);
        } catch (ValidationException $exception) {
            Notification::make()->title('No se pudo enviar')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

            return;
        }

        unset($this->selectedConversation, $this->conversations, $this->folderCounts);
    }

    /**
     * Envía la foto o el archivo subido, con el texto del compositor como comentario.
     */
    public function sendAttachment(string $caption = ''): void
    {
        $conversation = $this->selectedConversation;
        $user = Auth::user();

        if (! $conversation instanceof WhatsappConversation || ! $user instanceof User) {
            return;
        }

        try {
            $this->validate([
                'attachment' => ['required', 'file', 'max:'.self::ATTACHMENT_MAX_KB, 'mimes:'.implode(',', self::ATTACHMENT_MIMES)],
            ], [
                'attachment.required' => 'Seleccione una foto o un archivo.',
                'attachment.max' => 'El archivo no puede pesar más de 12 MB.',
                'attachment.mimes' => 'Solo se pueden enviar fotos (JPG, PNG, WEBP), PDF, Word o Excel.',
            ]);
        } catch (ValidationException $exception) {
            Notification::make()->title('No se pudo adjuntar')->body(collect($exception->errors())->flatten()->implode(' '))->warning()->send();
            $this->attachment = null;
            $this->dispatch('whatsapp-attachment-failed');

            return;
        }

        /** @var TemporaryUploadedFile $file */
        $file = $this->attachment;
        $extension = strtolower($file->getClientOriginalExtension() ?: ($file->guessExtension() ?? 'bin'));
        $path = $file->storeAs('whatsapp-agent/media/outbound/'.now()->format('Y/m'), Str::uuid()->toString().'.'.$extension, WhatsappMessage::MEDIA_DISK);

        try {
            app(WhatsappConversationWorkflow::class)->replyWithAttachment(
                $conversation,
                $user,
                (string) $path,
                (string) ($file->getMimeType() ?: 'application/octet-stream'),
                mb_substr($file->getClientOriginalName(), 0, 120),
                mb_substr(trim($caption), 0, 1024) ?: null,
            );
        } catch (ValidationException $exception) {
            Notification::make()->title('No se pudo enviar')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

            return;
        }

        $this->attachment = null;
        unset($this->selectedConversation, $this->conversations, $this->folderCounts);
        $this->dispatch('whatsapp-attachment-sent');
    }

    public function removeAttachment(): void
    {
        $this->attachment = null;
        $this->resetValidation('attachment');
    }

    public function retryMessage(int $messageId): void
    {
        $message = WhatsappMessage::query()
            ->whereKey($messageId)
            ->where('whatsapp_conversation_id', $this->selectedId)
            ->first();

        if ($message instanceof WhatsappMessage) {
            app(WhatsappOutboundMessenger::class)->retry($message);
            unset($this->selectedConversation);
        }
    }

    /**
     * El analista abrió el chat en WhatsApp Desktop para llamar al cliente: queda anotado en la conversación.
     * No se repite si vuelve a pulsar «Llamar» en menos de 2 minutos.
     */
    public function logWhatsappCall(): void
    {
        $conversation = $this->selectedConversation;
        $user = Auth::user();

        if (! $conversation instanceof WhatsappConversation || ! $user instanceof User || ! self::callablePhone($conversation)) {
            return;
        }

        $recent = WhatsappMessage::query()
            ->where('whatsapp_conversation_id', $conversation->getKey())
            ->where('author', WhatsappMessageAuthor::System->value)
            ->where('meta->event', 'whatsapp_call')
            ->where('meta->user_id', (int) $user->getKey())
            ->where('created_at', '>=', now()->subMinutes(2))
            ->exists();

        if ($recent) {
            return;
        }

        WhatsappMessage::query()->create([
            'whatsapp_conversation_id' => $conversation->getKey(),
            'author' => WhatsappMessageAuthor::System,
            'type' => WhatsappMessageType::Text,
            'body' => 'Llamada por WhatsApp iniciada por '.$user->name,
            'meta' => ['event' => 'whatsapp_call', 'user_id' => (int) $user->getKey()],
        ]);

        AuditLogger::record(
            'whatsapp_call_started',
            'WhatsApp · Llamada al cliente iniciada desde la bandeja',
            WhatsappConversation::class,
            $conversation->getKey(),
            $conversation->contact?->displayName(),
            ['module' => 'whatsapp_agent'],
        );

        unset($this->selectedConversation);
    }

    /**
     * Número al que se puede llamar por WhatsApp (solo dígitos con código de país). Null si WhatsApp
     * esconde el número del cliente (chat privado …@lid).
     */
    public static function callablePhone(WhatsappConversation $conversation): ?string
    {
        $contact = $conversation->contact;

        if ($contact === null || filled($contact->chat_jid)) {
            return null;
        }

        $digits = (string) preg_replace('/\D+/', '', (string) $contact->phone);

        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * Mientras haya mensajes saliendo, la vista se refresca más seguido para mostrar el ✓.
     */
    public function pollInterval(): string
    {
        $conversation = $this->selectedConversation;

        return $conversation !== null && $conversation->messages->contains(fn (WhatsappMessage $message): bool => $message->isPendingDelivery())
            ? '1500ms'
            : '5s';
    }

    /**
     * @return list<array{label: string, text: string}>
     */
    public function quickReplies(): array
    {
        $first = collect(preg_split('/\s+/u', trim((string) Auth::user()?->name)) ?: [])
            ->first(fn (string $part): bool => $part !== '' && ! in_array(mb_strtolower($part), ['usuario', 'user', 'admin'], true));
        $name = $first !== null ? $first : 'el equipo';

        return [
            ['label' => 'Saludo', 'text' => '¡Buen día! Le saluda '.$name.', de Farmadoc. Ya estoy revisando su solicitud.'],
            ['label' => 'Un momento', 'text' => 'Con gusto. Permítame un momento mientras verifico la disponibilidad.'],
            ['label' => 'Récipe revisado', 'text' => 'Ya revisé su récipe. ¿Me confirma si desea llevar todos los medicamentos?'],
            ['label' => 'Dirección', 'text' => '¿Me confirma la dirección de entrega con un punto de referencia, por favor?'],
            ['label' => 'Forma de pago', 'text' => '¿Cómo desea pagar: pago móvil, efectivo en dólares o punto de venta?'],
            ['label' => 'Despedida', 'text' => '¡Gracias por preferirnos! Cualquier cosa, aquí estamos para ayudarle.'],
        ];
    }

    #[Computed]
    public function selectedConversation(): ?WhatsappConversation
    {
        if ($this->selectedId === null) {
            return null;
        }

        return WhatsappConversation::query()
            ->with([
                'contact',
                'assignedUser:id,name',
                'branch:id,name',
                'items.product:id,name',
                'prescriptionReadings.items',
                'prescriptionReadings.validatedBy:id,name',
                'order:id,order_number,status',
                'posHeldSale',
                'messages.sentBy:id,name',
                'messages.prescriptionReading.items',
            ])
            ->find($this->selectedId);
    }

    /**
     * Expediente del cliente (solo casos derivados desde Sol2 / Sol3): lo que ya entregó, para no pedirlo otra vez.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function customerRecordSummary(): ?array
    {
        $conversation = $this->selectedConversation;

        if (! WhatsappCustomerRecords::appliesTo($conversation)) {
            return null;
        }

        $records = app(WhatsappCustomerRecords::class);
        $summary = $records->summary($records->peek($conversation->contact));
        $match = $records->possibleMatch($conversation->contact);

        $summary['possible_match'] = $match !== null ? [
            'id' => (int) $match->getKey(),
            'name' => $match->displayName(),
            'document' => $match->formattedDocument(),
            'phones' => $match->contacts()->pluck('phone')->map(fn (mixed $phone): string => '…'.substr((string) preg_replace('/\D+/', '', (string) $phone), -4))->implode(', '),
        ] : null;

        return $summary;
    }

    /**
     * «Unir»: el analista confirma que este número es de la persona del expediente con la misma cédula.
     */
    public function linkRecordAction(): Action
    {
        return Action::make('linkRecord')
            ->label('Es la misma persona: unir')
            ->icon('heroicon-m-link')
            ->size('sm')
            ->color('warning')
            ->visible(fn (): bool => $this->canUseCustomerRecord() && ($this->customerRecordSummary['possible_match'] ?? null) !== null)
            ->requiresConfirmation()
            ->modalHeading('¿Unir este número al expediente existente?')
            ->modalDescription(fn (): string => 'Confirme con el cliente que es '.($this->customerRecordSummary['possible_match']['name'] ?? 'la misma persona').' (cédula '.($this->customerRecordSummary['possible_match']['document'] ?? '—').'). Al unir, este chat verá sus documentos, alergias y tratamientos. Queda registrado quién lo confirmó.')
            ->modalSubmitActionLabel('Sí, unir')
            ->action(function (Action $action): void {
                $user = Auth::user();
                $match = $this->customerRecordSummary['possible_match'] ?? null;
                $record = $match !== null ? WhatsappCustomerRecord::query()->find($match['id']) : null;

                if (! $user instanceof User || ! $record instanceof WhatsappCustomerRecord || ! $this->canUseCustomerRecord()) {
                    $action->halt();
                }

                try {
                    app(WhatsappCustomerRecords::class)->linkContact($this->selectedConversation->contact, $record, $user);
                } catch (ValidationException $exception) {
                    Notification::make()->title('No se unió')->body(collect($exception->errors())->flatten()->implode(' '))->warning()->persistent()->send();
                    $action->halt();
                }

                Notification::make()->title('Número unido al expediente')->success()->send();
                unset($this->customerRecordSummary, $this->filedMessages);
            });
    }

    /**
     * Mensajes de la conversación que ya están en el expediente: id del mensaje => tipo de documento.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function filedMessages(): array
    {
        $conversation = $this->selectedConversation;

        if (! WhatsappCustomerRecords::appliesTo($conversation)) {
            return [];
        }

        return WhatsappRecordDocument::query()
            ->where('whatsapp_conversation_id', $conversation->getKey())
            ->whereNotNull('whatsapp_message_id')
            ->get(['whatsapp_message_id', 'type'])
            ->mapWithKeys(fn (WhatsappRecordDocument $document): array => [(int) $document->whatsapp_message_id => $document->type->shortLabel()])
            ->all();
    }

    public function canUseCustomerRecord(): bool
    {
        if (! WhatsappCustomerRecords::appliesTo($this->selectedConversation)) {
            return false;
        }

        if ($this->recordAccessMemo === null) {
            $user = Auth::user();
            $this->recordAccessMemo = $user instanceof User && $user->canAccessFarmaadminMenuKey(WhatsappCustomerRecords::MENU_KEY);
        }

        return $this->recordAccessMemo;
    }

    /**
     * Permiso del expediente calculado una vez por petición (se consulta por cada foto del chat).
     */
    private ?bool $recordAccessMemo = null;

    /**
     * «Guardar en expediente» en una foto o PDF del cliente.
     */
    public function fileToRecordAction(): Action
    {
        return Action::make('fileToRecord')
            ->label('Guardar en expediente')
            ->icon('heroicon-m-folder-plus')
            ->link()
            ->size('xs')
            ->color('gray')
            ->visible(fn (): bool => $this->canUseCustomerRecord())
            ->modalHeading('Guardar en el expediente del cliente')
            ->modalDescription('Así no hay que volver a pedírselo en la próxima conversación.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth(Width::Large)
            ->schema(function (array $arguments): array {
                $message = $this->messageForRecord((int) ($arguments['message'] ?? 0));
                $suggested = $message?->prescriptionReading?->isRecipe() ? WhatsappRecordDocumentType::Recipe : WhatsappRecordDocumentType::Other;

                return WhatsappRecordForms::documentFields(app(WhatsappCustomerRecords::class)->peek($this->selectedConversation?->contact), false, $suggested);
            })
            ->action(function (array $data, array $arguments, Action $action): void {
                $user = Auth::user();
                $message = $this->messageForRecord((int) ($arguments['message'] ?? 0));

                if (! $user instanceof User || ! $message instanceof WhatsappMessage || ! $this->canUseCustomerRecord()) {
                    $action->halt();
                }

                try {
                    app(WhatsappCustomerRecords::class)->fileMessage(
                        $message,
                        WhatsappRecordDocumentType::from((string) $data['type']),
                        filled($data['whatsapp_record_patient_id'] ?? null) ? (int) $data['whatsapp_record_patient_id'] : null,
                        $user,
                        'chat',
                        collect($data)->only(['title', 'issued_at', 'valid_until', 'doctor_name', 'notes'])->all(),
                    );
                } catch (ValidationException $exception) {
                    Notification::make()->title('No se pudo guardar')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();
                    $action->halt();
                }

                Notification::make()->title('Guardado en el expediente')->success()->send();
                unset($this->customerRecordSummary, $this->filedMessages);
            });
    }

    /**
     * Agrega un paciente al expediente (alguien para quien compra el cliente).
     */
    public function recordPatientAction(): Action
    {
        return Action::make('recordPatient')
            ->label('Paciente')
            ->icon('heroicon-m-user-plus')
            ->size('sm')
            ->color('gray')
            ->visible(fn (): bool => $this->canUseCustomerRecord())
            ->modalHeading('Agregar paciente al expediente')
            ->modalDescription('Para quien compra el cliente: su mamá, un hijo… Sus alergias y tratamiento quedan a la vista del equipo.')
            ->modalSubmitActionLabel('Guardar paciente')
            ->modalWidth(Width::TwoExtraLarge)
            ->schema(WhatsappRecordForms::patientFields())
            ->action(function (array $data, Action $action): void {
                $user = Auth::user();
                $conversation = $this->selectedConversation;

                if (! $user instanceof User || ! $this->canUseCustomerRecord()) {
                    $action->halt();
                }

                $records = app(WhatsappCustomerRecords::class);
                $records->savePatient($records->forContact($conversation->contact, $user), $data, $user);

                Notification::make()->title('Paciente guardado en el expediente')->success()->send();
                unset($this->customerRecordSummary);
            });
    }

    /**
     * Sube un documento al expediente (por ejemplo, uno que el cliente mandó por otro medio).
     */
    public function uploadRecordDocumentAction(): Action
    {
        return Action::make('uploadRecordDocument')
            ->label('Documento')
            ->icon('heroicon-m-arrow-up-tray')
            ->size('sm')
            ->color('gray')
            ->visible(fn (): bool => $this->canUseCustomerRecord())
            ->modalHeading('Subir documento al expediente')
            ->modalSubmitActionLabel('Subir')
            ->modalWidth(Width::Large)
            ->schema(fn (): array => WhatsappRecordForms::documentFields(app(WhatsappCustomerRecords::class)->peek($this->selectedConversation?->contact), true))
            ->action(function (array $data, Action $action): void {
                $user = Auth::user();
                $conversation = $this->selectedConversation;

                if (! $user instanceof User || ! $this->canUseCustomerRecord()) {
                    $action->halt();
                }

                $records = app(WhatsappCustomerRecords::class);

                try {
                    $records->attachStoredFile(
                        $records->forContact($conversation->contact, $user),
                        (string) $data['file'],
                        $data['original_name'] ?? null,
                        WhatsappRecordDocumentType::from((string) $data['type']),
                        filled($data['whatsapp_record_patient_id'] ?? null) ? (int) $data['whatsapp_record_patient_id'] : null,
                        $user,
                        collect($data)->only(['title', 'issued_at', 'valid_until', 'doctor_name', 'notes'])->all(),
                    );
                } catch (ValidationException $exception) {
                    Notification::make()->title('No se pudo subir')->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();
                    $action->halt();
                }

                Notification::make()->title('Documento guardado en el expediente')->success()->send();
                unset($this->customerRecordSummary);
            });
    }

    private function messageForRecord(int $messageId): ?WhatsappMessage
    {
        $conversation = $this->selectedConversation;

        if ($conversation === null || $messageId <= 0) {
            return null;
        }

        return $conversation->messages->first(fn (WhatsappMessage $message): bool => (int) $message->getKey() === $messageId
            && $message->author === WhatsappMessageAuthor::Customer
            && $message->hasStoredMedia());
    }

    /**
     * @return Collection<int, WhatsappConversation>
     */
    #[Computed]
    public function conversations(): Collection
    {
        $query = WhatsappConversation::query()
            ->with(['contact', 'assignedUser:id,name', 'latestMessage.sentBy:id,name'])
            ->withUnreadCount();

        $this->applyFolder($query, $this->folder);

        $search = trim($this->search);

        if ($search !== '') {
            $digits = (string) preg_replace('/\D+/', '', $search);

            $query->whereHas('contact', function (Builder $contact) use ($search, $digits): void {
                $contact->where('full_name', 'like', '%'.$search.'%')
                    ->orWhere('profile_name', 'like', '%'.$search.'%')
                    ->when($digits !== '', fn (Builder $byDigits): Builder => $byDigits
                        ->orWhere('phone', 'like', '%'.ltrim($digits, '0').'%')
                        ->orWhere('document_number', 'like', '%'.$digits.'%'));
            });
        }

        return $query
            ->orderByRaw('CASE WHEN status IN (?, ?) THEN 0 ELSE 1 END', [
                WhatsappConversationStatus::NeedsAnalyst->value,
                WhatsappConversationStatus::PendingNextShift->value,
            ])
            ->orderByDesc('last_inbound_at')
            ->orderByDesc('id')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function folderCounts(): array
    {
        $counts = [];

        foreach (['por_atender', 'mios', 'en_gestion', 'asistente'] as $folder) {
            $query = WhatsappConversation::query();
            $this->applyFolder($query, $folder);
            $counts[$folder] = $query->count();
        }

        return $counts;
    }

    public function isMine(WhatsappConversation $conversation): bool
    {
        return $conversation->handled_by === WhatsappConversationHandler::Analyst
            && (int) $conversation->assigned_user_id === (int) Auth::id();
    }

    public function takeAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::take()->label('Tomar conversación'));
    }

    public function assignAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::assign());
    }

    public function returnToAgentAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::returnToAgent()->label('Devolver a '.WhatsappAgentSetting::current()->agentDisplayName()));
    }

    public function closeAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::close()->label('Cerrar sin pedido'));
    }

    /**
     * Historial del caso: quién lo vio, lo tomó, lo rechazó o lo derivó (bitácora de la bandeja).
     */
    public function historyAction(): Action
    {
        return $this->forSelected(
            Action::make('history')
                ->label('Historial')
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->modalHeading('Historial del caso')
                ->modalDescription('Quién vio el aviso, quién tomó el caso, a quién se lo derivaron y quién lo rechazó.')
                ->modalWidth(Width::TwoExtraLarge)
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Cerrar')
                ->modalContent(fn (?WhatsappConversation $record) => view('filament.whatsapp-conversations.history', [
                    'events' => $record instanceof WhatsappConversation
                        ? $record->events()->with(['user:id,name', 'targetUser:id,name'])->latest('created_at')->latest('id')->limit(200)->get()
                        : collect(),
                ]))
        );
    }

    public function convertToPickupAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::convertToPickup());
    }

    public function convertToDeliveryAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::convertToDelivery()->label('Delivery'));
    }

    public function registerCustomerAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::registerCustomer());
    }

    public function editItemsAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::editItems());
    }

    public function editDeliveryAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::editDelivery());
    }

    public function validatePrescriptionsAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::validatePrescriptions()->button()->color('primary')->label('Marcar como validados'));
    }

    public function conciliatePagoMovilAction(): Action
    {
        return $this->forSelected(WhatsappConversationActions::conciliatePagoMovil());
    }

    private function forSelected(Action $action): Action
    {
        return $action
            ->record(fn (): ?WhatsappConversation => $this->selectedConversation)
            ->after(function (): void {
                unset($this->selectedConversation, $this->conversations, $this->folderCounts);
            });
    }

    /**
     * @param  Builder<WhatsappConversation>  $query
     */
    private function applyFolder(Builder $query, string $folder): void
    {
        match ($folder) {
            'por_atender' => $query->awaitingAnalyst(),
            'mios' => $query->open()
                ->where('handled_by', WhatsappConversationHandler::Analyst->value)
                ->where('assigned_user_id', Auth::id()),
            'en_gestion' => $query->where('status', WhatsappConversationStatus::InProgress->value),
            'asistente' => $query->where('status', WhatsappConversationStatus::Bot->value),
            'cerradas' => $query->whereIn('status', [WhatsappConversationStatus::Converted->value, WhatsappConversationStatus::Closed->value]),
            default => $query->open(),
        };
    }
}
