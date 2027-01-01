{{-- Messaggi flash di sessione: i successi si auto-nascondono, gli errori restano visibili --}}
@include('partials.sessione-scaduta')
@foreach (['success' => 'success', 'message' => 'info', 'warning' => 'warning', 'error' => 'danger', 'danger' => 'danger'] as $key => $type)
    @if (session($key))
        <div class="alert alert-{{ $type }} alert-dismissible fade show mt-3 {{ in_array($type, ['danger', 'warning'], true) ? '' : 'auto-dismiss' }}" role="alert">
            {{ session($key) }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="{{ __('Chiudi') }}"></button>
        </div>
    @endif
@endforeach

{{-- Ricevuta con la nota per la detrazione in attesa di un codice fiscale (modalità ASD/SSD) --}}
@if (is_array(session('avviso_detrazione')))
    <div class="alert alert-warning alert-dismissible fade show mt-3" role="alert" data-avviso-detrazione>
        <i class="bi bi-exclamation-triangle me-1"></i>{{ session('avviso_detrazione')['testo'] ?? '' }}
        @if (filled(session('avviso_detrazione')['url_pagante'] ?? null))
            <a href="{{ session('avviso_detrazione')['url_pagante'] }}" class="alert-link ms-1">Inserisci il codice fiscale di chi ha pagato</a>
        @endif
        @if (filled(session('avviso_detrazione')['url_senza'] ?? null))
            <a href="{{ session('avviso_detrazione')['url_senza'] }}" class="alert-link ms-1">Scarica la ricevuta senza la nota</a>
        @endif
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="{{ __('Chiudi') }}"></button>
    </div>
@endif

@includeWhen(is_array(session('esito_tessere')) || is_array(session('tessere_emesse')), 'tessere.partials.esito-invio')

@if ($errors->any() && ! request()->routeIs('login'))
    <div class="alert alert-danger alert-dismissible fade show mt-3" role="alert">
        <ul class="mb-0 ps-3">
            @foreach ($errors->all() as $errore)
                <li>{{ $errore }}</li>
            @endforeach
        </ul>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="{{ __('Chiudi') }}"></button>
    </div>
@endif

@once
    @push('scripts')
        <script @cspNonce>
            // I messaggi di successo spariscono dopo 5 secondi; gli errori restano visibili.
            document.addEventListener('DOMContentLoaded', function () {
                document.querySelectorAll('.alert.auto-dismiss').forEach(function (el) {
                    setTimeout(function () {
                        el.classList.remove('show');
                        setTimeout(function () { el.remove(); }, 300);
                    }, 5000);
                });
            });
        </script>
    @endpush
@endonce
