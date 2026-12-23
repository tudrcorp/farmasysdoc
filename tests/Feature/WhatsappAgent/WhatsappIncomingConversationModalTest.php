<?php

use App\Enums\WhatsappConversationEventType;
use App\Enums\WhatsappConversationStatus;
use App\Livewire\Filament\WhatsappIncomingConversationModal;
use App\Models\Rol;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappConversationEvent;
use App\Services\WhatsappAgent\WhatsappIncomingCases;
use App\Support\Filament\FarmaadminMenuAccessCatalog;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use App\Enums\WhatsappConversationHandler;
use App\Support\WhatsappAgent\WhatsappInboxAnalysts;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Aviso emergente de caso entrante de la bandeja WhatsApp (23/12/2026): lo ven quienes atienden la
 * bandeja, permite tomar, rechazar, derivar y cerrar, y cada acción queda en la bitácora.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('farmaadmin');
    Rol::query()->create(['name' => 'ANALISTA WHATSAPP', 'is_active' => true, 'allowed_menu_items' => ['whatsapp_inbox']]);
    Rol::query()->create(['name' => 'CAJERO', 'is_active' => true, 'allowed_menu_items' => ['sales']]);

    $this->ana = User::factory()->create(['name' => 'Ana Analista', 'roles' => ['ANALISTA WHATSAPP']]);
    $this->beto = User::factory()->create(['name' => 'Beto Analista', 'roles' => ['ANALISTA WHATSAPP']]);
    $this->cajero = User::factory()->create(['name' => 'Carla Cajera', 'roles' => ['CAJERO']]);
    $this->service = app(WhatsappIncomingCases::class);
    WhatsappInboxAnalysts::forget();

    // Los dos analistas están conectados (sesión activa): pueden recibir derivaciones.
    foreach ([$this->ana, $this->beto] as $analyst) {
        DB::table('sessions')->insert(['id' => 'qa-'.$analyst->getKey(), 'user_id' => $analyst->getKey(), 'payload' => '', 'last_activity' => now()->getTimestamp()]);
    }
});

function incomingIds(array $pending): array
{
    return array_column($pending['items'], 'id');
}

test('el aviso lo ven solo quienes atienden la bandeja y muestra el caso que espera analista', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();

    expect(WhatsappIncomingCases::receives($this->ana))->toBeTrue()
        ->and(WhatsappIncomingCases::receives($this->cajero))->toBeFalse()
        ->and(incomingIds($this->service->pendingFor($this->ana)))->toContain($conversation->getKey())
        ->and(incomingIds($this->service->pendingFor($this->cajero)))->toBe([]);
});

test('tomar el caso lo asigna, lo saca del aviso de todos y queda en la bitácora', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();

    $result = $this->service->claim($conversation->getKey(), $this->ana);
    $conversation->refresh();

    expect($result['ok'])->toBeTrue()
        ->and($conversation->status)->toBe(WhatsappConversationStatus::InProgress)
        ->and((int) $conversation->assigned_user_id)->toBe($this->ana->getKey())
        ->and(incomingIds($this->service->pendingFor($this->beto)))->not->toContain($conversation->getKey())
        ->and(WhatsappConversationEvent::query()->where('event', WhatsappConversationEventType::Taken->value)->where('user_id', $this->ana->getKey())->exists())->toBeTrue();
});

test('si otro ya tomó el caso, tomarlo avisa quién lo tiene', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();
    $this->service->claim($conversation->getKey(), $this->ana);

    $result = $this->service->claim($conversation->getKey(), $this->beto);

    expect($result['ok'])->toBeFalse()
        ->and($result['reason'])->toBe('taken')
        ->and($result['by'])->toBe('Ana Analista');
});

test('rechazar exige motivo, lo oculta solo para quien rechaza y registra el motivo', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();

    expect(fn () => $this->service->decline($conversation->getKey(), $this->ana, ''))->toThrow(ValidationException::class);

    $this->service->decline($conversation->getKey(), $this->ana, 'Estoy en caja con un pedido urgente');

    expect(incomingIds($this->service->pendingFor($this->ana)))->not->toContain($conversation->getKey())
        ->and(incomingIds($this->service->pendingFor($this->beto)))->toContain($conversation->getKey())
        ->and(WhatsappConversationEvent::query()->where('event', WhatsappConversationEventType::Declined->value)->value('reason'))->toBe('Estoy en caja con un pedido urgente');
});

test('si todos los analistas rechazan, queda marcado como rechazado por todos', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();

    $this->service->decline($conversation->getKey(), $this->ana, 'No puedo ahora');
    $this->service->decline($conversation->getKey(), $this->beto, 'Tampoco puedo');

    expect(WhatsappConversationEvent::query()->where('event', WhatsappConversationEventType::AllDeclined->value)->count())->toBe(1);
});

test('derivar se lo pasa a un compañero, que lo ve como derivado aunque antes hubiera cerrado el aviso', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();
    $this->service->dismiss($this->beto, [$conversation->getKey()]);

    $this->travel(5)->seconds();
    $target = $this->service->derive($conversation->getKey(), $this->ana, $this->beto->getKey(), 'Es cliente tuyo');
    $item = collect($this->service->pendingFor($this->beto)['items'])->firstWhere('id', $conversation->getKey());

    expect($target->is($this->beto))->toBeTrue()
        ->and($item)->not->toBeNull()
        ->and($item['kind'])->toBe('derived')
        ->and($item['by'])->toBe('Ana Analista')
        ->and(incomingIds($this->service->pendingFor($this->ana)))->not->toContain($conversation->getKey())
        ->and(WhatsappConversationEvent::query()->where('event', WhatsappConversationEventType::Derived->value)->value('target_user_id'))->toBe($this->beto->getKey());
});

