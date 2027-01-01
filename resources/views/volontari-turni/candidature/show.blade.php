@extends('layouts.app')

@section('title', 'Candidatura di '.$candidatura->nome_completo)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">{{ $candidatura->nome_completo }}</h1><p class="text-muted mb-0">{{ $candidatura->posizione }}, {{ mb_strtolower(\App\Models\CandidaturaVolontario::STATI[$candidatura->stato]) }}</p></div>
    <a href="{{ route('volontari.candidature.index') }}" class="btn btn-outline-secondary">Tutte le candidature</a>
</div>
<div class="card mb-4"><div class="card-body">
    <dl class="row mb-0">
        <dt class="col-sm-3">Arrivata il</dt><dd class="col-sm-9">{{ \App\Support\OraItaliana::di($candidatura->created_at)?->format('d/m/Y') }}</dd>
        <dt class="col-sm-3">Email</dt><dd class="col-sm-9 text-break"><a href="mailto:{{ $candidatura->email }}">{{ $candidatura->email }}</a></dd>
        @if ($candidatura->telefono)<dt class="col-sm-3">Telefono</dt><dd class="col-sm-9"><a href="tel:{{ $candidatura->telefono }}">{{ $candidatura->telefono }}</a></dd>@endif
        <dt class="col-sm-3">Data di nascita</dt><dd class="col-sm-9">{{ $candidatura->data_nascita->format('d/m/Y') }}</dd>
        @if ($candidatura->tutore_nome)<dt class="col-sm-3">Genitore o tutore</dt><dd class="col-sm-9 text-break">{{ $candidatura->tutore_nome }}, <a href="tel:{{ $candidatura->tutore_telefono }}">{{ $candidatura->tutore_telefono }}</a>, <a href="mailto:{{ $candidatura->tutore_email }}">{{ $candidatura->tutore_email }}</a></dd>@endif
        @if ($candidatura->messaggio)<dt class="col-sm-3">Messaggio</dt><dd class="col-sm-9 text-break" style="white-space: pre-line">{{ $candidatura->messaggio }}</dd>@endif
        @if (! $candidatura->aperta())
            <dt class="col-sm-3">Decisa il</dt><dd class="col-sm-9">{{ \App\Support\OraItaliana::di($candidatura->decisa_il)?->format('d/m/Y') }}</dd>
            @if ($candidatura->note)<dt class="col-sm-3">Note</dt><dd class="col-sm-9 text-break" style="white-space: pre-line">{{ $candidatura->note }}</dd>@endif
        @endif
        @if ($scheda !== null)
            <dt class="col-sm-3">Scheda</dt>
            <dd class="col-sm-9">@if ($schedaVisibile)<a href="{{ route('soci.show', $scheda) }}">{{ $scheda->nome_completo }}, n. {{ $scheda->numero_socio }}</a> ({{ $scheda->stato }})@else Esiste già una scheda, nel cestino o di un'altra sede.@endif</dd>
        @endif
    </dl>
</div></div>
@if ($candidatura->aperta())
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Valuta</h2>
    <p class="text-muted">Da qui non parte nessuna email: contatta tu la persona{{ $candidatura->minorenne() ? ' e chi ne è responsabile' : '' }}.</p>
    <form method="POST" action="{{ route('volontari.candidature.update', $candidatura) }}">
        @csrf @method('PUT')
        <div class="mb-3"><label class="form-label" for="stato">Stato</label>
            <select class="form-select" id="stato" name="stato">
                @foreach (\App\Models\CandidaturaVolontario::STATI as $codice => $nome)
                    @continue($codice === \App\Models\CandidaturaVolontario::ACCOLTA)
                    <option value="{{ $codice }}" @selected(old('stato', $candidatura->stato) === $codice)>{{ $nome }}</option>
                @endforeach
            </select></div>
        <div class="mb-3"><label class="form-label" for="note">Note per l'ufficio</label><textarea class="form-control" id="note" name="note" rows="3" maxlength="2000" aria-describedby="aiuto-note">{{ old('note', $candidatura->note) }}</textarea><div class="form-text" id="aiuto-note">La persona può chiedere di leggerle. Una candidatura rifiutata non si riapre.</div></div>
        <button type="submit" class="btn btn-primary">Salva</button>
    </form>
