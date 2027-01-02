@extends('layouts.app')

@section('title', 'Backup')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Backup</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ $guida }}" target="_blank" rel="noopener" class="btn btn-outline-secondary">Guida al ripristino</a></div>
</div>

@if ($avviso !== null)
    <div class="alert alert-warning" role="alert">{{ $avviso }}</div>
@endif
@if ($pocoSpazio !== null)
    <div class="alert alert-warning" role="alert" data-testid="poco-spazio">{{ $pocoSpazio }}</div>
@endif

<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Fai un backup adesso</h2>
    @if (! config('backup.pianificato_attivo'))
        <p class="alert alert-info">Il backup automatico interno è disattivato. I backup pianificati sono gestiti esternamente.</p>
    @else
        <p>Il backup completo parte da solo ogni notte alle 2 (ora UTC) e contiene il database, i file caricati e la configurazione di tutte le associazioni. Gli archivi restano sul server per 7 giorni.</p>
    @endif
    @unless ($cifrati)
        <div class="alert alert-warning">Gli archivi non sono cifrati: chi ne ottiene uno legge tutto. <a href="{{ route('impostazioni-sistema.index', ['sezione' => 'backup']) }}" class="alert-link">Imposta la password degli archivi</a>.</div>
    @endunless
    @if ($inAttesa !== null && ($inAttesa->iniziato_il !== null || ! $senzaCron))
        <div class="alert alert-info mb-0" data-testid="backup-in-attesa">{{ $inAttesa->iniziato_il === null ? 'Backup in coda: parte entro un minuto o due.' : 'Backup in corso dalle '.$inAttesa->iniziato_il->timezone('Europe/Rome')->format('H:i').'.' }} <a href="{{ route('backup.index') }}" class="alert-link">Aggiorna la pagina</a></div>
    @elseif ($senzaCron)
        <div class="alert alert-warning mb-0">I backup li esegue il cron, che non risulta attivo: finché non lo configuri non se ne fanno. Il comando da usare è nella <a href="{{ route('dashboard') }}" class="alert-link">dashboard</a>.</div>
    @else
        <form method="POST" action="{{ route('backup.store') }}">@csrf<button type="submit" class="btn btn-primary">Fai un backup adesso</button></form>
    @endif
</div></div>

<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Scarica un backup</h2>
    @if ($archivi === [])
        <p class="text-muted mb-0">Non c'è ancora nessun archivio.</p>
    @elseif (! $verificaAttiva)
        <div class="alert alert-warning mb-0">Per scaricare un backup serve la verifica in due passaggi: <a href="{{ route('profile.show') }}">attivala dal tuo profilo</a>.</div>
    @else
        <p class="text-muted">Contiene i dati personali di tutti: conservalo in un posto sicuro e cancellalo quando non serve più. Ogni scarico resta nel registro.</p>
        <form method="POST" action="{{ route('backup.scarica') }}">
            @csrf
            <label class="form-label" for="file">Archivio</label>
            <select class="form-select mb-2" id="file" name="file" required>
                @foreach ($archivi as $a)
                    <option value="{{ $a['nome'] }}" @selected(old('file') === $a['nome'])>{{ $a['data']->timezone('Europe/Rome')->format('d/m/Y H:i') }}, {{ $a['completo'] ? 'completo' : 'solo database' }} ({{ \Illuminate\Support\Number::fileSize($a['byte']) }})</option>
                @endforeach
            </select>
            @include('struttura.esportazione._conferma', ['id' => 'scarica'])
            <button type="submit" class="btn btn-outline-primary mt-3">Scarica</button>
        </form>
    @endif
</div></div>

@include('backup._fuori-server')

<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Backup fatti</h2>
    @forelse ($storia as $riga)
        <div class="border-bottom py-3" data-testid="riga-backup">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <strong>{{ $riga['data']->timezone('Europe/Rome')->format('d/m/Y H:i') }}</strong>
                @if ($riga['nome'] !== null)
                    <span class="badge bg-success">Riuscito</span>
                    <span>{{ $riga['completo'] ? 'Completo' : 'Solo database' }}, {{ \Illuminate\Support\Number::fileSize($riga['byte']) }}</span>
                @else
                    <span class="badge bg-danger">Non riuscito</span>
                @endif
            </div>
            @if ($riga['nome'] !== null)<div class="small text-muted text-break">{{ $riga['nome'] }}</div>@endif
            @if ($riga['errore'] !== null)<div class="small text-break">{{ $riga['errore'] }}</div>@endif
            @if ($riga['esecuzione']?->copia_stato !== null)
                <div class="small text-break" data-testid="esito-copia">
                    {{ ['riuscito' => 'Copiato fuori dal server.', 'fallito' => 'Copia fuori dal server non riuscita.'][$riga['esecuzione']->copia_stato] ?? 'Copia fuori dal server in attesa.' }}
                    {{ $riga['esecuzione']->copia_errore }}
                </div>
                @if ($riga['esecuzione']->copia_stato === 'fallito')
                    <form method="POST" action="{{ route('backup.fuori.riprova', $riga['esecuzione']) }}" class="mt-1">@csrf<button type="submit" class="btn btn-outline-secondary">Riprova la copia</button></form>
                @endif
            @endif
        </div>
    @empty
        <p class="text-muted mb-0">Nessuno.</p>
    @endforelse
</div></div>
@endsection
