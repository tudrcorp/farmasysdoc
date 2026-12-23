<?php

namespace App\Livewire\Filament;

use App\Filament\Resources\WhatsappConversations\WhatsappConversationResource;
use App\Models\User;
use App\Services\WhatsappAgent\WhatsappIncomingCases;
use App\Support\WhatsappAgent\WhatsappInboxPulse;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Aviso emergente «Llegó una conversación» de la bandeja WhatsApp. Vive en todas las páginas del panel
 * farmaadmin para quien atiende la bandeja: fondo oscurecido, sonido y los datos del caso con las acciones
 * Tomar, Rechazar, Derivar a un compañero y Cerrar. Cada acción queda en la bitácora.
 *
 * Cada sondeo lee solo el contador {@see WhatsappInboxPulse}; consulta la base cuando cambia, cuando vence
 * un aviso cerrado o cada {@see FULL_CHECK_SECONDS} segundos.
 */
class WhatsappIncomingConversationModal extends Component
{
    public const POLL_SECONDS = 5;

    public const FULL_CHECK_SECONDS = 30;

    public const SOUND_EVENT = 'farmadoc-whatsapp-incoming';

    /**
     * @var list<array<string, mixed>>
     */
    #[Locked]
    public array $items = [];

    #[Locked]
    public int $total = 0;

    #[Locked]
    public bool $loaded = false;

    #[Locked]
    public ?string $pulse = null;

    #[Locked]
    public int $checkedAt = 0;

    #[Locked]
    public ?int $wakeAt = null;

    /**
     * Casos que ya sonaron en esta pestaña: si vuelven tras «Cerrar», no repiten el sonido de llegada.
     *
     * @var list<string>
     */
    #[Locked]
    public array $announced = [];

    #[Locked]
    public ?int $currentId = null;

    /** '' (botones), 'decline' (motivo del rechazo) o 'derive' (elegir compañero). */
    public string $mode = '';

    public string $declineReason = '';

    public ?int $deriveTo = null;

    public string $deriveNote = '';

    public function mount(): void
    {
        $user = $this->user();

        if ($user !== null) {
            $this->pulse = WhatsappInboxPulse::current();
            $this->checkedAt = time();
            $this->load($user, announce: true);
        }
    }

    public function refresh(): void
    {
        $user = $this->user();

        if ($user === null) {
            $this->skipRender();

            return;
        }

        $pulse = WhatsappInboxPulse::current();
        $now = time();
        $wakeDue = $this->wakeAt !== null && $now >= $this->wakeAt;

        if ($this->loaded && $pulse !== null && $pulse === $this->pulse && ! $wakeDue && $now - $this->checkedAt < self::FULL_CHECK_SECONDS) {
            $this->skipRender();

            return;
        }

        $this->pulse = $pulse;
        $this->checkedAt = $now;
        $before = $this->signature();
        $this->load($user, announce: true);

        if ($before === $this->signature()) {
            $this->skipRender();
        }
    }

    /**
     * Elige cuál de los casos en espera ver en el aviso.
     */
    public function focus(int $conversationId): void
    {
        if (in_array($conversationId, array_column($this->items, 'id'), true)) {
            $this->currentId = $conversationId;
            $this->resetForms();
        }
    }

    public function take(int $conversationId): void
    {
        $user = $this->user();

        if ($user === null || ! $this->listed($conversationId)) {
            return;
        }

        $result = app(WhatsappIncomingCases::class)->claim($conversationId, $user);

        if ($result['ok'] !== true) {
            Notification::make()
                ->title(match ($result['reason'] ?? '') {
                    'taken' => ($result['by'] ?? 'Un compañero').' ya tomó este caso',
                    'derived' => 'Este caso está derivado a '.($result['by'] ?? 'otro analista'),
                    default => 'Este caso ya no está disponible',
                })
                ->body(match ($result['reason'] ?? '') {
                    'taken' => 'Ya lo está atendiendo otro analista.',
                    'derived' => 'Si no lo toma en unos minutos, vuelve a aparecer para todos.',
                    default => 'Se cerró o volvió al asistente.',
                })
                ->warning()
                ->send();
            $this->load($user, announce: false);

            return;
        }

        Notification::make()
            ->title('Caso tomado')
            ->body('Desde ahora usted responde al cliente; el asistente deja de escribir en esta conversación.')
            ->success()
            ->send();

        $this->items = [];
        $this->total = 0;
        $this->dispatch('farmadoc-whatsapp-incoming-closed');
        $this->redirect(WhatsappConversationResource::getUrl('index', ['conversacion' => $conversationId], panel: 'farmaadmin'), navigate: true);
    }

    public function startDecline(): void
    {
        $this->mode = 'decline';
        $this->resetErrorBag();
    }

    public function decline(int $conversationId): void
    {
        $user = $this->user();

        if ($user === null || ! $this->listed($conversationId)) {
            return;
        }

        $this->validate(
            ['declineReason' => ['required', 'string', 'min:3', 'max:500']],
            [
                'declineReason.required' => 'Escriba por qué no puede atender el caso.',
                'declineReason.min' => 'Escriba por qué no puede atender el caso (mínimo 3 caracteres).',
                'declineReason.max' => 'El motivo admite hasta 500 caracteres.',
            ],
        );

        if (! $this->guard(fn () => app(WhatsappIncomingCases::class)->decline($conversationId, $user, $this->declineReason), $user)) {
            return;
        }

        Notification::make()->title('Caso rechazado')->body('Sigue disponible para sus compañeros. Su motivo quedó registrado.')->success()->send();
        $this->afterAction($user);
    }

