@extends('layouts.app')

@section('title', 'Movimenti ricorrenti')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-calendar2-range me-2"></i>Movimenti ricorrenti</h1>
    <p class="text-muted mb-0">Affitto, utenze, canoni e contributi che tornano. Quando arriva la data li trovi da registrare in <a href="{{ route('prima-nota.index') }}">prima nota</a>.</p>
</div>

@if ($voci->isEmpty())
    <p class="text-muted">Nessun movimento ricorrente per ora.</p>
@else
    <div class="table-responsive mb-3"><table class="table table-hover align-middle">
        <thead><tr><th>Descrizione</th><th>Categoria</th><th>Quando</th><th>Prossima data</th><th class="text-end">Importo</th><th class="text-end">Azioni</th></tr></thead>
        <tbody>
            @foreach ($voci as $voce)
                <tr>
                    <td class="text-break">{{ $voce->descrizione }}
                        @if ($voce->automatico)<span class="badge bg-secondary">da solo</span>@endif
                        @if ($voce->da_registrare > 0)<a href="{{ route('prima-nota.index') }}" class="badge bg-warning-subtle text-warning-emphasis">{{ $voce->da_registrare }} da registrare</a>@endif
                        @if ($voce->sede)<div class="small text-muted">{{ $voce->sede->nome }}</div>@endif</td>
                    <td>{{ $voce->categoria->nome ?? 'Senza categoria' }}@if ($voce->conto)<div class="small text-muted">{{ $voce->conto->nome }}</div>@endif</td>
                    <td>{{ \App\Models\MovimentoRicorrente::CADENZE[$voce->ogni_mesi] ?? '' }}@if ($voce->fino_al)<div class="small text-muted">fino al {{ $voce->fino_al->format('d/m/Y') }}</div>@endif</td>
                    <td>@if (! $voce->attivo)Sospeso @elseif ($voce->finito())Finito @else{{ $voce->prossima->format('d/m/Y') }}@endif</td>
                    <td class="text-end {{ $voce->tipo === 'entrata' ? 'text-success' : 'text-danger' }}">{{ $voce->tipo === 'entrata' ? '+' : '−' }} &euro; {{ number_format((float) $voce->importo, 2, ',', '.') }}</td>
                    <td class="text-end text-nowrap">
                        @can('update', $voce)
                            <a href="{{ route('movimenti-ricorrenti.edit', $voce) }}" class="btn btn-sm btn-outline-secondary" aria-label="Modifica {{ $voce->descrizione }}"><i class="bi bi-pencil"></i></a>
                        @endcan
                        @can('delete', $voce)
                            <form method="POST" action="{{ route('movimenti-ricorrenti.destroy', $voce) }}" class="d-inline" data-conferma="Eliminare questo movimento ricorrente? Spariscono anche le date da registrare. Quelle già registrate restano in prima nota.">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Elimina {{ $voce->descrizione }}"><i class="bi bi-trash"></i></button></form>
                        @endcan
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table></div>
    {{ $voci->links() }}
@endif

@can('create', \App\Models\MovimentoRicorrente::class)
    <div class="card"><div class="card-header">Nuovo movimento ricorrente</div>
        <form method="POST" action="{{ route('movimenti-ricorrenti.store') }}" class="card-body">@csrf @include('economia.ricorrenti._campi', ['voce' => null])<button type="submit" class="btn btn-primary mt-3">Aggiungi</button></form>
    </div>
@endcan
@endsection
