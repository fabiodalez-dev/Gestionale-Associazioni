{{-- Copia fuori dal server: dati dello spazio, prova e impronta SFTP --}}
@php
    $leggibile = $spazio?->leggibile() ?? false;
    $d = $leggibile ? $spazio->dati : [];
@endphp
<div class="card mb-4" id="fuori-server"><div class="card-body">
    <h2 class="h5">Copia fuori dal server</h2>
    <p>Se il server si rompe si perdono anche i backup che ci stanno sopra. Qui scegli uno spazio esterno: ogni nuovo backup viene copiato anche lì, cifrato con la password degli archivi.</p>
    @if (! $cifrati)
        <div class="alert alert-warning mb-0">Serve prima la <a href="{{ route('impostazioni-sistema.index', ['sezione' => 'backup']) }}" class="alert-link">password degli archivi</a>: fuori dal server vanno solo backup cifrati.</div>
    @elseif (! $verificaAttiva)
        <div class="alert alert-warning mb-0">Per cambiare questi dati serve la verifica in due passaggi: <a href="{{ route('profile.show') }}" class="alert-link">attivala dal tuo profilo</a>.</div>
    @endif
    @if ($spazio !== null)
        <div class="mb-3" data-testid="stato-copia">
            <span class="badge {{ $spazio->attivo ? 'bg-success' : 'bg-secondary' }}">{{ $spazio->attivo ? 'Accesa' : 'Spenta' }}</span>
            @if ($leggibile)
                <span class="text-break">{{ strtoupper($spazio->tipo) }}, {{ $d['host'] }}, cartella {{ $spazio->cartella() }}</span>
            @endif
        </div>
        @unless ($leggibile)
            <div class="alert alert-danger">I dati salvati non si leggono più: succede se è cambiata la chiave dell'applicazione (<code>APP_KEY</code>). Riscrivili qui sotto, password compresa; fino ad allora la copia non si fa.</div>
        @endunless
        @if ($impronta !== null)
            <div class="alert alert-warning">
                <p class="mb-2">Il server si presenta con questa impronta. Confrontala con quella pubblicata dal tuo fornitore, poi confermala.</p>
                <p class="mb-2 text-break"><code data-testid="impronta">{{ $impronta }}</code></p>
                <form method="POST" action="{{ route('backup.fuori.impronta') }}">@csrf<input type="hidden" name="impronta" value="{{ $impronta }}"><button type="submit" class="btn btn-warning">È quella giusta: conferma</button></form>
            </div>
        @endif
        <div class="d-flex flex-wrap gap-2 mb-3">
            @if ($cifrati && $leggibile)
                <form method="POST" action="{{ route('backup.fuori.prova') }}">@csrf<button type="submit" class="btn btn-primary">{{ $spazio->attivo ? 'Prova il collegamento' : 'Prova e accendi' }}</button></form>
            @endif
            @if ($spazio->attivo)
                <form method="POST" action="{{ route('backup.fuori.spegni') }}">@csrf<button type="submit" class="btn btn-outline-secondary">Spegni</button></form>
            @endif
        </div>
    @endif
    @if ($cifrati && $verificaAttiva)
        <details @if (! $leggibile || old('tipo') !== null) open @endif>
            <summary class="py-2">{{ $spazio === null ? 'Scegli lo spazio' : 'Cambia i dati' }}</summary>
            <form method="POST" action="{{ route('backup.fuori.update') }}" autocomplete="off">
                @csrf @method('PUT')
                <div class="row g-2 mb-3">
                    <div class="col-md-4"><label class="form-label" for="tipo">Tipo</label>
                        <select class="form-select" id="tipo" name="tipo" required>
                            @foreach (['sftp' => 'SFTP', 's3' => 'Compatibile S3', 'ftp' => 'FTP'] as $valore => $nome)
                                <option value="{{ $valore }}" @selected(old('tipo', $spazio?->tipo) === $valore)>{{ $nome }}</option>
                            @endforeach
                        </select></div>
                    <div class="col-md-5"><label class="form-label" for="host">Server</label><input class="form-control" id="host" name="host" required maxlength="255" value="{{ old('host', $d['host'] ?? '') }}" placeholder="sftp.example.com"></div>
                    <div class="col-md-3"><label class="form-label" for="porta">Porta</label><input type="number" class="form-control" id="porta" name="porta" min="1" max="65535" value="{{ old('porta', $d['porta'] ?? '') }}" placeholder="quella solita"></div>
                    <div class="col-md-6"><label class="form-label" for="utente">Utente (per S3 la chiave di accesso)</label><input class="form-control" id="utente" name="utente" required maxlength="255" value="{{ old('utente', $d['utente'] ?? '') }}"></div>
                    <div class="col-md-6"><label class="form-label" for="segreto">Password dello spazio (per S3 la chiave segreta)</label><input type="password" class="form-control" id="segreto" name="segreto" maxlength="1000" autocomplete="new-password" @if ($leggibile) placeholder="Vuota: resta quella salvata" @endif></div>
                    <div class="col-md-6"><label class="form-label" for="bucket">Bucket (solo S3)</label><input class="form-control" id="bucket" name="bucket" maxlength="63" value="{{ old('bucket', $d['bucket'] ?? '') }}"></div>
                    <div class="col-md-6"><label class="form-label" for="regione">Regione (solo S3)</label><input class="form-control" id="regione" name="regione" maxlength="50" value="{{ old('regione', $d['regione'] ?? '') }}" placeholder="eu-central-1"></div>
                    <div class="col-md-6"><label class="form-label" for="cartella">Cartella (facoltativa)</label><input class="form-control" id="cartella" name="cartella" maxlength="200" value="{{ old('cartella', $d['cartella'] ?? '') }}"></div>
                    <div class="col-md-6"><label class="form-label" for="copie">Copie da tenere fuori</label><input type="number" class="form-control" id="copie" name="copie" required min="1" max="60" value="{{ old('copie', $spazio->copie ?? 14) }}"></div>
                    <div class="col-12">
                        <div class="form-check"><input type="hidden" name="tls" value="0"><input type="checkbox" class="form-check-input" id="tls" name="tls" value="1" @checked(old('tls', $d['tls'] ?? true))><label class="form-check-label" for="tls">Con FTP usa il collegamento cifrato (FTPS)</label></div>
                        <div class="form-text">Senza, la password dell'FTP viaggia in chiaro. PHP non controlla il certificato del server FTP: se puoi scegli SFTP o S3.</div>
                    </div>
                </div>
                @include('struttura.esportazione._conferma', ['id' => 'fuori'])
                <button type="submit" class="btn btn-outline-primary mt-3">Salva i dati</button>
            </form>
        </details>
    @endif
</div></div>
