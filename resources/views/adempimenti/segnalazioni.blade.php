@extends('layouts.app')

@section('title', 'Segnalazioni riservate')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Segnalazioni riservate</h1><p class="text-muted mb-0">Le leggi solo tu. In caso di pericolo o di reato avvisa le autorità.</p></div>
    <div class="d-flex flex-wrap gap-2">@can('viewAny', \App\Models\ResponsabileSafeguarding::class)<a href="{{ route('safeguarding.index') }}" class="btn btn-outline-secondary">Safeguarding</a>@endcan</div>
</div>
@forelse ($segnalazioni as $s)
    <div class="card mb-3"><div class="card-body">
        <p class="small text-muted mb-1">{{ $s->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}, {{ mb_strtolower(\App\Models\SegnalazioneSafeguarding::STATI[$s->stato] ?? '') }}@if ($s->contatto), contatto: {{ $s->contatto }}@else, anonima @endif</p>
        <p style="white-space: pre-line">{{ $s->testo }}</p>
        <form method="POST" action="{{ route('safeguarding.segnalazioni.update', $s) }}" class="row g-2">
            @csrf
            @method('PUT')
            <div class="col-md-6"><label class="form-label" for="risposta-{{ $s->id }}">Risposta a chi ha segnalato</label><textarea class="form-control" id="risposta-{{ $s->id }}" name="risposta" rows="3" maxlength="10000">{{ $s->risposta }}</textarea></div>
            <div class="col-md-6"><label class="form-label" for="note-{{ $s->id }}">Note tue</label><textarea class="form-control" id="note-{{ $s->id }}" name="note" rows="3" maxlength="10000">{{ $s->note }}</textarea></div>
            <div class="col-auto"><label class="visually-hidden" for="stato-{{ $s->id }}">Stato</label><select class="form-select" id="stato-{{ $s->id }}" name="stato">@foreach (\App\Models\SegnalazioneSafeguarding::STATI as $codice => $nome)<option value="{{ $codice }}" @selected($s->stato === $codice)>{{ $nome }}</option>@endforeach</select></div>
            <div class="col-auto"><button type="submit" class="btn btn-primary">Salva</button></div>
        </form>
        @if ($successore)<form method="POST" action="{{ route('safeguarding.segnalazioni.passa', $s) }}" class="mt-2" data-conferma="Passare la segnalazione a {{ $successore->utente?->nome_completo }}? Tu non la leggerai più.">@csrf<input type="hidden" name="responsabile_id" value="{{ $successore->id }}"><input type="hidden" name="utente_id" value="{{ $successore->utente_id }}"><button type="submit" class="btn btn-sm btn-outline-secondary">Passa a {{ $successore->utente?->nome_completo }}</button></form>@endif
    </div></div>
@empty
    <p class="text-muted">Nessuna segnalazione.</p>
@endforelse
{{ $segnalazioni->links() }}
@endsection
