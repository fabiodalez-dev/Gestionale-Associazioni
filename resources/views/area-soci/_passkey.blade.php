{{-- Passkey: entrare con l'impronta, il volto o una chiave hardware --}}
<div class="card" id="passkey">
    <div class="card-header"><i class="bi bi-fingerprint me-2"></i>Entrare senza password</div>
    <div class="card-body">
        <p class="text-muted small">Con una passkey entri con l'impronta, il volto o il codice del tuo dispositivo. La password continua a funzionare; se la cambi, le passkey si tolgono e vanno aggiunte di nuovo.</p>
        @error('passkey')
            <div class="alert alert-danger py-2" role="alert">{{ $message }}</div>
        @enderror
        @foreach ($passkey as $chiave)
            <form method="POST" action="{{ route('area-soci.passkey.togli', $chiave->id) }}" class="border-bottom pb-2 mb-2">
                @csrf
                @method('DELETE')
                <div class="fw-semibold text-break">{{ $chiave->name }}</div>
                <div class="small text-muted mb-1">Aggiunta il {{ $chiave->created_at?->timezone('Europe/Rome')->format('d/m/Y') }}, {{ $chiave->last_used_at ? 'usata il '.$chiave->last_used_at->timezone('Europe/Rome')->format('d/m/Y') : 'mai usata' }}</div>
                <div class="input-group input-group-sm">
                    @unless ($passkeyConfermato)
                        <input type="password" class="form-control" name="password" required autocomplete="current-password" placeholder="Password attuale" aria-label="Password attuale, per togliere {{ $chiave->name }}">
                    @endunless
                    <button type="submit" class="btn btn-outline-danger btn-sm" aria-label="Rimuovi {{ $chiave->name }}">Rimuovi</button>
                </div>
            </form>
        @endforeach
        @if ($passkeyAttive && $passkey->count() < \App\Services\Accesso\PasskeySoci::MASSIMO)
            <form method="POST" action="{{ route('area-soci.passkey.registra') }}" id="passkey-aggiungi" hidden data-ricarica="1" data-origine="{{ \App\Services\Accesso\PasskeySoci::origine() }}" data-opzioni="{{ route('area-soci.passkey.registra.opzioni') }}">
                <label class="form-label" for="passkey-nome">Nome del dispositivo</label>
                <input type="text" class="form-control mb-2" id="passkey-nome" name="nome" maxlength="100" placeholder="Il mio telefono">
                {{-- Sempre nella pagina: la conferma può scadere mentre è aperta, e lo script lo fa comparire --}}
                <div data-password @if ($passkeyConfermato) hidden @endif>
                    <label class="form-label" for="passkey-password">Password attuale</label>
                    <input type="password" class="form-control mb-2" id="passkey-password" name="password" @unless ($passkeyConfermato) required @endunless autocomplete="current-password">
                </div>
                <button type="submit" class="btn btn-outline-primary"><i class="bi bi-plus-lg me-1"></i>Aggiungi una passkey</button>
                <p class="small mt-2 mb-0" role="status"></p>
            </form>
            <noscript><p class="small mb-0">Per aggiungerne una serve JavaScript.</p></noscript>
        @endif
    </div>
</div>
@push('scripts')
    <script src="{{ asset('assets/js/passkey.js') }}"></script>
@endpush
