@extends('layouts.app')

@section('title', 'Richieste sui dati')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Richieste sui dati</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('privacy-registri.index') }}" class="btn btn-outline-secondary">Torna ai registri</a></div>
</div>
<div class="card mb-4"><div class="card-body">
    <p class="text-muted">Chi chiede di vedere, correggere o cancellare i suoi dati ha diritto a una risposta entro un mese, prorogabile di due (<a href="https://eur-lex.europa.eu/legal-content/IT/TXT/HTML/?uri=CELEX:32016R0679" target="_blank" rel="noopener">art. 12 GDPR</a>). I termini compaiono nello scadenzario.</p>
    <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>Ricevuta</th><th>Richiedente</th><th>Cosa chiede</th><th>Stato</th><th></th></tr></thead>
        <tbody>
            @forelse ($richieste as $r)
                <tr>
                    <td>{{ $r->ricevuta_il->format('d/m/Y') }}</td>
                    <td>{{ $r->richiedente }}</td>
                    <td>{{ \App\Models\RichiestaInteressato::TIPI[$r->tipo] ?? $r->tipo }}</td>
                    <td>
                        @if ($r->chiusa_il !== null)
                            {{ \App\Models\RichiestaInteressato::ESITI[$r->esito] ?? 'Chiusa' }} il {{ $r->chiusa_il->format('d/m/Y') }}
                        @else
                            <span class="badge {{ $r->termine()->isPast() && ! $r->termine()->isToday() ? 'text-bg-danger' : 'text-bg-warning' }}">Entro il {{ $r->termine()->format('d/m/Y') }}</span>
                        @endif
                    </td>
                    <td class="text-end text-nowrap">@can('update', $r) <a href="{{ route('privacy-registri.richieste.edit', $r) }}" class="btn btn-sm btn-outline-secondary">Apri</a> @endcan</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-4">Nessuna richiesta.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    {{ $richieste->links() }}
</div></div>
@can('create', \App\Models\RichiestaInteressato::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Registra una richiesta</h2>
    <form method="POST" action="{{ route('privacy-registri.richieste.store') }}">
        @csrf
        @include('adempimenti._richiesta-interessato', ['r' => null])
        <button type="submit" class="btn btn-primary mt-3">Registra</button>
    </form>
</div></div>
@endcan
@endsection
