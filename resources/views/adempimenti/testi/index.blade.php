@extends('layouts.app')

@section('title', 'Testi e prese visione')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">Testi e prese visione</h1>
    <a href="{{ route('privacy-registri.index') }}" class="btn btn-outline-secondary">Torna ai registri</a>
</div>
<p class="text-muted">Ogni testo ha versioni datate. I soci lo trovano nei loro documenti e, se vuoi, confermano di averlo letto. La presa visione non è un consenso e non blocca niente.</p>

@foreach ($tipi as $tipo => $nome)
    @php($elenco = $versioni[$tipo] ?? collect())
    <div class="card mb-4"><div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <h2 class="h5 mb-0">{{ $nome }}</h2>
            @can('create', \App\Models\VersioneTesto::class)
                <form method="POST" action="{{ route('privacy-registri.testi.store') }}">
                    @csrf
                    <input type="hidden" name="tipo" value="{{ $tipo }}">
                    <button type="submit" class="btn btn-outline-primary">{{ $elenco->contains('numero', null) ? 'Apri la bozza' : 'Nuova versione' }}</button>
                </form>
            @endcan
        </div>
        @if ($elenco->isEmpty())
            <p class="text-muted mb-0">Nessuna versione.</p>
        @else
            <div class="list-group">
                @foreach ($elenco as $v)
                    <a href="{{ route('privacy-registri.testi.show', $v) }}" class="list-group-item list-group-item-action py-3">
                        <span class="fw-semibold text-break">{{ $v->titolo }}</span>
                        <span class="d-block text-muted">
                            @if ($v->numero === null) Bozza
                            @else Versione {{ $v->numero }}, in vigore dal {{ $v->valida_dal?->format('d/m/Y') }}@if ($v->chiedi_presa_visione) · {{ $v->prese_count === 1 ? '1 conferma' : $v->prese_count.' conferme' }}@endif
                            @endif
                        </span>
                    </a>
                @endforeach
            </div>
        @endif
    </div></div>
@endforeach

<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Consensi facoltativi</h2>
    <form method="POST" action="{{ route('privacy-registri.testi.impostazioni') }}">
        @csrf
        @method('PUT')
        <fieldset @cannot('create', \App\Models\VersioneTesto::class) disabled @endcannot>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="richiedi_consensi" name="richiedi_consensi" value="1" @checked($richiediConsensi)>
                <label class="form-check-label" for="richiedi_consensi">Se cambio il testo di un consenso facoltativo, chiedilo di nuovo a chi aveva già risposto</label>
                <div class="form-text">La domanda compare nella loro area. La risposta vecchia resta nel registro.</div>
            </div>
            @can('create', \App\Models\VersioneTesto::class) <button type="submit" class="btn btn-primary">Salva</button> @endcan
        </fieldset>
    </form>
</div></div>
@endsection
