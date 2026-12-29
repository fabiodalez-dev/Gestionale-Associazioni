@extends('layouts.app')

@section('title', 'Passaggi di consegne')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">Passaggi di consegne</h1>
    <div class="d-flex flex-wrap gap-2">
        @can('viewAny', \App\Models\Carica::class)<a href="{{ route('organi-sociali.index') }}" class="btn btn-outline-secondary">Organi sociali</a>@endcan
        <a href="{{ route('passaggi-consegne.create') }}" class="btn btn-primary">Nuovo passaggio</a>
    </div>
</div>
<p>Quando qualcuno lascia una carica, qui trovi tutto ciò che ha in mano: accessi, scadenze, progetti, prestiti. Ogni voce si sistema o si passa a un'altra persona, e alla fine c'è il verbale da firmare.</p>

<div class="card">
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead><tr><th>Persona</th><th>Incarico</th><th>Data</th><th>Stato</th></tr></thead>
            <tbody>
                @forelse ($passaggi as $p)
                    <tr>
                        <td><a href="{{ route('passaggi-consegne.show', $p) }}">{{ $p->persona }}</a></td>
                        <td>{{ $p->incarico ?? '—' }}</td>
                        <td>{{ $p->data->format('d/m/Y') }}</td>
                        <td>
                            @if ($p->chiuso()) <span class="badge text-bg-success">Chiuso</span>
                            @else <span class="badge text-bg-warning">{{ $p->da_fare === 0 ? 'Da chiudere' : 'Da fare: '.$p->da_fare.' su '.$p->voci_count }}</span> @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-center text-muted py-4">Nessun passaggio di consegne.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($passaggi->hasPages())<div class="card-footer">{{ $passaggi->links('pagination::bootstrap-5') }}</div>@endif
</div>
@endsection
