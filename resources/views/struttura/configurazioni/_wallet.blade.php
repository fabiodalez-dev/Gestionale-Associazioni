@php($wallet = $associazione->impostazioni(\App\Settings\WalletSettings::class))
<div class="card"><div class="card-body">
    <p class="text-muted">I soci aggiungono la tessera al telefono dall'area riservata. Servono un account da emittente di Google Wallet (gratuito) e, per iPhone, l'iscrizione all'Apple Developer Program (a pagamento).</p>
    @error('wallet')<div class="alert alert-danger">{{ $message }}</div>@enderror
    <form method="POST" action="{{ route('configurazioni.wallet') }}" enctype="multipart/form-data">
        @csrf
        <h2 class="h5">Google Wallet</h2>
        <p class="small text-muted">{{ $wallet->google() ? 'Attivo con '.$wallet->google_account.'.' : 'Non attivo.' }} Il service account va aggiunto agli utenti della console di Google Wallet.</p>
        <div class="row g-2 mb-4">
            <div class="col-md-6"><label class="form-label" for="google_emittente">ID emittente</label><input type="text" inputmode="numeric" class="form-control" id="google_emittente" name="google_emittente" value="{{ old('google_emittente', $wallet->google_emittente) }}" maxlength="25"></div>
            <div class="col-md-6"><label class="form-label" for="google_chiave">Chiave JSON del service account</label><input type="file" class="form-control" id="google_chiave" name="google_chiave" accept=".json"></div>
            @if ($wallet->google_account)<div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="rimuovi_google" name="rimuovi_google" value="1"><label class="form-check-label" for="rimuovi_google">Rimuovi la chiave salvata</label></div></div>@endif
        </div>
        <h2 class="h5">Apple Wallet</h2>
        <p class="small text-muted">{{ $wallet->apple_pass ? $wallet->apple_pass.', certificato valido fino al '.\Illuminate\Support\Carbon::parse($wallet->apple_scade_il)->format('d/m/Y').'.' : 'Non attivo.' }}</p>
        <div class="row g-2 mb-3">
            <div class="col-md-4"><label class="form-label" for="apple_p12">Certificato Pass Type ID (.p12)</label><input type="file" class="form-control" id="apple_p12" name="apple_p12" accept=".p12,.pfx"></div>
            <div class="col-md-4"><label class="form-label" for="apple_password">Password del file</label><input type="password" class="form-control" id="apple_password" name="apple_password" autocomplete="off"></div>
            <div class="col-md-4"><label class="form-label" for="apple_intermedio">Certificato intermedio Apple (WWDR)</label><input type="file" class="form-control" id="apple_intermedio" name="apple_intermedio" accept=".cer,.pem"></div>
            @if ($wallet->apple_pass)<div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="rimuovi_apple" name="rimuovi_apple" value="1"><label class="form-check-label" for="rimuovi_apple">Rimuovi il certificato salvato</label></div></div>@endif
        </div>
        <button type="submit" class="btn btn-primary">Salva</button>
    </form>
</div></div>
