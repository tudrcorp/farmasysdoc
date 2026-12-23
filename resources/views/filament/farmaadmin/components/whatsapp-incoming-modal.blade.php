{{-- Aviso emergente «Llegó una conversación» de la bandeja WhatsApp. Persiste entre páginas (SPA) para no repetir el sonido en cada navegación. --}}
@persist('farmadoc-whatsapp-incoming')
    @livewire('filament.whatsapp-incoming-conversation-modal', [], key('farmadoc-whatsapp-incoming'))
@endpersist
