{{-- Account del provider OpenID Connect con cui entrare (#500) --}}
<div class="card" id="oidc">
    <div class="card-header"><i class="bi bi-shield-lock me-2"></i>Entrare con {{ $oidc->nome() }}</div>
    <div class="card-body">
        @error('oidc')
            <div class="alert alert-danger py-2" role="alert">{{ $message }}</div>
        @enderror
        @if ($socio->oidc_sub !== null)
            <p class="small mb-2">Account collegato{{ $socio->oidc_email ? ': ' : '' }}<strong class="text-break">{{ $socio->oidc_email }}</strong>@unless ($oidc->collegato($socio)) <span class="text-danger">(non vale più: il servizio è cambiato, scollegalo)</span>@endunless</p>
        @else
            <p class="text-muted small">Collega il tuo account {{ $oidc->nome() }} per entrare senza scrivere la password. La password continua a funzionare; se la cambi, o se cambia la tua email, il collegamento si toglie e va rifatto.</p>
        @endif
        <form method="POST" action="{{ $socio->oidc_sub !== null ? route('area-soci.oidc.scollega') : route('area-soci.oidc.collega') }}">
            @csrf
            @if ($socio->oidc_sub !== null)
                @method('DELETE')
            @endif
            @unless ($passkeyConfermato)
                <label class="form-label" for="oidc-password">Password attuale</label>
                <input type="password" class="form-control mb-2" id="oidc-password" name="password" required autocomplete="current-password">
            @endunless
            <button type="submit" class="btn {{ $socio->oidc_sub !== null ? 'btn-outline-danger' : 'btn-outline-primary' }}">{{ $socio->oidc_sub !== null ? 'Scollega' : 'Collega' }} {{ $oidc->nome() }}</button>
        </form>
    </div>
</div>
