<?php

/*
 * Selector de emojis de la Bandeja WhatsApp (23/12/2026): mismo catálogo y vista que el CRM de IntegraCorp.
 * Solo lee el código: no arranca la aplicación ni toca la base.
 */
test('la bandeja tiene el botón de emojis junto al clip y el catálogo se carga una sola vez por página', function () {
    $root = dirname(__DIR__, 2);
    $inbox = (string) file_get_contents($root.'/resources/views/filament/whatsapp-conversations/inbox.blade.php');
    $picker = (string) file_get_contents($root.'/resources/views/filament/whatsapp-conversations/partials/emoji-picker.blade.php');

    expect($inbox)->toContain("@include('filament.whatsapp-conversations.partials.emoji-picker'")
        ->and($inbox)->toContain('data-emoji-scope')
        ->and($picker)->toContain('@assets')
        ->and($picker)->toContain('js/tdg-emojis.js')
        ->and($picker)->toContain('setRangeText')
        ->and(is_file($root.'/public/js/tdg-emojis.js'))->toBeTrue();
});
