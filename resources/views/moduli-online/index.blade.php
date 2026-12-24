@extends('layouts.app')

@section('title', 'Moduli online - '.session('app_name', config('app.name')))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <h1 class="h2"><i class="bi bi-ui-checks me-2"></i>Moduli online</h1>
        <p class="text-muted mb-0">Adesioni, richieste e questionari da far compilare a soci e pubblico.</p>
    </div>
    @can('create', \App\Models\ModuloOnline::class)<a href="{{ route('moduli-online.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Nuovo modulo</a>@endcan
</div>
@if ($moduli->isEmpty())
    <p class="text-muted">Nessun modulo.</p>
@else
    <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>Modulo</th><th>Chi può compilarlo</th><th>Stato</th><th class="text-end">Risposte</th></tr></thead>
        <tbody>
            @foreach ($moduli as $modulo)
                @php $chiuso = $modulo->chiusoPerche(null); @endphp
                <tr>
                    <td><a href="{{ route('moduli-online.show', $modulo) }}">{{ $modulo->titolo }}</a></td>
                    <td>{{ \App\Models\ModuloOnline::ACCESSI[$modulo->accesso] }}</td>
                    <td><span class="badge bg-{{ $chiuso === null ? 'success' : 'secondary' }}">{{ $chiuso === null ? 'Aperto' : ($modulo->pubblicato ? 'Chiuso' : 'Bozza') }}</span></td>
                    <td class="text-end">{{ $modulo->risposte_count }}{{ $modulo->limite ? ' di '.$modulo->limite : '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table></div>
    {{ $moduli->links() }}
@endif
@endsection