test('no se puede derivar a alguien que no atiende la bandeja', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();

    expect(fn () => $this->service->derive($conversation->getKey(), $this->ana, $this->cajero->getKey()))->toThrow(ValidationException::class);
});

test('rechazar un caso derivado lo devuelve a la cola de todos', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();
    $this->service->derive($conversation->getKey(), $this->ana, $this->beto->getKey());

    $this->service->decline($conversation->getKey(), $this->beto, 'No conozco al cliente');

    expect($conversation->refresh()->assigned_user_id)->toBeNull()
        ->and(incomingIds($this->service->pendingFor($this->ana)))->toContain($conversation->getKey());
});

test('cerrar el aviso lo pospone dos minutos para ese analista y queda registrado', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();

    $this->service->dismiss($this->ana, [$conversation->getKey()]);

    expect(incomingIds($this->service->pendingFor($this->ana)))->not->toContain($conversation->getKey())
        ->and(WhatsappConversationEvent::query()->where('event', WhatsappConversationEventType::Dismissed->value)->count())->toBe(1);

    $this->travel(WhatsappIncomingCases::SNOOZE_SECONDS + 1)->seconds();

    expect(incomingIds($this->service->pendingFor($this->ana)))->toContain($conversation->getKey());
});

test('«se le mostró el aviso» se registra una sola vez por analista y llegada', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();
    $items = $this->service->pendingFor($this->ana)['items'];

    $this->service->markShown($this->ana, $items);
    $this->service->markShown($this->ana, $items);

    expect(WhatsappConversationEvent::query()->where('whatsapp_conversation_id', $conversation->getKey())->where('event', WhatsappConversationEventType::Shown->value)->count())->toBe(1);
});

test('la bitácora no se edita ni se borra', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();
    $this->service->dismiss($this->ana, [$conversation->getKey()]);
    $event = WhatsappConversationEvent::query()->firstOrFail();

    expect(fn () => $event->update(['reason' => 'otro']))->toThrow(LogicException::class)
        ->and(fn () => $event->delete())->toThrow(LogicException::class);
});

test('el componente muestra los botones, suena al llegar y rechaza con motivo', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();

    Livewire::actingAs($this->ana)
        ->test(WhatsappIncomingConversationModal::class)
        ->assertSee('Llegó una conversación')
        ->assertSee('Tomar caso')
        ->assertSee('Derivar a un compañero')
        ->assertSee('Rechazar')
        ->assertSee('Cerrar aviso')
        ->assertDispatched(WhatsappIncomingConversationModal::SOUND_EVENT)
        ->call('startDecline')
        ->call('decline', $conversation->getKey())
        ->assertHasErrors(['declineReason'])
        ->set('declineReason', 'Estoy en inventario')
        ->call('decline', $conversation->getKey())
        ->assertHasNoErrors()
        ->assertDontSee('Tomar caso');
});

test('la bitácora se puede asignar por rol desde el catálogo de menú', function (): void {
    expect(FarmaadminMenuAccessCatalog::resolveMenuKeyByRouteName('filament.farmaadmin.resources.whatsapp-conversation-events.index'))->toBe('whatsapp_inbox_log')
        ->and(FarmaadminMenuAccessCatalog::resolveMenuKeyByRouteName('filament.farmaadmin.resources.whatsapp-conversations.index'))->toBe('whatsapp_inbox');
});

test('un cajero con un rol de permisos «todo» (VENTAS) no recibe la modal', function (): void {
    Rol::query()->create(['name' => 'VENTAS', 'is_active' => true, 'allowed_menu_items' => null]);
    $vendedor = User::factory()->create(['roles' => ['VENTAS']]);
    WhatsappInboxAnalysts::forget();

    expect($vendedor->canAccessFarmaadminMenuKey('whatsapp_inbox'))->toBeTrue()
        ->and(WhatsappIncomingCases::receives($vendedor))->toBeFalse();
});

test('un asignado que quedó de una atención anterior no oculta el caso a los demás', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create(['assigned_user_id' => $this->ana->getKey()]);

    expect(incomingIds($this->service->pendingFor($this->beto)))->toContain($conversation->getKey())
        ->and($this->service->claim($conversation->getKey(), $this->beto)['ok'])->toBeTrue();
});

test('si el compañero no actúa en 10 minutos, el caso derivado vuelve a verse para todos', function (): void {
    $conversation = WhatsappConversation::factory()->needsAnalyst()->create();
    $this->service->derive($conversation->getKey(), $this->ana, $this->beto->getKey());

    expect(incomingIds($this->service->pendingFor($this->ana)))->not->toContain($conversation->getKey())
        ->and($this->service->claim($conversation->getKey(), $this->ana)['reason'] ?? null)->toBe('derived');

    $this->travel(WhatsappIncomingCases::DERIVE_TIMEOUT_MINUTES + 1)->minutes();

    expect(incomingIds($this->service->pendingFor($this->ana)))->toContain($conversation->getKey());
});

test('al escalar de nuevo, la conversación llega sin el analista de la atención anterior', function (): void {
    $conversation = WhatsappConversation::factory()->create(['assigned_user_id' => $this->ana->getKey(), 'handled_by' => WhatsappConversationHandler::Agent]);

    app(App\Services\WhatsappAgent\WhatsappConversationEscalator::class)->escalate($conversation, 'Pide hablar con una persona');

    expect($conversation->refresh()->assigned_user_id)->toBeNull();
})->skip(fn (): bool => ! App\Support\WhatsappAgent\WhatsappAnalystSchedule::current()->isWithinHours(), 'Fuera del horario de analistas el caso queda pendiente de jornada.');
