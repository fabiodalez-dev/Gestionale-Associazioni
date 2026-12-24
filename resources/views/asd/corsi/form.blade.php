@extends('layouts.app')

@section('title', ($corso->exists ? 'Modifica corso' : 'Nuovo corso').' - '.session('app_name', config('app.name')))

@section('content')
@php $asdAttiva = \App\Support\ModalitaAsdAttiva::per(session('associazione_id')); @endphp
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom gap-2">
    <h1 class="h2"><i class="bi bi-calendar2-week me-2"></i>{{ $corso->exists ? 'Modifica corso' : 'Nuovo corso' }}</h1>
    <a href="{{ $corso->exists ? route('corsi.show', $corso) : route('corsi.index') }}" class="btn btn-outline-secondary">Annulla</a>
</div>

<form method="POST" action="{{ $corso->exists ? route('corsi.update', $corso) : route('corsi.store') }}" class="row g-3" style="max-width: 60rem">
    @csrf
    @if ($corso->exists)
        @method('PUT')
    @endif
    <div class="col-md-8">
        <label class="form-label" for="corso-nome">Nome</label>
        <input type="text" class="form-control @error('nome') is-invalid @enderror" id="corso-nome" name="nome" maxlength="150" required value="{{ old('nome', $corso->nome) }}">
        @error('nome')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label" for="corso-tipo">Tipo</label>
        <select class="form-select @error('tipo') is-invalid @enderror" id="corso-tipo" name="tipo">
            @foreach (\App\Models\Corso::TIPI as $valore => $etichetta)
                <option value="{{ $valore }}" @selected(old('tipo', $corso->tipo) === $valore)>{{ $etichetta }}</option>
            @endforeach
        </select>
        @error('tipo')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="corso-disciplina">Disciplina</label>
        <input type="text" class="form-control @error('disciplina') is-invalid @enderror" id="corso-disciplina" name="disciplina" maxlength="100" value="{{ old('disciplina', $corso->disciplina) }}">
        @error('disciplina')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="corso-sede">Sede</label>
        <select class="form-select @error('sede_id') is-invalid @enderror" id="corso-sede" name="sede_id">
            <option value="">Tutta l'associazione</option>
            @foreach ($sedi as $sede)
                <option value="{{ $sede->id }}" @selected(old('sede_id', $corso->sede_id) === $sede->id)>{{ $sede->nome }}</option>
            @endforeach
        </select>
        @error('sede_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label" for="corso-stagione">{{ $annoSociale->stagionale() ? 'Stagione' : 'Anno' }}</label>
        @php $stagioneScelta = (int) old('stagione', $corso->stagione ?? $annoSociale->corrente()); @endphp
        <select class="form-select @error('stagione') is-invalid @enderror" id="corso-stagione" name="stagione">
            @foreach (collect([$annoSociale->corrente() + 1, $annoSociale->corrente(), $annoSociale->corrente() - 1, $stagioneScelta])->unique()->sortDesc() as $s)
                <option value="{{ $s }}" @selected($s === $stagioneScelta)>{{ $annoSociale->etichetta($s) }}</option>
            @endforeach
        </select>
        @error('stagione')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label" for="corso-inizio">Data di inizio</label>
        <input type="date" class="form-control @error('data_inizio') is-invalid @enderror" id="corso-inizio" name="data_inizio" value="{{ old('data_inizio', $corso->data_inizio?->toDateString()) }}">
        @error('data_inizio')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label" for="corso-fine">Data di fine</label>
        <input type="date" class="form-control @error('data_fine') is-invalid @enderror" id="corso-fine" name="data_fine" value="{{ old('data_fine', $corso->data_fine?->toDateString()) }}">
        @error('data_fine')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label" for="corso-capienza">Posti</label>
        <input type="number" class="form-control @error('capienza') is-invalid @enderror" id="corso-capienza" name="capienza" min="1" value="{{ old('capienza', $corso->capienza) }}">
        @error('capienza')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Vuoto: senza limite. Oltre i posti le iscrizioni vanno in lista d'attesa.</div>
    </div>
    <div class="col-md-4">
        <label class="form-label" for="corso-eta-min">Età da</label>
        <input type="number" class="form-control @error('eta_min') is-invalid @enderror" id="corso-eta-min" name="eta_min" min="0" max="120" value="{{ old('eta_min', $corso->eta_min) }}">
        @error('eta_min')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label" for="corso-eta-max">Età fino a</label>
        <input type="number" class="form-control @error('eta_max') is-invalid @enderror" id="corso-eta-max" name="eta_max" min="0" max="120" value="{{ old('eta_max', $corso->eta_max) }}">
        @error('eta_max')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    @if ($asdAttiva)
    <div class="col-md-6">
        <label class="form-label" for="corso-certificato">Certificato medico richiesto</label>
        <select class="form-select @error('certificato_richiesto') is-invalid @enderror" id="corso-certificato" name="certificato_richiesto">
            @foreach (\App\Models\Corso::CERTIFICATI as $valore => $etichetta)
                <option value="{{ $valore }}" @selected(old('certificato_richiesto', $corso->certificato_richiesto) === $valore)>{{ $etichetta }}</option>
            @endforeach
        </select>
        @error('certificato_richiesto')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">All'iscrizione chi vede i documenti riceve un avviso se il certificato del socio non va bene.</div>
    </div>
    @endif
    <div class="col-md-6">
        <label class="form-label" for="corso-stato">Stato</label>
        <select class="form-select @error('stato') is-invalid @enderror" id="corso-stato" name="stato">
            @foreach (\App\Models\Corso::STATI as $valore => $etichetta)
                <option value="{{ $valore }}" @selected(old('stato', $corso->stato) === $valore)>{{ $etichetta }}</option>
            @endforeach
        </select>
        @error('stato')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Un corso archiviato non accetta iscrizioni.</div>
    </div>
    @if ($asdAttiva)
    <div class="col-md-6">
        <label class="form-label" for="corso-natura">Natura fiscale delle quote</label>
        <select class="form-select @error('natura') is-invalid @enderror" id="corso-natura" name="natura">
            @foreach (\App\Settings\AsdFiscoSettings::NATURE as $valore => $etichetta)
                <option value="{{ $valore }}" @selected(old('natura', $corso->natura ?? \App\Settings\AsdFiscoSettings::NATURA_ISTITUZIONALE) === $valore)>{{ $etichetta }}</option>
            @endforeach
        </select>
        @error('natura')<div class="invalid-feedback">{{ $message }}</div>@enderror
        <div class="form-text">Passa alle quote delle iscrizioni e alle ricevute; un piano può indicarne una diversa. Da far verificare al consulente.</div>
    </div>
    @endif
    <div class="col-12">
        <label class="form-label" for="corso-descrizione">Descrizione</label>
        <textarea class="form-control @error('descrizione') is-invalid @enderror" id="corso-descrizione" name="descrizione" rows="3">{{ old('descrizione', $corso->descrizione) }}</textarea>
        @error('descrizione')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <fieldset class="col-12 border rounded p-3">
        <legend class="fs-6 float-none w-auto px-2 mb-0">Sito e iscrizioni online</legend>
        <div class="row g-3">
            @foreach ([
                'sul_sito' => 'Mostra il corso sul sito pubblico',
                'iscrizioni_online' => 'I soci si iscrivono dal sito o dall\'area soci',
                'iscrizioni_approvazione' => 'Ogni richiesta va approvata dalla segreteria',
            ] as $campo => $etichetta)
                <div class="col-12"><div class="form-check form-switch">
                    <input type="hidden" name="{{ $campo }}" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="corso-{{ $campo }}" name="{{ $campo }}" value="1" @checked(old($campo, $corso->{$campo}))>
                    <label class="form-check-label" for="corso-{{ $campo }}">{{ $etichetta }}</label>
                </div></div>
            @endforeach
            <div class="col-md-4">
                <label class="form-label" for="corso-iscrizioni-dal">Iscrizioni dal</label>
                <input type="date" class="form-control @error('iscrizioni_dal') is-invalid @enderror" id="corso-iscrizioni-dal" name="iscrizioni_dal" value="{{ old('iscrizioni_dal', $corso->iscrizioni_dal?->toDateString()) }}">
                @error('iscrizioni_dal')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label class="form-label" for="corso-iscrizioni-al">Iscrizioni fino al</label>
                <input type="date" class="form-control @error('iscrizioni_al') is-invalid @enderror" id="corso-iscrizioni-al" name="iscrizioni_al" value="{{ old('iscrizioni_al', $corso->iscrizioni_al?->toDateString()) }}">
                @error('iscrizioni_al')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-4">
                <label class="form-label" for="corso-giorni-pagamento">Giorni per pagare</label>
                <input type="number" class="form-control @error('iscrizioni_giorni_pagamento') is-invalid @enderror" id="corso-giorni-pagamento" name="iscrizioni_giorni_pagamento" min="1" max="60" value="{{ old('iscrizioni_giorni_pagamento', $corso->iscrizioni_giorni_pagamento) }}">
                @error('iscrizioni_giorni_pagamento')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">Se la prima quota non arriva in tempo il posto si libera; se un pagamento online è già aperto si aspetta un giorno. Vuoto: nessun termine. Con il bonifico lascia qualche giorno in più.</div>
            </div>
        </div>
    </fieldset>
    <div class="col-12">
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Salva</button>
    </div>
</form>
@endsection
