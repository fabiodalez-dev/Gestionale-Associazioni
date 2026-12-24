@extends('layouts.app')

@section('title', 'Mappatura colonne import - '.session('app_name', config('app.name')))

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-diagram-3 me-2"></i>Mappatura colonne: {{ $nomeFile }}</h1>
        <a href="{{ route('soci.import') }}" class="btn btn-outline-secondary"><i class="bi bi-x-lg me-1"></i>Annulla</a>
    </div>

    @if ($erroriMappatura !== [])
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0 ps-3">
                @foreach ($erroriMappatura as $errore)
                    <li>{{ $errore }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <p class="text-muted">
        Per ogni colonna del file scegli il campo del socio in cui importarla. Le colonne riconosciute sono già
        preselezionate; scegli «Non importare» per ignorare una colonna. Sono obbligatori:
        @foreach ($campiObbligatori as $campo)
            <strong>{{ $campi[$campo] }}</strong>@if (! $loop->last), @endif
        @endforeach
        e almeno una colonna tra email, codice fiscale e numero socio.
    </p>

    <form method="POST" action="{{ route('soci.import.anteprima') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <div class="card mb-3">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th style="width:80px">Colonna</th><th>Intestazione nel file</th><th style="width:45%">Campo del socio</th></tr></thead>
                    <tbody>
                        @foreach ($intestazioni as $indice => $intestazione)
                            <tr>
                                <td class="text-muted">{{ $indice + 1 }}</td>
                                <td><label for="mappatura-{{ $indice }}">{{ $intestazione !== '' ? $intestazione : '(senza intestazione)' }}</label></td>
                                <td>
                                    <select class="form-select form-select-sm" id="mappatura-{{ $indice }}" name="mappatura[{{ $indice }}]">
                                        <option value="">— Non importare —</option>
                                        <optgroup label="Campi del socio">
                                            @foreach ($campi as $campo => $etichetta)
                                                <option value="{{ $campo }}" @selected(($mappatura[$indice] ?? null) === $campo)>
                                                    {{ $etichetta }}@if (in_array($campo, $campiObbligatori, true)) *@endif
                                                </option>
                                            @endforeach
                                        </optgroup>
                                        @if ($campiPersonalizzati->isNotEmpty())
                                            <optgroup label="Campi personalizzati">
                                                @foreach ($campiPersonalizzati as $campoPersonalizzato)
                                                    @php $valore = \App\Services\Soci\IntestazioniImportSoci::PREFISSO_CAMPO_PERSONALIZZATO.$campoPersonalizzato->id; @endphp
                                                    <option value="{{ $valore }}" @selected(($mappatura[$indice] ?? null) === $valore)>{{ $campoPersonalizzato->nome_campo }}</option>
                                                @endforeach
                                            </optgroup>
                                        @endif
                                    </select>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <button type="submit" class="btn btn-primary"><i class="bi bi-search me-1"></i>Mostra anteprima</button>
        <a href="{{ route('soci.import') }}" class="btn btn-outline-secondary ms-2">Annulla</a>
    </form>
@endsection