</div></div>
@if ($puoScheda || $puoRegistro || $iscrizione !== null)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Accogli</h2>
    <form method="POST" action="{{ route('volontari.candidature.accogli', $candidatura) }}">
        @csrf
        @if ($puoScheda)
            <div class="form-check mb-3">
                <input type="hidden" name="scheda" value="0">
                <input type="checkbox" class="form-check-input" id="scheda" name="scheda" value="1" @checked(old('scheda', $iscrizione !== null && $scheda === null ? '0' : '1') === '1') aria-describedby="aiuto-scheda">
                <label class="form-check-label" for="scheda">{{ $scheda === null ? 'Crea la scheda socio' : 'Collega alla scheda che esiste già' }}</label>
                <div class="form-text" id="aiuto-scheda">{{ $scheda === null ? 'Nasce «In Attesa» e senza tessera, con i dati di questa pagina, la mansione e il segno di volontario. Serve per i turni. Se hai acceso l\'email di benvenuto, parte.' : 'I suoi dati non cambiano: si aggiungono la mansione e il segno di volontario.' }}</div>
            </div>
        @endif
        @if ($iscrizione !== null)
            <p>È già nel registro dei volontari, n. {{ $iscrizione->numero }}: non serve iscriverla di nuovo.{{ $iscrizione->socio_id === null ? ' La scheda socio si può non creare.' : '' }}</p>
        @elseif ($puoRegistro)
            <div class="form-check mb-3">
                <input type="hidden" name="registro" value="0">
                <input type="checkbox" class="form-check-input" id="registro" name="registro" value="1" @checked(old('registro') === '1') aria-describedby="aiuto-registro">
                <label class="form-check-label" for="registro">Iscrivi nel registro dei volontari</label>
                <div class="form-text" id="aiuto-registro">Serve prima di iniziare l'attività. Vale anche per chi non è socio. Compila i campi qui sotto.</div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-md-4"><label class="form-label" for="sezione">Sezione</label><select class="form-select" id="sezione" name="sezione">@foreach (\App\Models\VolontarioRegistro::SEZIONI as $codice => $nome)<option value="{{ $codice }}" @selected((string) old('sezione', 'stabile') === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
                <div class="col-md-4"><label class="form-label" for="codice_fiscale">Codice fiscale</label><input type="text" class="form-control" id="codice_fiscale" name="codice_fiscale" value="{{ old('codice_fiscale') }}" maxlength="16"></div>
                <div class="col-md-4"><label class="form-label" for="nato_a">Nato a (se manca il codice fiscale)</label><input type="text" class="form-control" id="nato_a" name="nato_a" value="{{ old('nato_a') }}" maxlength="150"></div>
                <div class="col-md-8"><label class="form-label" for="residenza">Residenza o domicilio</label><input type="text" class="form-control" id="residenza" name="residenza" value="{{ old('residenza') }}" maxlength="255"></div>
                <div class="col-md-4"><label class="form-label" for="iniziato_il">Inizio attività</label><input type="date" class="form-control" id="iniziato_il" name="iniziato_il" value="{{ old('iniziato_il', \App\Support\OraItaliana::oggi()->toDateString()) }}"></div>
            </div>
        @endif
        <button type="submit" class="btn btn-success">Accogli la candidatura</button>
    </form>
</div></div>
@else
<p class="text-muted">Per accoglierla serve il permesso di creare o modificare le schede dei soci.</p>
@endif
@endif
@can('delete', $candidatura)
<form method="POST" action="{{ route('volontari.candidature.destroy', $candidatura) }}" data-conferma="Eliminare per sempre questa candidatura?">
    @csrf @method('DELETE')
    <button type="submit" class="btn btn-outline-danger">Elimina la candidatura</button>
</form>
@endcan
@endsection
