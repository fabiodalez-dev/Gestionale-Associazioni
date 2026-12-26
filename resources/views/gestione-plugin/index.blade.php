@extends('layouts.app')

@section('title', 'Plugin')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Plugin</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ $guida }}" target="_blank" rel="noopener" class="btn btn-outline-secondary">Guida ai plugin</a></div>
</div>

<p>Un plugin aggiunge funzioni al gestionale. Per installarne uno copia la sua cartella in <code>plugins/</code> sul server: compare qui e lo puoi accendere. Gli aggiornamenti del gestionale non lo toccano.</p>
<div class="alert alert-warning" role="alert">
    Un plugin può leggere e modificare tutti i dati{{ $piuAssociazioni ? ' di tutte le associazioni di questa installazione' : '' }}: accendi solo quelli di chi conosci. Prima di accenderne uno nuovo <a href="{{ route('backup.index') }}" class="alert-link">fai un backup</a>.
</div>
@unless ($attivi)
    <div class="alert alert-info" role="alert">I plugin sono tutti spenti da <code>PLUGIN_ATTIVI=false</code> nel file <code>.env</code>. Toglilo per usarli.</div>
@endunless

@php($stati = ['acceso' => ['Acceso', 'success'], 'spento' => ['Spento', 'secondary'], 'fermato' => ['Fermato per un errore', 'danger'], 'da verificare' => ['In attesa della verifica', 'warning'], 'non valido' => ['Non valido', 'danger']])
@forelse ($plugin as $nome => $p)
    @php($m = $p['manifesto'])
    @php($inUso = in_array($p['stato'], ['acceso', 'da verificare'], true) || ($m === null && $p['acceso']))
    <div class="card mb-4" data-testid="plugin-{{ $nome }}"><div class="card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <h2 class="h5 mb-0">{{ $m->titolo ?? $nome }}</h2>
            <span class="badge text-bg-{{ $stati[$p['stato']][1] }}">{{ $stati[$p['stato']][0] }}</span>
        </div>
        @if ($m !== null)
            @if ($m->descrizione !== '')<p class="mb-1">{{ $m->descrizione }}</p>@endif
            <p class="small text-muted">Versione {{ $m->versione }}{{ $m->autore !== '' ? ', di '.$m->autore : '' }}. Per il gestionale dalla {{ $m->da }} alla {{ $m->fino }}.</p>
        @endif
        @if ($p['stato'] === 'da verificare')
            <p>Il plugin o il gestionale sono stati aggiornati. La verifica parte da sola entro dieci minuti, oppure premi «Verifica adesso».</p>
        @endif
        @if ($p['motivo'] !== null)
            <p class="text-break" data-testid="motivo"><strong>Motivo:</strong> {{ $p['motivo'] }}</p>
        @endif
        <div class="d-flex flex-wrap gap-2">
            @if ($m !== null && $p['stato'] !== 'acceso' && $attivi)
                <form method="POST" action="{{ route('gestione-plugin.accendi', $nome) }}" @if ($p['stato'] === 'spento') data-conferma="Accendere «{{ $m->titolo }}»? Potrà leggere e modificare tutti i dati." @endif>@csrf<button type="submit" class="btn btn-primary">{{ ['spento' => 'Accendi', 'fermato' => 'Riprova ad accendere'][$p['stato']] ?? 'Verifica adesso' }}</button></form>
            @endif
            @if ($inUso)
                <form method="POST" action="{{ route('gestione-plugin.spegni', $nome) }}">@csrf<button type="submit" class="btn btn-outline-secondary">Spegni</button></form>
            @endif
        </div>

        @if ($m !== null && $assegnati[$nome] !== [])
            <form method="POST" action="{{ route('gestione-plugin.permessi', $nome) }}" class="mt-4">
                @csrf
                @method('PUT')
                <h3 class="h6">Chi lo può usare</h3>
                <p class="small text-muted">Gli amministratori possono sempre tutto. La scelta vale per tutte le associazioni.</p>
                @foreach ($m->permessi as $azione => $permesso)
                    <fieldset class="mb-3">
                        <legend class="fs-6">{{ $permesso['titolo'] }}</legend>
                        @foreach ($ruoli as $ruolo => $r)
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" id="p-{{ $nome }}-{{ $azione }}-{{ $ruolo }}" name="ruoli[{{ $azione }}][]" value="{{ $ruolo }}" @checked(in_array($ruolo, $assegnati[$nome][$azione] ?? [], true))>
                                <label class="form-check-label" for="p-{{ $nome }}-{{ $azione }}-{{ $ruolo }}">{{ $r['label'] }}</label>
                            </div>
                        @endforeach
                    </fieldset>
                @endforeach
                <button type="submit" class="btn btn-outline-primary">Salva i permessi</button>
            </form>
        @endif
    </div></div>
@empty
    <div class="card"><div class="card-body"><p class="text-muted mb-0">Non c'è ancora nessun plugin.</p></div></div>
@endforelse
@endsection
