<?php

namespace App\Services\WhatsappAgent;

use App\Enums\WhatsappConversationEventType;
use App\Enums\WhatsappConversationStatus;
use App\Enums\WhatsappMessageAuthor;
use App\Enums\WhatsappMessageType;
use App\Filament\Resources\WhatsappConversations\WhatsappConversationResource;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappConversationEvent;
use App\Models\WhatsappMessage;
use App\Services\Audit\AuditLogger;
use App\Support\WhatsappAgent\WhatsappAnalystSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aviso emergente «Llegó una conversación» de la bandeja WhatsApp: qué casos ve cada analista y las
 * acciones del aviso (tomar, rechazar, derivar, cerrar el aviso). Todo queda en la bitácora
 * ({@see WhatsappConversationEvent}) y esa misma bitácora decide lo que ya rechazó o pospuso cada uno.
 *
 * - Lo ven quienes atienden la bandeja (mismo criterio que la campana: {@see WhatsappAnalystNotifier::inboxUsers()}).
 * - Muestra los casos que esperan analista sin dueño y los que un compañero le derivó.
 * - «Rechazar» saca el caso solo para quien rechaza (en esta llegada); sigue disponible para los demás.
 * - «Cerrar» lo pospone {@see SNOOZE_SECONDS} segundos para ese analista.
 */
final class WhatsappIncomingCases
{
    public const SNOOZE_SECONDS = 120;

    public const MAX_ITEMS = 5;

    public function __construct(
        private readonly WhatsappConversationWorkflow $workflow,
        private readonly WhatsappAnalystNotifier $notifier,
    ) {}

    public static function receives(?User $user): bool
    {
        return $user instanceof User
            && ! $user->isDeliveryUser()
            && ! $user->isAdministrator()
            && $user->canAccessFarmaadminMenuKey(WhatsappAnalystNotifier::MENU_KEY);
    }

    /**
     * Compañeros a los que se puede derivar un caso (atienden la bandeja), sin el propio analista.
     *
     * @return Collection<int, User>
     */
    public function colleagues(User $user): Collection
    {
        return $this->notifier->inboxUsers()
            ->reject(fn (User $colleague): bool => (int) $colleague->getKey() === (int) $user->getKey())
            ->sortBy('name')
            ->values();
    }

    /**
     * Casos que esperan a este analista: primero los que le derivaron, luego del que más espera al que menos.
     *
     * @return array{items: list<array<string, mixed>>, total: int, wake_at: ?int}
     */
    public function pendingFor(User $user, ?Carbon $now = null): array
    {
        if (! self::receives($user)) {
            return ['items' => [], 'total' => 0, 'wake_at' => null];
        }

        $now ??= Carbon::now();
        $userId = (int) $user->getKey();

        $conversations = WhatsappConversation::query()
            ->with('contact')
            ->whereIn('status', $this->awaitingStatuses($now))
            ->where(fn ($query) => $query->whereNull('assigned_user_id')->orWhere('assigned_user_id', $userId))
            ->orderByRaw('CASE WHEN assigned_user_id = ? THEN 0 ELSE 1 END', [$userId])
            ->orderByRaw('COALESCE(escalated_at, updated_at)')
            ->orderBy('id')
            ->limit(60)
            ->get();

        if ($conversations->isEmpty()) {
            return ['items' => [], 'total' => 0, 'wake_at' => null];
        }

        $events = WhatsappConversationEvent::query()
            ->where('user_id', $userId)
            ->whereIn('whatsapp_conversation_id', $conversations->modelKeys())
            ->whereIn('event', [WhatsappConversationEventType::Declined->value, WhatsappConversationEventType::Dismissed->value, WhatsappConversationEventType::Derived->value])
            ->where('created_at', '>=', $conversations->min(fn (WhatsappConversation $conversation): Carbon => $this->roundStart($conversation))->copy()->subSecond())
            ->get(['whatsapp_conversation_id', 'event', 'created_at'])
            ->groupBy('whatsapp_conversation_id');

        $derivations = $this->derivations($conversations->filter(fn (WhatsappConversation $conversation): bool => (int) $conversation->assigned_user_id === $userId)->modelKeys(), $userId);
        $wakeAt = null;
        $visible = $conversations->filter(function (WhatsappConversation $conversation) use ($events, $userId, $now, $derivations, &$wakeAt): bool {
            $since = $this->noticeStart($conversation, $derivations);
            $mine = collect($events->get($conversation->getKey(), []))
                ->filter(fn (WhatsappConversationEvent $event): bool => $event->created_at->greaterThanOrEqualTo($since));
            $derivedToMe = (int) $conversation->assigned_user_id === $userId;

            if (! $derivedToMe && $mine->contains(fn (WhatsappConversationEvent $event): bool => $event->event === WhatsappConversationEventType::Declined)) {
                return false;
            }

            $lastDismissed = $mine->where('event', WhatsappConversationEventType::Dismissed)->max('created_at');

            if ($lastDismissed instanceof CarbonInterface) {
                $until = $lastDismissed->copy()->addSeconds(self::SNOOZE_SECONDS);

                if ($until->greaterThan($now)) {
                    $wakeAt = $wakeAt === null ? $until->getTimestamp() : min($wakeAt, $until->getTimestamp());

                    return false;
                }
            }

            return true;
        })->values();

        $shown = $visible->take(self::MAX_ITEMS);

        return [
            'items' => $shown->map(fn (WhatsappConversation $conversation): array => $this->item($conversation, $userId, $derivations, $now))->all(),
            'total' => $visible->count(),
            'wake_at' => $wakeAt,
        ];
    }

