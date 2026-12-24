{{-- Codice fiscale di chi ha pagato, per la nota per la detrazione in attesa (modalità ASD/SSD) --}}
@extends('layouts.app')

@section('title', 'Codice fiscale di chi ha pagato')

@section('content')
<div class="page-head">
    <div>
        <div class="crumb">Economia / <a href="{{ route('quote.index') }}">Quote e pagamenti</a> / <span>Ricevuta n. {{ $ricevuta->numero_completo }}</span></div>
        <h1>Codice fiscale di chi ha pagato</h1>
    </div>
</div>

<div class="card" data-pagante-ricevuta>
    <div class="card-body">
        <p>
            La ricevuta n. {{ $ricevuta->numero_completo }} ({{ $quota->tipo }}, € {{ number_format((float) $ricevuta->importo, 2, ',', '.') }})
            deve riportare la nota per la detrazione delle spese sportive, che chiede il codice fiscale di chi ha pagato:
            <strong>{{ $ricevuta->pagante_nome }}</strong>.
        </p>
        <p class="text-muted small">
            Il nome resta quello registrato con il pagamento, già scritto nella nota. Salvato il codice fiscale, la nota si aggiunge alla ricevuta;
            una copia già inviata per email o scaricata prima non ha la nota e va mandata di nuovo.
        </p>
        <form method="POST" action="{{ route('quote.ricevuta.pagante.update', $quota) }}" class="row g-3">
            @csrf
            @if (request('da') === 'socio')<input type="hidden" name="da" value="socio">@endif
            @method('PUT')
            <div class="col-md-4">
                <label class="form-label" for="pagante_codice_fiscale">Codice fiscale di {{ $ricevuta->pagante_nome }}</label>
                <input type="text" class="form-control text-uppercase @error('pagante_codice_fiscale') is-invalid @enderror" id="pagante_codice_fiscale"
                       name="pagante_codice_fiscale" maxlength="16" required value="{{ old('pagante_codice_fiscale') }}">
                @error('pagante_codice_fiscale')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-primary">Salva e aggiungi la nota</button>
                <a href="{{ url()->previous() }}" class="btn btn-outline-secondary">Annulla</a>
            </div>
        </form>
    </div>
</div>
@endsection
