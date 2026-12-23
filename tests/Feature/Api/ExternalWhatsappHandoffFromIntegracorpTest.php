<?php

use App\Enums\ApiClientAbility;
use App\Models\ApiClient;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;

/*
 * «Derivar a Farmadoc» desde IntegraCorp (23/12/2026): el analista de IntegraCorp pasa el caso a la Bandeja
 * WhatsApp por la misma API del bot; el caso llega marcado con su origen y no se duplica al reintentar.
 */
function integracorpHandoffToken(): string
{
    $token = 'ic-handoff-'.uniqid();

    ApiClient::query()->create([
        'name' => 'IntegraCorp · Derivar a Farmadoc',
        'token_hash' => ApiClient::hashToken($token),
        'is_active' => true,
        'abilities' => [ApiClientAbility::Sol2Handoffs->value],
    ]);

    return $token;
}

test('un caso derivado por un analista de IntegraCorp llega con su origen, la línea principal y sin duplicarse', function () {
    $token = integracorpHandoffToken();
    $body = [
        'reference' => 'SOL2-IC-848621524',
        'phone' => '584141234567',
        'name' => 'Jesús Rodríguez',
        'document_number' => '9177223',
        'reason' => 'Derivado desde IntegraCorp por Marlys Rodríguez: Medicamentos',
        'summary' => 'Necesita losartán 50 mg',
        'line' => 'sol',
        'origin' => 'integracorp',
        'referred_by' => 'Marlys Rodríguez',
    ];

    $first = $this->withToken($token)->postJson(route('api.external.whatsapp-handoffs.store'), $body)->assertSuccessful();
    $second = $this->withToken($token)->postJson(route('api.external.whatsapp-handoffs.store'), $body)->assertSuccessful();

    $conversation = WhatsappConversation::query()->findOrFail($first->json('data.conversation_id'));

    expect($second->json('data.conversation_id'))->toBe($first->json('data.conversation_id'))
        ->and($first->json('data.reference'))->toBe('SOL2-IC-848621524')
        ->and($conversation->state['sol_line'])->toBe('sol')
        ->and($conversation->state['derived_from'])->toBe('integracorp')
        ->and($conversation->state['derived_by'])->toBe('Marlys Rodríguez')
        ->and($conversation->escalation_reason)->toContain('IntegraCorp')
        ->and(WhatsappMessage::query()->where('whatsapp_conversation_id', $conversation->getKey())->where('provider_message_id', 'like', '%SOL2-IC-848621524')->value('body'))
        ->toContain('Caso derivado desde IntegraCorp por Marlys Rodríguez');
});

test('sin origen sigue llegando como Sol2 y un origen desconocido se rechaza', function () {
    $token = integracorpHandoffToken();
    $base = ['reference' => 'SOL2-77', 'phone' => '584149998877', 'line' => 'sol3'];

    $response = $this->withToken($token)->postJson(route('api.external.whatsapp-handoffs.store'), $base)->assertSuccessful();
    $conversation = WhatsappConversation::query()->findOrFail($response->json('data.conversation_id'));

    expect($conversation->state['derived_from'])->toBe('sol2');

    $this->withToken($token)->postJson(route('api.external.whatsapp-handoffs.store'), [...$base, 'reference' => 'SOL2-78', 'origin' => 'otro'])
        ->assertUnprocessable();
});
