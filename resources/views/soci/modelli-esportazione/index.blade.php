@extends('layouts.app')

@section('title', 'Modelli di esportazione')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <div>
        <h1 class="h2">Modelli di esportazione</h1>
        <p class="text-muted mb-0">Scegli una volta colonne, ordine e intestazioni per l'ente, l'assicurazione o il Comune. Poi usa «Con modello» negli elenchi di soci, tessere e tesseramenti sportivi: esce ciò che vedi con i filtri attivi.</p>
    </div>
    <a href="{{ route('modelli-esportazione.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Nuovo modello</a>
</div>

@include('partials.flash')

@forelse ($modelli as $modello)
    <div class="card mb-3"><div class="card-body d-flex flex-wrap justify-content-between gap-3">
        <div class="min-w-0">
            <h2 class="h5 mb-1">{{ $modello->nome }}
                <span class="badge bg-light text-dark border">{{ \App\Models\ModelloEsportazione::FORMATI[$modello->formato] }}</span>
                @if ($modello->isCondiviso())<span class="badge bg-light text-dark border">Condiviso</span>@endif
            </h2>
            <p class="text-muted small mb-0 text-break">{{ count($modello->colonne) }} {{ count($modello->colonne) === 1 ? 'colonna' : 'colonne' }}: {{ \Illuminate\Support\Str::limit(implode(', ', array_column($modello->colonne, 'intestazione')), 160) }}</p>
            @if ($senzaDato[$modello->id] !== [])
                <p class="text-warning-emphasis small mb-0 mt-1"><i class="bi bi-exclamation-triangle me-1"></i>Senza più un dato, escono vuote: {{ implode(', ', $senzaDato[$modello->id]) }}. Il campo è stato eliminato o la modalità sportiva è spenta.</p>
            @endif
            @cannot('view', $modello)
                <p class="text-muted small mb-0 mt-1"><i class="bi bi-lock me-1"></i>Contiene dati che non puoi vedere: servono i permessi su quote, tessere o tesseramenti.</p>
            @endcannot
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-start">
            @can('update', $modello)<a href="{{ route('modelli-esportazione.edit', $modello) }}" class="btn btn-outline-secondary">Modifica</a>@endcan
            @can('view', $modello)
                <form method="POST" action="{{ route('modelli-esportazione.duplica', $modello) }}">@csrf<button type="submit" class="btn btn-outline-secondary">Duplica</button></form>
            @endcan
            @can('delete', $modello)
                <form method="POST" action="{{ route('modelli-esportazione.destroy', $modello) }}" data-conferma="Eliminare il modello «{{ $modello->nome }}»?">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Elimina</button></form>
            @endcan
        </div>
    </div></div>
@empty
    <div class="text-center text-muted py-5"><i class="bi bi-layout-three-columns fs-3 d-block mb-2"></i>Nessun modello. Creane uno per il prossimo elenco da consegnare.</div>
@endforelse
@endsection