    /**
     * Registra una vez por analista y llegada que el aviso se le mostró.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function markShown(User $user, array $items): void
    {
        foreach ($items as $item) {
            $id = (int) ($item['id'] ?? 0);

            if ($id <= 0) {
                continue;
            }

            WhatsappConversationEventLogger::record(
                $id,
                WhatsappConversationEventType::Shown,
                $user,
                'modal',
                meta: ['kind' => $item['kind'] ?? null],
                dedupeKey: 'shown:'.$id.':'.$user->getKey().':'.($item['kind'] ?? 'new').':'.($item['round'] ?? '0'),
            );
        }
    }

    /**
     * «Tomar caso». Con bloqueo de fila: si dos analistas pulsan a la vez, solo uno lo toma.
     *
     * @return array{ok: bool, reason?: string, by?: string}
     */
    public function claim(int $conversationId, User $user): array
    {
        return DB::transaction(function () use ($conversationId, $user): array {
            $conversation = WhatsappConversation::query()->with('contact')->lockForUpdate()->find($conversationId);

            if (! $conversation instanceof WhatsappConversation || ! $conversation->isOpen()) {
                return ['ok' => false, 'reason' => 'gone'];
            }

            $assigned = $conversation->assigned_user_id !== null ? (int) $conversation->assigned_user_id : null;
            $userId = (int) $user->getKey();

            if ($conversation->status === WhatsappConversationStatus::InProgress && $assigned === $userId) {
                return ['ok' => true];
            }

            if (! $this->isAwaiting($conversation) || ($assigned !== null && $assigned !== $userId)) {
                return ['ok' => false, 'reason' => 'taken', 'by' => (string) ($conversation->assignedUser?->name ?? 'Un compañero')];
            }

            $this->workflow->take($conversation, $user, 'modal');

            return ['ok' => true];
        });
    }

