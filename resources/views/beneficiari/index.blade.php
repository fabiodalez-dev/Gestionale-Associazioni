@extends('layouts.app')

@section('title', 'Beneficiari')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2 mb-0">Beneficiari</h1>
        <p class="text-muted mb-0">Persone e nuclei aiutati dall'associazione, anche se non sono soci. I dati sono cifrati e resta traccia di chi li apre.</p>
    </div>
    <a href="{{ route('beneficiari.create') }}" class="btn btn-primary">Nuova scheda</a>
</div>
@include('beneficiari._menu')
<form method="GET" action="{{ route('beneficiari.index') }}" class="row g-2 align-items-end mb-3">
    <div class="col-sm-5"><label class="form-label" for="q">{{ $soloCodice ? 'Codice' : 'Codice o nome' }}</label><input type="search" class="form-control" id="q" name="q" maxlength="100" value="{{ $cerca }}"></div>
    <div class="col-auto"><div class="form-check mb-2"><input type="checkbox" class="form-check-input" id="chiusi" name="chiusi" value="1" @checked($chiusi)><label class="form-check-label" for="chiusi">Anche chiuse</label></div></div>
    <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Cerca</button></div>
</form>
@if ($beneficiari->isEmpty())
    <p class="text-muted">Nessuna scheda.</p>
@else
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th>Codice</th><th>Nome</th><th>Tipo</th><th>Persone</th><th>Ultimo servizio</th><th>Stato</th></tr></thead>
            <tbody>
                @foreach ($beneficiari as $b)
                    <tr>
                        <td><a href="{{ route('beneficiari.edit', $b) }}">{{ $b->codice }}</a></td>
                        <td>{{ $b->dati['nome'] ?? '—' }}</td>
                        <td>{{ \App\Models\Beneficiario::TIPI[$b->tipo] ?? $b->tipo }}</td>
                        <td>{{ $b->componenti }}</td>
                        <td>{{ $b->interventi_max_data === null ? '—' : \Illuminate\Support\Carbon::parse($b->interventi_max_data)->format('d/m/Y') }}</td>
                        <td>{{ $b->ridotto_il !== null ? 'Dati cancellati' : ($b->chiuso_il !== null ? 'Chiusa' : 'Aperta') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    {{ $beneficiari->links() }}
@endif
@endsection