    public function startDerive(): void
    {
        $this->mode = 'derive';
        $this->resetErrorBag();
    }

    public function derive(int $conversationId): void
    {
        $user = $this->user();

        if ($user === null || ! $this->listed($conversationId)) {
            return;
        }

        $this->validate(
            ['deriveTo' => ['required', 'integer'], 'deriveNote' => ['nullable', 'string', 'max:500']],
            ['deriveTo.required' => 'Elija a qué compañero le pasa el caso.', 'deriveNote.max' => 'La nota admite hasta 500 caracteres.'],
        );

        $target = null;

        if (! $this->guard(function () use ($conversationId, $user, &$target): void {
            $target = app(WhatsappIncomingCases::class)->derive($conversationId, $user, (int) $this->deriveTo, $this->deriveNote);
        }, $user)) {
            return;
        }

        Notification::make()->title('Caso derivado a '.$target?->name)->body('Le llegó el aviso. Si no lo toma, puede rechazarlo y vuelve a la cola de todos.')->success()->send();
        $this->afterAction($user);
    }

    public function cancelForm(): void
    {
        $this->resetForms();
    }

    /**
     * «Cerrar»: oculta el aviso sin atender. Queda registrado y vuelve en 2 minutos si nadie lo toma.
     */
    public function dismiss(): void
    {
        $user = $this->user();

        if ($user === null) {
            return;
        }

        app(WhatsappIncomingCases::class)->dismiss($user, array_column($this->items, 'id'));
        $this->afterAction($user);
    }

    public function render(): View
    {
        $current = collect($this->items)->firstWhere('id', $this->currentId) ?? ($this->items[0] ?? null);
        $user = $this->user();

        return view('livewire.filament.whatsapp-incoming-conversation-modal', [
            'current' => $current,
            'others' => array_values(array_filter($this->items, fn (array $item): bool => $current === null || $item['id'] !== $current['id'])),
            'more' => max(0, $this->total - count($this->items)),
            'colleagues' => $this->mode === 'derive' && $user !== null
                ? app(WhatsappIncomingCases::class)->colleagues($user)->pluck('name', 'id')->all()
                : [],
            'pollSeconds' => self::POLL_SECONDS,
            'soundEvent' => self::SOUND_EVENT,
            'snoozeMinutes' => (int) round(WhatsappIncomingCases::SNOOZE_SECONDS / 60),
        ]);
    }

    private function load(User $user, bool $announce): void
    {
        $service = app(WhatsappIncomingCases::class);
        $pending = $service->pendingFor($user);
        $this->items = $pending['items'];
        $this->total = $pending['total'];
        $this->wakeAt = $pending['wake_at'];
        $this->loaded = true;

        $ids = array_column($this->items, 'id');

        if ($this->currentId === null || ! in_array($this->currentId, $ids, true)) {
            $this->currentId = $ids[0] ?? null;
            $this->resetForms();
        }

        $freshItems = array_values(array_filter($this->items, fn (array $item): bool => ! in_array($this->announceKey($item), $this->announced, true)));

        if ($freshItems === []) {
            return;
        }

        $service->markShown($user, $freshItems);
        $this->announced = array_slice([...$this->announced, ...array_map(fn (array $item): string => $this->announceKey($item), $freshItems)], -200);

        if ($announce) {
            $this->dispatch(self::SOUND_EVENT, ids: array_column($freshItems, 'id'));
        }
    }

    private function afterAction(User $user): void
    {
        $this->resetForms();
        $this->pulse = WhatsappInboxPulse::current();
        $this->checkedAt = time();
        $this->load($user, announce: false);
    }

    private function guard(callable $operation, User $user): bool
    {
        try {
            $operation();

            return true;
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (isset($errors['declineReason']) || isset($errors['deriveTo'])) {
                $this->setErrorBag($errors);

                return false;
            }

            Notification::make()
                ->title('No se pudo completar')
                ->body(collect($errors)->flatten()->implode(' '))
                ->warning()
                ->send();
            $this->resetForms();
            $this->load($user, announce: false);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function announceKey(array $item): string
    {
        return $item['id'].':'.$item['kind'].':'.$item['round'];
    }

    private function listed(int $conversationId): bool
    {
        return in_array($conversationId, array_column($this->items, 'id'), true);
    }

    private function resetForms(): void
    {
        $this->mode = '';
        $this->declineReason = '';
        $this->deriveTo = null;
        $this->deriveNote = '';
        $this->resetErrorBag();
    }

    private function signature(): string
    {
        return md5((string) json_encode([array_map(fn (array $item): array => [$item['id'], $item['kind'], $item['by']], $this->items), $this->total]));
    }

    private function user(): ?User
    {
        $user = Auth::user();

        return WhatsappIncomingCases::receives($user instanceof User ? $user : null) ? $user : null;
    }
}
