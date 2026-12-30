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

@php
    $stati = ['acceso' => ['Acceso', 'success'], 'spento' => ['Spento', 'secondary'], 'fermato' => ['Fermato per un errore', 'danger'], 'da verificare' => ['In attesa della verifica', 'warning'], 'non valido' => ['Non valido', 'danger']];
@endphp
@include('partials.errori-delle-schede', ['schede' => collect($plugin)->mapWithKeys(fn (array $p, string $nome): array => ['ambito-'.$nome => [$p['manifesto']->titolo ?? $nome, 'plugin-'.$nome]])->all()])
@forelse ($plugin as $nome => $p)
    @php
        $m = $p['manifesto'];
        $inUso = $p['acceso'];
    @endphp
    <div class="card mb-4" id="plugin-{{ $nome }}" data-testid="plugin-{{ $nome }}"><div class="card-body">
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
                @php
                    $azione = ['spento' => 'Accendi', 'fermato' => 'Riprova ad accendere'][$p['stato']] ?? 'Verifica adesso';
                @endphp
                <details>
                    <summary class="btn btn-primary">{{ $azione }}</summary>
                    <form method="POST" action="{{ route('gestione-plugin.accendi', $nome) }}" class="border rounded p-3 mt-2">
                        @csrf
                        <p class="mb-2">«{{ $m->titolo }}» potrà leggere e modificare tutti i dati. Per accenderlo conferma la tua identità.</p>
                        @include('struttura.esportazione._conferma', ['id' => 'plugin-'.$nome, 'privilegi' => true])
                        <button type="submit" class="btn btn-primary mt-3">Conferma: {{ mb_strtolower($azione) }}</button>
                    </form>
                </details>
            @endif
            @if ($inUso)
                <form method="POST" action="{{ route('gestione-plugin.spegni', $nome) }}">@csrf<button type="submit" class="btn btn-outline-secondary">Spegni</button></form>
            @endif
        </div>

        @if ($m !== null && ($piuAssociazioni || $limiti[$nome] !== null))
            @php
                $errori = $errors->getBag('ambito-'.$nome);
                $rifiutato = $errori->any();
                $alcune = $rifiutato ? old('ambito') === 'alcune' : $limiti[$nome] !== null;
                $tagScelti = $rifiutato ? array_filter((array) old('tag'), 'is_string') : ($limiti[$nome]->tag ?? []);
                $associazioniScelte = $rifiutato ? array_filter((array) old('associazioni'), 'is_string') : ($limiti[$nome]->associazioni ?? []);
            @endphp
            <form method="POST" action="{{ route('gestione-plugin.ambito', $nome) }}" class="mt-4" data-testid="ambito">
                @csrf
                @method('PUT')
                <h3 class="h6">In quali associazioni</h3>
                @if (isset($comprese[$nome]))
                    <p class="small text-break" data-testid="comprese">{{ $comprese[$nome] === [] ? 'Adesso in nessuna: il plugin non si vede da nessuna parte.' : 'Adesso in '.implode(', ', $comprese[$nome]).'.' }}</p>
                @endif
                @foreach ($errori->all() as $messaggio)<div class="text-danger small mb-2">{{ $messaggio }}</div>@endforeach
                <div class="form-check"><input class="form-check-input" type="radio" name="ambito" value="tutte" id="tutte-{{ $nome }}" @checked(! $alcune)><label class="form-check-label" for="tutte-{{ $nome }}">Tutte le associazioni</label></div>
                <div class="form-check mb-3"><input class="form-check-input" type="radio" name="ambito" value="alcune" id="alcune-{{ $nome }}" @checked($alcune) data-mostra="#scelte-{{ $nome }}"><label class="form-check-label" for="alcune-{{ $nome }}">Solo alcune</label></div>
                <div id="scelte-{{ $nome }}" class="ms-4">
                    <fieldset class="mb-3">
                        <legend class="fs-6">Con questi tag</legend>
                        @forelse ($tag as $t)
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="tag[]" value="{{ $t->id }}" id="t-{{ $nome }}-{{ $t->id }}" @checked(in_array($t->id, $tagScelti, true))>
                                <label class="form-check-label text-break" for="t-{{ $nome }}-{{ $t->id }}">{{ $t->nome }} ({{ $t->associazioni_count }})</label>
                            </div>
                        @empty
                            <p class="small text-muted mb-0">Non ci sono ancora tag: <a href="{{ route('associazioni.tag.index') }}">creane uno</a>.</p>
                        @endforelse
                        @if ($tag->isNotEmpty())<p class="small text-muted mb-0">Chi entra in un tag riceve il plugin, chi ne esce lo perde.</p>@endif
                    </fieldset>
                    <fieldset class="mb-3">
                        <legend class="fs-6">E queste associazioni</legend>
                        @include('struttura.associazioni._scelta', ['id' => 's-'.$nome, 'scelte' => $associazioniScelte])
                    </fieldset>
                </div>
                <p class="small text-muted">Dove non è attivo il plugin non si vede e le sue pagine non si aprono. I dati già scritti restano.</p>
                <button type="submit" class="btn btn-outline-primary">Salva le associazioni</button>
            </form>
        @endif

        @if ($m !== null && $assegnati[$nome] !== [])
            <form method="POST" action="{{ route('gestione-plugin.permessi', $nome) }}" class="mt-4">
                @csrf
                @method('PUT')
                <h3 class="h6">Chi lo può usare</h3>
                <p class="small text-muted">Gli amministratori possono sempre tutto. La scelta è la stessa in tutte le associazioni{{ isset($comprese[$nome]) ? ' in cui il plugin è attivo' : '' }}.</p>
                @foreach (array_intersect_key($m->permessi, $assegnati[$nome]) as $azione => $permesso)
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
