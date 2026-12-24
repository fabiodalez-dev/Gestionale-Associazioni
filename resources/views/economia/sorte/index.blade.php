@extends('layouts.app')

@section('title', 'Lotterie, tombole e pesche - '.session('app_name', config('app.name')))

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-ticket-perforated me-2"></i>Lotterie, tombole e pesche</h1>
    <p class="text-muted mb-0">Limiti, termini e documenti (artt. 13 e 14 del DPR 430/2001). Prima si scrive all'ufficio dei Monopoli (ADM) della zona, che ha trenta giorni per rispondere; poi a Prefetto e Sindaco, almeno trenta giorni prima dell'estrazione. Al Comune si chiedono le regole locali.</p>
</div>

@if ($manifestazioni->isEmpty())
    <p class="text-muted">Nessuna per ora.</p>
@else
    <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>Nome</th><th>Tipo</th><th>Quando</th><th>Comunicazione</th></tr></thead>
        <tbody>
            @foreach ($manifestazioni as $m)
                <tr>
                    <td><a href="{{ route('sorte.show', $m) }}">{{ $m->nome }}</a> @if (collect($m->avvisi())->contains('grave', true))<span class="badge bg-danger">Da controllare</span>@endif</td>
                    <td>{{ \App\Models\ManifestazioneSorte::TIPI[$m->tipo] ?? $m->tipo }}</td>
                    <td>{{ $m->estrazione_il->format('d/m/Y H:i') }}</td>
                    <td>{{ $m->comunicata_il ? 'Fatta il '.$m->comunicata_il->format('d/m/Y') : 'Entro il '.$m->comunicareEntro()->format('d/m/Y') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table></div>
    {{ $manifestazioni->links() }}
@endif

@can('create', \App\Models\ManifestazioneSorte::class)
    <form method="POST" action="{{ route('sorte.store') }}" class="card">
        @csrf
        <div class="card-body row g-2">
            <h2 class="h5">Nuova</h2>
            @include('economia.sorte._base', ['m' => new \App\Models\ManifestazioneSorte])
            <div class="col-12 form-check ms-2">
                <input type="checkbox" class="form-check-input" id="crea_raccolta" name="crea_raccolta" value="1" @checked($errors->isEmpty() || old('crea_raccolta'))>
                <label class="form-check-label" for="crea_raccolta">Crea anche la raccolta fondi, per il rendiconto</label>
            </div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Crea</button></div>
        </div>
    </form>
@endcan
@endsection
