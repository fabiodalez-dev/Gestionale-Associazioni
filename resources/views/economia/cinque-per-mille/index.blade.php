@extends('layouts.app')

@section('title', 'Cinque per mille')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-piggy-bank me-2"></i>Cinque per mille</h1>
    <p class="text-muted mb-0">Contributi ricevuti, spese che li giustificano e scadenze del rendiconto.</p>
</div>

@include('economia.cinque-per-mille._errori')

<div class="table-responsive mb-4">
    <table class="table table-hover align-middle">
        <thead><tr><th>Anno finanziario</th><th class="text-end">Importo</th><th>Accreditato il</th><th>Prossima scadenza</th></tr></thead>
        <tbody>
            @forelse ($contributi as $contributo)
                @php $prossimo = collect($contributo->adempimenti())->whereNull('fatto')->sortBy('entro')->first(); @endphp
                <tr>
                    <td><a href="{{ route('cinque-per-mille.show', $contributo) }}">{{ $contributo->anno_finanziario }}</a></td>
                    <td class="text-end">€ {{ number_format((float) $contributo->importo, 2, ',', '.') }}</td>
                    <td>{{ $contributo->data_percezione->format('d/m/Y') }}</td>
                    <td>
                        @if ($prossimo)
                            <span @class(['text-danger' => $prossimo['entro']->lt(today())])>{{ $prossimo['titolo'] }} entro il {{ $prossimo['entro']->format('d/m/Y') }}</span>
                        @else
                            <span class="text-success">Tutto fatto</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-center text-muted py-4">Nessun contributo registrato.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

@can('create', \App\Models\ContributoCinquePerMille::class)
    <div class="card">
        <div class="card-header"><h2 class="h5 mb-0">Nuovo contributo</h2></div>
        <form method="POST" action="{{ route('cinque-per-mille.store') }}" class="card-body">
            @include('economia.cinque-per-mille._form', ['contributo' => null])
        </form>
    </div>
@endcan
@endsection
