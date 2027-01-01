@extends('layouts.app')

@section('title', $beneficiario->exists ? 'Beneficiario '.$beneficiario->codice : 'Nuovo beneficiario')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">{{ $beneficiario->exists ? 'Beneficiario '.$beneficiario->codice : 'Nuovo beneficiario' }}</h1>
    @if ($beneficiario->exists && $beneficiario->chiuso_il === null)
        <a href="{{ route('beneficiari.consegna', ['codice' => $beneficiario->codice]) }}" class="btn btn-primary">Registra un servizio</a>
    @endif
</div>
@include('beneficiari._menu')
@if ($beneficiario->ridotto_il !== null)
    <div class="alert alert-info">I dati di questa persona sono stati cancellati il {{ \App\Support\OraItaliana::di($beneficiario->ridotto_il)?->format('d/m/Y') }}. Restano i servizi, per i conteggi.</div>
@else
    <div class="card mb-4"><div class="card-body">
        <form method="POST" action="{{ $beneficiario->exists ? route('beneficiari.update', $beneficiario) : route('beneficiari.store') }}">
            @csrf
            @if ($beneficiario->exists) @method('PUT') @endif
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label" for="tipo">Chi è</label>
                    <select class="form-select" id="tipo" name="tipo">
                        @foreach (\App\Models\Beneficiario::TIPI as $valore => $nome)<option value="{{ $valore }}" @selected(old('tipo', $beneficiario->tipo) === $valore)>{{ $nome }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="componenti">Persone nel nucleo</label>
                    <input type="number" class="form-control @error('componenti') is-invalid @enderror" id="componenti" name="componenti" min="1" max="50" value="{{ old('componenti', $beneficiario->componenti) }}" required>
                    @error('componenti')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="chiuso_il">Chiusa il</label>
                    <input type="date" class="form-control @error('chiuso_il') is-invalid @enderror" id="chiuso_il" name="chiuso_il" value="{{ old('chiuso_il', $beneficiario->chiuso_il?->toDateString()) }}">
                    @error('chiuso_il')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                @if ($soloCodice)
                    <div class="col-12"><p class="text-muted mb-0">L'associazione usa solo i codici: nome e recapiti si tengono fuori dal gestionale.@if (filled($beneficiario->dati)) Questa scheda ha ancora un nome, scritto prima: per toglierlo cancella i dati qui sotto.@endif</p></div>
                @else
                    <div class="col-md-6"><label class="form-label" for="nome">Nome</label><input type="text" class="form-control" id="nome" name="nome" maxlength="200" autocomplete="off" value="{{ old('nome', $beneficiario->dati['nome'] ?? '') }}"></div>
                    <div class="col-md-6"><label class="form-label" for="recapito">Recapito</label><input type="text" class="form-control" id="recapito" name="recapito" maxlength="255" autocomplete="off" value="{{ old('recapito', $beneficiario->dati['recapito'] ?? '') }}"></div>
                    <div class="col-12">
                        <label class="form-label" for="note">Note</label>
                        <textarea class="form-control" id="note" name="note" rows="3" maxlength="1000" aria-describedby="note_aiuto">{{ old('note', $beneficiario->dati['note'] ?? '') }}</textarea>
                        <div class="form-text" id="note_aiuto">Solo ciò che serve per dare il servizio. Non scrivere diagnosi, origine, religione o situazione giudiziaria.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="informativa_il">Informativa sulla privacy consegnata il</label>
                        <input type="date" class="form-control @error('informativa_il') is-invalid @enderror" id="informativa_il" name="informativa_il" value="{{ old('informativa_il', $beneficiario->informativa_il?->toDateString()) }}">
                        @error('informativa_il')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                @endif
            </div>
            <button type="submit" class="btn btn-primary mt-3">Salva</button>
        </form>
    </div></div>
@endif
@if ($beneficiario->exists)
    @if ($beneficiario->ridotto_il === null)
        <div class="d-flex flex-wrap gap-2 mb-4">
            @if ($beneficiario->chiuso_il === null)
                <form method="POST" action="{{ route('beneficiari.tessera', $beneficiario) }}" data-conferma="Se ne hai già stampata una, smette di valere. Continuare?">@csrf<button type="submit" class="btn btn-outline-primary">{{ $beneficiario->token === null ? 'Crea la tessera' : 'Rifai la tessera' }}</button></form>
            @endif
            <form method="POST" action="{{ route('beneficiari.destroy', $beneficiario) }}" data-conferma="Cancellare per sempre i dati di questa persona?">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Cancella i dati</button></form>
        </div>
    @endif
    <h2 class="h5">Servizi dati</h2>
    @if ($interventi->isEmpty())
        <p class="text-muted">Nessun servizio registrato.</p>
    @else
        <div class="table-responsive">
            <table class="table align-middle">
                <thead><tr><th>Data</th><th>Servizio</th><th>Quantità</th><th>Progetto</th><th>Volontario</th><th></th></tr></thead>
                <tbody>
                    @foreach ($interventi as $i)
                        <tr>
                            <td>{{ $i->data->format('d/m/Y') }}</td>
                            <td>{{ $i->tipo?->nome }}</td>
                            <td>{{ rtrim(rtrim(number_format((float) $i->quantita, 2, ',', '.'), '0'), ',') }} {{ $i->tipo?->unita }}</td>
                            <td>{{ $i->progetto->nome ?? '—' }}</td>
                            <td>{{ $i->socio->nome_completo ?? '—' }}</td>
                            <td class="text-end"><form method="POST" action="{{ route('beneficiari.interventi.destroy', $i) }}" data-conferma="Togliere questo servizio?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Togli</button></form></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endif
@endsection