    /**
     * «Rechazar»: el analista no atiende este caso. Sigue disponible para los demás; si se lo habían
     * derivado, vuelve a la cola de todos.
     *
     * @throws ValidationException
     */
    public function decline(int $conversationId, User $user, string $reason): void
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['declineReason' => 'Escriba por qué no puede atender el caso (mínimo 3 caracteres).']);
        }

        DB::transaction(function () use ($conversationId, $user, $reason): void {
            $conversation = $this->lockedAwaiting($conversationId, $user);
            $userId = (int) $user->getKey();
            $wasDerivedToMe = (int) $conversation->assigned_user_id === $userId;

            if ($wasDerivedToMe) {
                $conversation->forceFill(['assigned_user_id' => null])->save();
            }

            WhatsappConversationEventLogger::record($conversation->getKey(), WhatsappConversationEventType::Declined, $user, 'modal', reason: $reason, meta: ['derived_to_me' => $wasDerivedToMe]);
            $this->systemNote($conversation, $user->name.' rechazó el caso'.($wasDerivedToMe ? ' que le derivaron' : '').': '.mb_substr($reason, 0, 300));
            $this->audit('whatsapp_conversation_declined', 'WhatsApp · Caso rechazado por '.$user->name, $conversation, $user, ['reason' => $reason]);

            $this->flagIfEveryoneDeclined($conversation);
        });
    }

    /**
     * «Derivar a un compañero»: el caso queda esperando a ese analista, que recibe el aviso y decide si lo toma.
     *
     * @throws ValidationException
     */
    public function derive(int $conversationId, User $user, int $targetUserId, ?string $note = null): User
    {
        $target = $this->colleagues($user)->firstWhere('id', $targetUserId);

        if (! $target instanceof User) {
            throw ValidationException::withMessages(['deriveTo' => 'Elija un compañero que atienda la bandeja de WhatsApp.']);
        }

        DB::transaction(function () use ($conversationId, $user, $target, $note): void {
            $conversation = $this->lockedAwaiting($conversationId, $user);
            $note = filled($note) ? mb_substr(trim((string) $note), 0, 500) : null;

            $conversation->forceFill(['assigned_user_id' => $target->getKey()])->save();

            WhatsappConversationEventLogger::record($conversation->getKey(), WhatsappConversationEventType::Derived, $user, 'modal', (int) $target->getKey(), $note);
            $this->systemNote($conversation, $user->name.' derivó el caso a '.$target->name.'.'.($note !== null ? ' Nota: '.$note : ''));
            $this->audit('whatsapp_conversation_derived', 'WhatsApp · Caso derivado a '.$target->name, $conversation, $user, ['target_user_id' => $target->getKey(), 'note' => $note]);
            $this->notifier->conversationDerived($conversation, $target, $user, $note);
        });

        return $target;
    }

    /**
     * «Cerrar»: el analista cierra el aviso sin atender. Vuelve en {@see SNOOZE_SECONDS} si nadie lo tomó.
     *
     * @param  list<int|string>  $conversationIds
     */
    public function dismiss(User $user, array $conversationIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $conversationIds), fn (int $id): bool => $id > 0)));

        foreach (array_slice($ids, 0, self::MAX_ITEMS) as $id) {
            WhatsappConversationEventLogger::record($id, WhatsappConversationEventType::Dismissed, $user, 'modal');
        }
    }

    /**
     * Estados que el aviso considera «esperando analista». Lo que llegó fuera de horario aparece al abrir la jornada.
     *
     * @return list<string>
     */
    public function awaitingStatuses(?Carbon $now = null): array
    {
        $statuses = [WhatsappConversationStatus::NeedsAnalyst->value];

        if (WhatsappAnalystSchedule::current()->isWithinHours($now)) {
            $statuses[] = WhatsappConversationStatus::PendingNextShift->value;
        }

        return $statuses;
    }

    /**
     * Desde cuándo cuenta la llegada actual del caso: un rechazo de una llegada anterior no lo oculta.
     */
    public function roundStart(WhatsappConversation $conversation): Carbon
    {
        return Carbon::parse($conversation->escalated_at ?? $conversation->created_at ?? now());
    }

    private function isAwaiting(WhatsappConversation $conversation): bool
    {
        return in_array($conversation->status, WhatsappConversationStatus::awaitingAnalyst(), true);
    }

    /**
     * @throws ValidationException
     */
    private function lockedAwaiting(int $conversationId, User $user): WhatsappConversation
    {
        $conversation = WhatsappConversation::query()->with('contact')->lockForUpdate()->find($conversationId);

        if (! $conversation instanceof WhatsappConversation || ! $conversation->isOpen() || ! $this->isAwaiting($conversation)) {
            throw ValidationException::withMessages(['conversation' => 'Este caso ya lo tomó alguien, se cerró o volvió al asistente.']);
        }

        $assigned = $conversation->assigned_user_id !== null ? (int) $conversation->assigned_user_id : null;

        if ($assigned !== null && $assigned !== (int) $user->getKey()) {
            throw ValidationException::withMessages(['conversation' => 'Este caso ya está derivado a otro analista.']);
        }

        return $conversation;
    }

    private function flagIfEveryoneDeclined(WhatsappConversation $conversation): void
    {
        if ($conversation->assigned_user_id !== null) {
            return;
        }

        $analysts = $this->notifier->inboxUsers()->modelKeys();

        if ($analysts === []) {
            return;
        }

        $declined = WhatsappConversationEvent::query()
            ->where('whatsapp_conversation_id', $conversation->getKey())
            ->where('event', WhatsappConversationEventType::Declined->value)
            ->where('created_at', '>=', $this->roundStart($conversation)->copy()->subSecond())
            ->whereIn('user_id', $analysts)
            ->distinct()
            ->count('user_id');

        if ($declined < count($analysts)) {
            return;
        }

        $logged = WhatsappConversationEventLogger::record(
            $conversation->getKey(),
            WhatsappConversationEventType::AllDeclined,
            null,
            'sistema',
            dedupeKey: 'all-declined:'.$conversation->getKey().':'.$this->roundStart($conversation)->getTimestamp(),
        );

        if ($logged) {
            $this->systemNote($conversation, 'Todos los analistas rechazaron este caso. Un supervisor debe asignarlo.');
            $this->notifier->allAnalystsDeclined($conversation);
        }
    }

    /**
     * Última derivación de cada caso a este analista: quién y cuándo. Desde ese momento cuenta su aviso
     * (un «cerrar» o un rechazo anterior a la derivación no lo oculta).
     *
     * @param  list<int>  $conversationIds
     * @return array<int, array{by: string, at: CarbonInterface}>
     */
    private function derivations(array $conversationIds, int $userId): array
    {
        if ($conversationIds === []) {
            return [];
        }

        return WhatsappConversationEvent::query()
            ->with('user:id,name')
            ->whereIn('whatsapp_conversation_id', $conversationIds)
            ->where('event', WhatsappConversationEventType::Derived->value)
            ->where('target_user_id', $userId)
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (WhatsappConversationEvent $event): array => [$event->whatsapp_conversation_id => [
                'by' => (string) ($event->user?->name ?? 'Un compañero'),
                'at' => $event->created_at,
            ]])
            ->all();
    }

    /**
     * Desde cuándo cuenta el aviso de este analista: la llegada del caso o, si se lo derivaron, la derivación.
     *
     * @param  array<int, array{by: string, at: CarbonInterface}>  $derivations
     */
    private function noticeStart(WhatsappConversation $conversation, array $derivations): CarbonInterface
    {
        $start = $this->roundStart($conversation);
        $derivedAt = $derivations[$conversation->getKey()]['at'] ?? null;

        return $derivedAt instanceof CarbonInterface && $derivedAt->greaterThan($start) ? $derivedAt : $start;
    }

    /**
     * @param  array<int, array{by: string, at: CarbonInterface}>  $derivations
     * @return array<string, mixed>
     */
    private function item(WhatsappConversation $conversation, int $userId, array $derivations, Carbon $now): array
    {
        $contact = $conversation->contact;
        $derived = (int) $conversation->assigned_user_id === $userId;
        $state = $conversation->state ?? [];
        $reason = trim((string) $conversation->escalation_reason);
        $summary = trim((string) $conversation->summary);
        $since = $this->roundStart($conversation);
        $name = $contact?->displayName() ?? 'Cliente';

        return [
            'id' => (int) $conversation->getKey(),
            'kind' => $derived ? 'derived' : 'new',
            'title' => $derived ? 'Le derivaron una conversación' : 'Llegó una conversación',
            'by' => $derived ? ($derivations[$conversation->getKey()]['by'] ?? null) : null,
            'name' => $name,
            'initials' => $this->initials($name),
            'phone' => $contact?->phone ? '+'.ltrim((string) preg_replace('/\D+/', '', (string) $contact->phone), '0') : null,
            'document' => filled($contact?->document_number) ? ($contact->document_type ?? 'V').'-'.$contact->document_number : null,
            'reason' => $reason !== '' ? mb_strimwidth($reason, 0, 220, '…') : null,
            'summary' => $summary !== '' ? mb_strimwidth($summary, 0, 400, '…') : null,
            'origin' => ($state[WhatsappConversation::AGENT_LOCK_KEY] ?? null) === ExternalWhatsappHandoffReceiver::SOURCE ? 'Sol2 · Tu Dr. En Casa' : 'Asistente de Farmadoc',
            'reference' => $state['sol2_reference'] ?? null,
            'off_hours' => (bool) $conversation->escalated_off_hours,
            'since' => $since->diffForHumans($now, ['parts' => 1, 'short' => false, 'syntax' => Carbon::DIFF_RELATIVE_TO_NOW]),
            'since_ts' => $since->getTimestamp(),
            'round' => $this->noticeStart($conversation, $derivations)->getTimestamp(),
            'url' => WhatsappConversationResource::getUrl('index', ['conversacion' => $conversation->getKey()], panel: 'farmaadmin'),
        ];
    }

    private function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim($name)) ?: []));
        $letters = '';

        foreach (array_slice($words, 0, 2) as $word) {
            $letters .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        return $letters !== '' ? $letters : '?';
    }

    private function systemNote(WhatsappConversation $conversation, string $text): void
    {
        WhatsappMessage::query()->create([
            'whatsapp_conversation_id' => $conversation->getKey(),
            'author' => WhatsappMessageAuthor::System,
            'type' => WhatsappMessageType::Text,
            'body' => $text,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(string $event, string $description, WhatsappConversation $conversation, User $user, array $extra = []): void
    {
        AuditLogger::record(
            $event,
            $description,
            WhatsappConversation::class,
            $conversation->getKey(),
            $conversation->contact?->displayName(),
            ['module' => 'whatsapp_agent', ...$extra],
            user: $user,
        );
    }
}
