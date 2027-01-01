@extends('layouts.app')

@section('title', 'Candidature volontari')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Candidature volontari</h1></div>
    <a href="{{ route('mansioni.index') }}" class="btn btn-outline-secondary">Posizioni sul sito</a>
</div>
<div class="d-flex flex-wrap gap-2 mb-3">
    <a href="{{ route('volontari.candidature.index') }}" class="btn {{ $stato === null ? 'btn-primary' : 'btn-outline-secondary' }}" @if ($stato === null) aria-current="page" @endif>Da decidere</a>
    @foreach (\App\Models\CandidaturaVolontario::STATI as $codice => $nome)
        <a href="{{ route('volontari.candidature.index', ['stato' => $codice]) }}" class="btn {{ $stato === $codice ? 'btn-primary' : 'btn-outline-secondary' }}" @if ($stato === $codice) aria-current="page" @endif>{{ $nome }} ({{ $conteggi[$codice] ?? 0 }})</a>
    @endforeach
</div>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Persona</th><th>Posizione</th><th>Arrivata il</th><th>Stato</th><th></th></tr></thead>
    <tbody>
        @forelse ($candidature as $candidatura)
            <tr><td>{{ $candidatura->nome_completo }}@if ($candidatura->minorenne()) <span class="badge bg-info text-dark">Minorenne</span>@endif</td>
                <td>{{ $candidatura->posizione }}</td><td>{{ \App\Support\OraItaliana::di($candidatura->created_at)?->format('d/m/Y') }}</td><td>{{ \App\Models\CandidaturaVolontario::STATI[$candidatura->stato] }}</td>
                <td class="text-end"><a href="{{ route('volontari.candidature.show', $candidatura) }}" class="btn btn-outline-primary">Apri</a></td></tr>
        @empty
            <tr><td colspan="5" class="text-center text-muted py-4">Nessuna candidatura. Per riceverne metti una mansione sul sito, da <a href="{{ route('mansioni.index') }}">Mansioni</a>.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $candidature->links() }}
@endsection
