@extends('layouts.app')

@section('title', 'Raccolte fondi')

@php($euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.'))

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-basket me-2"></i>Raccolte fondi</h1>
    <p class="text-muted mb-0">Ogni raccolta pubblica occasionale ha il suo rendiconto, con entrate, spese e relazione.</p>
</div>
<div class="table-responsive mb-4"><table class="table table-hover align-middle">
    <thead><tr><th>Raccolta</th><th>Periodo</th><th class="text-end">Entrate</th><th class="text-end">Uscite</th><th class="text-end">Ricavato</th></tr></thead>
    <tbody>
        @forelse ($raccolte as $raccolta)
            <tr>
                <td><a href="{{ route('raccolte.show', $raccolta) }}">{{ $raccolta->nome }}</a></td>
                <td>{{ $raccolta->dal->format('d/m/Y') }}{{ $raccolta->al->isSameDay($raccolta->dal) ? '' : ' – '.$raccolta->al->format('d/m/Y') }}</td>
                <td class="text-end text-nowrap">{{ $euro($raccolta->entrate) }}</td>
                <td class="text-end text-nowrap">{{ $euro($raccolta->uscite) }}</td>
                <td class="text-end text-nowrap">{{ $euro((float) $raccolta->entrate - (float) $raccolta->uscite) }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="text-center text-muted py-4">Nessuna raccolta.</td></tr>
        @endforelse
    </tbody>
</table></div>
{{ $raccolte->links() }}
@can('create', \App\Models\RaccoltaFondi::class)
    <div class="card"><div class="card-body"><h2 class="h5">Nuova raccolta</h2><form method="POST" action="{{ route('raccolte.store') }}">@include('economia.raccolte._form', ['raccolta' => null])</form></div></div>
@endcan
@endsection
