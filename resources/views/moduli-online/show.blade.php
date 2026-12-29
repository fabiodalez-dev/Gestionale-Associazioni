@extends('layouts.app')

@section('title', $modulo->titolo.' - '.session('app_name', config('app.name')))

@section('content')
@php
    $chiuso = $modulo->chiusoPerche(null);
    $link = route('pubblico.moduli.show', array_filter([$associazione->slug, $modulo->id, 'invito' => $modulo->accesso === \App\Models\ModuloOnline::INVITO ? $modulo->invito : null]));
@endphp
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <a class="small" href="{{ route('moduli-online.index') }}"><i class="bi bi-arrow-left me-1"></i>Moduli online</a>
        <h1 class="h2">{{ $modulo->titolo }}</h1>
        <p class="text-muted mb-0">{{ \App\Models\ModuloOnline::ACCESSI[$modulo->accesso] }}, {{ $totale }}{{ $modulo->limite ? ' di '.$modulo->limite : '' }} risposte. {{ $chiuso ?? 'Aperto.' }}</p>
    </div>
    <div class="d-flex gap-2">
        @can('risposte', $modulo)<a href="{{ route('moduli-online.export', $modulo) }}" class="btn btn-outline-secondary"><i class="bi bi-download me-1"></i>Scarica in CSV</a>@endcan
        @can('update', $modulo)<a href="{{ route('moduli-online.edit', $modulo) }}" class="btn btn-outline-primary">Modifica</a>@endcan
    </div>
</div>

@if (! $modulo->pubblicato)
    <div class="alert alert-info">È una bozza: per farlo compilare pubblicalo da Modifica.</div>
@elseif ($associazione->frontend_pubblico_attivo)
    @if ($modulo->accesso !== \App\Models\ModuloOnline::INVITO || auth()->user()?->can('update', $modulo))
        <div class="mb-3"><label class="form-label" for="link">Link da mandare</label><input type="text" class="form-control" id="link" value="{{ $link }}" readonly></div>
    @endif
    @if ($modulo->accesso === \App\Models\ModuloOnline::PUBBLICO && \App\Support\PaginaIncorporata::protetta() && \App\Support\RitornoSito::origine($associazione) !== null)
        <div class="mb-3">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <label class="form-label mb-0" for="codice_modulo">Codice per mostrarlo in una pagina di {{ \App\Support\RitornoSito::origine($associazione) }}</label>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-copia-da="codice_modulo" data-copia-feedback="Copiato" data-copia-ripristina="2000">Copia</button>
            </div>
            <textarea class="form-control form-control-sm font-monospace" id="codice_modulo" rows="3" readonly>{{ \App\Support\PaginaIncorporata::codice($associazione, 'modulo-'.$modulo->id, $modulo->titolo, 'pubblico.moduli.show', ['modulo' => $modulo->id]) }}</textarea>
            <div class="form-text">In WordPress: blocco «HTML personalizzato». Si compila lì solo se sito e gestionale hanno lo stesso dominio; altrimenti c'è un pulsante che apre il modulo a pagina intera.</div>
        </div>
    @endif
@elseif ($modulo->accesso === \App\Models\ModuloOnline::INVITO)
    <div class="alert alert-warning">Il sito pubblico è spento: chi ha il link non può aprire il modulo.</div>
@else
    <div class="alert alert-warning">Il sito pubblico è spento: il modulo si compila solo in area soci.</div>
@endif

@if ($risposte === null)
    <p class="text-muted">Le risposte le legge chi può modificare i moduli.</p>
@elseif ($risposte->isEmpty())
    <p class="text-muted">Ancora nessuna risposta.</p>
@else
    @foreach ($risposte as $risposta)
        <div class="card mb-2"><div class="card-body">
            <div class="d-flex justify-content-between gap-2 mb-2">
                <strong>@if ($risposta->socio)<a href="{{ route('soci.show', $risposta->socio) }}">{{ $risposta->socio->nome_completo }}</a>@else Senza socio @endif</strong>
                <span class="small text-muted">{{ $risposta->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}</span>
            </div>
            <dl class="row mb-0">
                @foreach ($risposta->dati as $id => $voce)
                    @php $file = in_array($voce['tipo'], ['file', 'firma'], true) ? $risposta->file($id) : null; @endphp
                    <dt class="col-md-4">{{ $voce['etichetta'] }}</dt>
                    <dd class="col-md-8 text-break">@if ($file)<a href="{{ route('allegati.download', ['risposte-modulo', $risposta->id, $file->id]) }}">{{ $risposta->testo($id) }}</a>@else{!! nl2br(e($risposta->testo($id) ?: '—')) !!}@endif</dd>
                @endforeach
            </dl>
            @can('delete', $risposta)<form method="POST" action="{{ route('moduli-online.risposte.destroy', $risposta) }}" data-conferma="Eliminare questa risposta?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan
        </div></div>
    @endforeach
    {{ $risposte->links() }}
@endif

@can('delete', $modulo)
    <form method="POST" action="{{ route('moduli-online.destroy', $modulo) }}" class="mt-4" data-conferma="Eliminare il modulo e tutte le risposte?">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Elimina il modulo</button></form>
@endcan
@endsection
