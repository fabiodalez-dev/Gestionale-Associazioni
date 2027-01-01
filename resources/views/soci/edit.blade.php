@extends('layouts.app')

@section('title', 'Modifica Socio - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-pencil me-2"></i>Modifica Socio — {{ $socio->nome_completo }}</h1>
        <div class="d-flex gap-2">
            <a href="{{ route('soci.show', $socio) }}" class="btn btn-outline-secondary"><i class="bi bi-eye me-1"></i>Dettaglio</a>
            <a href="{{ route('soci.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Lista</a>
        </div>
    </div>

    {{-- Azioni rapide pre-iscrizione in modifica (spec §2.6) --}}
    @if (in_array($socio->stato, [\App\Models\Socio::STATO_IN_ATTESA, \App\Models\Socio::STATO_IN_ATTESA_DI_PAGAMENTO], true))
        <div class="alert alert-warning d-flex gap-2 align-items-center flex-wrap">
            <span><i class="bi bi-hourglass-split me-1"></i>Socio in stato <strong>{{ $socio->stato }}</strong>.</span>
            @if ($socio->domandaDaDecidere())
                <span>C'è una domanda di iscrizione da decidere: l'esito si dà in <a href="{{ route('richieste-iscrizione.index') }}" class="alert-link">Richieste iscrizione</a>.</span>
            @else
            @if ($socio->stato === \App\Models\Socio::STATO_IN_ATTESA)
                <form method="POST" action="{{ route('soci.approva', $socio) }}" class="d-inline">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-success">Approva pre-iscrizione</button>
                </form>
            @endif
            @can('delete', $socio)
            <form method="POST" action="{{ route('soci.rifiuta', $socio) }}" class="d-inline"
                  data-conferma="Rifiutare ed eliminare definitivamente questa pre-iscrizione?">
                @csrf
                <button type="submit" class="btn btn-sm btn-outline-danger">Rifiuta</button>
            </form>
            @endcan
            @if ($socio->stato === \App\Models\Socio::STATO_IN_ATTESA)
                <span class="small">Ha presentato la domanda su carta e decide il direttivo? Registrala in <a href="{{ route('richieste-iscrizione.index') }}#cartacee" class="alert-link">Richieste iscrizione</a>.</span>
            @endif
            @endif
        </div>
    @endif

    <form method="POST" action="{{ route('soci.update', $socio) }}" data-cf-compila data-socio-id="{{ $socio->id }}" data-verifica-url="{{ route('soci.verifica-dati') }}"
          data-calcolo-cf="{{ route('soci.calcolo-codice-fiscale') }}" data-calcolo-cf-auto>
        @csrf
        @method('PUT')
        @include('soci.partials.form')
        <div class="mb-4">
            <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Salva Modifiche</button>
        </div>
    </form>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/nuova-iscrizione.js') }}"></script>
<script src="{{ asset('assets/js/calcolo-codice-fiscale.js') }}"></script>
@endpush
