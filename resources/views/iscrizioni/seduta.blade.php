@extends('layouts.app')

@section('title', 'Ammissione di nuovi soci')

@php
    use App\Models\CandidatoSeduta;

    $registrata = $seduta?->registrata() ?? false;
    $daApplicare = $candidati->whereNotNull('esito')->whereNull('conclusa_at');
    $inErrore = $daApplicare->whereNotNull('errore');
    $daRiprendere = $daApplicare->whereNull('errore');
    $aperta = $gestisce && ! $registrata && $riunione->stato !== 'annullata';
    $colori = [CandidatoSeduta::AMMESSO => 'success', CandidatoSeduta::RESPINTO => 'danger', CandidatoSeduta::RINVIATO => 'warning'];
    $annoSociale = \App\Services\Tessere\AnnoSociale::delTenant();
    // Anno scritto accanto alla quota: segue la scelta (#268)
    $dataDelibera = old('delibera_data', $riunione->data_ora->toDateString());
    $annoQuota = $annoSociale->etichetta((int) old('anno_tesseramento', $annoSociale->inCorso()));
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div>
        <a href="{{ route('riunioni.show', $riunione) }}" class="text-decoration-none small text-muted"><i class="bi bi-arrow-left me-1"></i>{{ $riunione->titolo }}</a>
        <h1 class="h2 mb-0">Ammissione di nuovi soci</h1>
        <div class="text-muted">{{ $riunione->organoLabel() }} del {{ $riunione->data_ora->format('d/m/Y H:i') }}</div>
    </div>
    @if ($candidati->isNotEmpty())
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('riunioni.ammissioni.pdf', $riunione) }}" class="btn btn-outline-secondary"><i class="bi bi-file-earmark-pdf me-1"></i>{{ $completa ? 'Allegato in PDF' : 'Bozza in PDF' }}</a>
            @if ($completa && $gestisce && $riunione->verbale)
                @can('update', $riunione->verbale)
                    <form method="POST" action="{{ route('riunioni.ammissioni.verbale', $riunione) }}">
                        @csrf
                        <button type="submit" class="btn btn-outline-primary"><i class="bi bi-paperclip me-1"></i>Allega al verbale n. {{ $riunione->verbale->numero_completo }}</button>
                    </form>
                @endcan
            @endif
        </div>
    @endif
</div>


@if ($registrata)
    <div class="card mb-4">
        <div class="card-body">
            <div><strong>Delibera n. {{ $seduta->delibera_numero }} del {{ $seduta->delibera_data?->format('d/m/Y') }}</strong> — favorevoli {{ $seduta->favorevoli }}, contrari {{ $seduta->contrari }}, astenuti {{ $seduta->astenuti }}.</div>
            @if ($seduta->anno_tesseramento && ($seduta->genera_quota || $seduta->genera_tessera))
                <div class="text-muted small mt-1">{{ ucfirst(implode(' e ', array_keys(array_filter(['quota' => $seduta->genera_quota, 'tessera' => $seduta->genera_tessera])))) }} per {{ $annoSociale->conArticolo($seduta->anno_tesseramento) }}{{ $seduta->quota_scadenza ? ', quota da pagare entro il '.$seduta->quota_scadenza->format('d/m/Y') : '' }}.</div>
            @endif
            @if ($completa)
                <div class="text-muted small mt-1">Le decisioni sono state applicate a tutte le domande.{{ $riunione->verbale ? '' : ' Quando generi la bozza del verbale, il PDF viene allegato da solo.' }}</div>
            @endif
        </div>
    </div>
@endif

@if ($daRiprendere->isNotEmpty())
    <div class="alert alert-info d-flex flex-wrap align-items-center gap-2" role="status">
        <span class="me-auto">{{ $daRiprendere->count() === 1 ? 'Resta una domanda' : 'Restano '.$daRiprendere->count().' domande' }} su cui applicare la decisione.</span>
        @if ($gestisce)
            <form method="POST" action="{{ route('riunioni.ammissioni.prosegui', $riunione) }}" id="proseguiAmmissioni">
                @csrf
                <button type="submit" class="btn btn-primary">Continua</button>
            </form>
        @endif
    </div>
@endif
@if ($inErrore->isNotEmpty())
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" role="alert">
        <span class="me-auto">Per {{ $inErrore->count() === 1 ? 'una domanda' : $inErrore->count().' domande' }} la decisione non è stata applicata: il motivo è scritto sotto il nome. Puoi riprovare o togliere la domanda dalla seduta.</span>
        @if ($gestisce)
            <form method="POST" action="{{ route('riunioni.ammissioni.prosegui', $riunione) }}">
                @csrf
                <input type="hidden" name="riprova" value="1">
                <button type="submit" class="btn btn-outline-primary">Riprova</button>
            </form>
        @endif
    </div>
@endif

@if ($candidati->isEmpty())
    <p class="text-muted">Nessuna domanda in questa seduta.{{ $gestisce && $altre->isNotEmpty() ? ' Sceglile dall\'elenco qui sotto.' : '' }}</p>
@else
    {{-- I pulsanti «Togli» stanno dentro il modulo della delibera: usano questi moduli a parte --}}
    @if ($gestisce)
        @foreach ($candidati as $candidato)
            @if ($candidato->esito === null || $candidato->errore)
                <form method="POST" id="togli-{{ $candidato->id }}" action="{{ route('riunioni.ammissioni.togli', [$riunione, $candidato->id]) }}">@csrf @method('DELETE')</form>
            @endif
        @endforeach
    @endif

    <form method="POST" action="{{ route('riunioni.ammissioni.delibera', $riunione) }}" id="moduloDelibera"
          data-conferma="Registrare la delibera? Chi è ammesso diventa socio, chi è respinto non lo diventa, e l'esito parte via email a chi ne ha una.">
        @csrf
        <div class="card mb-4">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span><i class="bi bi-person-check me-2"></i>Candidati <span class="badge bg-secondary">{{ $candidati->count() }}</span></span>
                @if ($aperta && $riunione->isSvolta())
                    <button type="button" class="btn btn-outline-primary" id="tuttiAmmessi">Segna tutti ammessi</button>
                @endif
            </div>
            <ul class="list-group list-group-flush">
                @foreach ($candidati as $candidato)
                    @php
                        $domanda = $candidato->richiesta;
                        $nome = $domanda?->nomeCandidato() ?? '';
                        $entro = $domanda?->isInAttesa() ? $domanda->decidereEntro($giorni) : null;
                        $campo = "candidati[{$candidato->id}]";
                        $chiave = "candidati.{$candidato->id}";
                        $voti = $candidato->voti($seduta);
                    @endphp
                    <li class="list-group-item py-3">
                        <div class="row g-2 align-items-start">
                            <div class="col-lg-4">
                                <div class="fw-semibold">{{ $nome }}</div>
                                <div class="small text-muted">
                                    {{ $candidato->tipo_socio ?? $domanda?->socio?->tipoSocio?->nome ?? 'Tipo di socio non indicato' }} ·
                                    domanda {{ $domanda?->isCartacea() ? 'su carta ' : '' }}del {{ $domanda?->dataDomanda()?->format('d/m/Y') }}
                                </div>
                                @if ($entro)
                                    <div class="small {{ $entro->toDateString() < now('Europe/Rome')->toDateString() ? 'text-danger' : 'text-muted' }}">Da decidere entro il {{ $entro->format('d/m/Y') }}</div>
                                @endif
                                @if ($candidato->errore)
                                    <div class="small text-danger"><i class="bi bi-exclamation-triangle me-1"></i>{{ $candidato->errore }}</div>
                                @elseif ($candidato->esito === null && ! $domanda?->isInAttesa())
                                    <div class="small text-danger">Già decisa fuori da questa seduta: non entra nella delibera.</div>
                                @endif
                            </div>
                            <div class="col-lg-8">
                                @if ($candidato->esito)
                                    <span class="badge text-bg-{{ $colori[$candidato->esito] ?? 'secondary' }}">{{ CandidatoSeduta::ESITI[$candidato->esito] ?? $candidato->esito }}</span>
                                    @if ($voti && $candidato->favorevoli !== null)
                                        <span class="small ms-1">Voto diverso: favorevoli {{ $voti['favorevoli'] }}, contrari {{ $voti['contrari'] }}, astenuti {{ $voti['astenuti'] }}</span>
                                    @endif
                                    @if ($candidato->esito === CandidatoSeduta::RESPINTO && filled($candidato->motivo ?? $domanda?->motivo_rifiuto))
                                        <div class="small mt-1">Motivo: {{ $candidato->motivo ?? $domanda?->motivo_rifiuto }}</div>
                                    @endif
                                    @if ($candidato->esito === CandidatoSeduta::RESPINTO && $candidato->conclusa_at)
                                        <div class="small text-muted mt-1">
                                            {{ ($domanda?->isRifiutata() ? $domanda->socio_id !== null : $candidato->conserva_scheda) ? 'Scheda conservata come «Non ammesso».' : 'Scheda eliminata.' }}
                                            @if ($domanda?->esitoDaComunicare()) Non ha un'email: comunica tu l'esito e il motivo{{ $domanda->ricorso_entro ? ', e che può fare ricorso entro il '.$domanda->ricorso_entro->format('d/m/Y') : '' }}. @endif
                                        </div>
                                    @elseif ($candidato->esito === CandidatoSeduta::AMMESSO && $candidato->conclusa_at && $domanda?->esitoDaComunicare())
                                        <div class="small text-muted mt-1">Non ha un'email: comunica tu l'esito.</div>
                                    @elseif ($candidato->esito === CandidatoSeduta::RINVIATO)
                                        <div class="small text-muted mt-1">La domanda resta in attesa: puoi portarla in un'altra riunione.</div>
                                    @endif
                                @elseif ($aperta && $riunione->isSvolta() && $domanda?->isInAttesa())
                                    <div class="row g-2">
                                        <div class="col-sm-4">
                                            <label class="visually-hidden" for="esito-{{ $candidato->id }}">Esito per {{ $nome }}</label>
                                            <select name="{{ $campo }}[esito]" id="esito-{{ $candidato->id }}" class="form-select esito-candidato @error($chiave.'.esito') is-invalid @enderror" required>
                                                <option value="">Esito…</option>
                                                @foreach (CandidatoSeduta::ESITI as $valore => $etichetta)
                                                    <option value="{{ $valore }}" @selected(old($chiave.'.esito') === $valore)>{{ $etichetta }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-sm-8">
                                            <input type="text" name="{{ $campo }}[motivo]" class="form-control @error($chiave.'.motivo') is-invalid @enderror" maxlength="255" value="{{ old($chiave.'.motivo') }}"
                                                   placeholder="Motivo, se respinto" aria-label="Motivo del rifiuto di {{ $nome }}">
                                        </div>
                                    </div>
                                    @error($chiave.'.esito')<div class="small text-danger mt-1">{{ $message }}</div>@enderror
                                    <div class="solo-respinto mt-2" @if (old($chiave.'.esito') !== CandidatoSeduta::RESPINTO) hidden @endif>
                                        @include('iscrizioni._scheda-respinto', ['id' => 'conserva-'.$candidato->id, 'campo' => $campo.'[conserva]', 'conserva' => (bool) old($chiave.'.conserva', $domanda->isCartacea()), 'soloConserva' => ! $domanda->puoEliminareScheda(auth()->user()), 'spento' => old($chiave.'.esito') !== CandidatoSeduta::RESPINTO])
                                    </div>
                                    <details class="mt-2 small" @if (old($chiave.'.favorevoli') !== null || old($chiave.'.esito') === CandidatoSeduta::RESPINTO) open @endif>
                                        <summary class="py-2">Voto diverso per questo candidato</summary>
                                        <p class="mb-1 nota-respinto" @if (old($chiave.'.esito') !== CandidatoSeduta::RESPINTO) hidden @endif>Per respingere, i contrari devono essere almeno quanti i favorevoli. Se il voto comune è a favore, scrivi qui i voti su questa persona.</p>
                                        <div class="row g-2 mt-1">
                                            @foreach (['favorevoli' => 'Favorevoli', 'contrari' => 'Contrari', 'astenuti' => 'Astenuti'] as $voce => $etichetta)
                                                <div class="col-4">
                                                    <label class="form-label mb-1" for="{{ $voce }}-{{ $candidato->id }}">{{ $etichetta }}</label>
                                                    <input type="number" min="0" max="1000" name="{{ $campo }}[{{ $voce }}]" id="{{ $voce }}-{{ $candidato->id }}" class="form-control" value="{{ old($chiave.'.'.$voce) }}">
                                                </div>
                                            @endforeach
                                        </div>
                                    </details>
                                @endif
                                @if ($gestisce && ($candidato->esito === null || $candidato->errore))
                                    <button type="submit" form="togli-{{ $candidato->id }}" class="btn btn-link text-danger px-0" formnovalidate>Togli dalla seduta<span class="visually-hidden"> {{ $nome }}</span></button>
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>

        @if ($aperta && $riunione->isSvolta())
            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-check2-square me-2"></i>Voto e delibera</div>
                <div class="card-body">
                    <p class="small text-muted">
                        Il voto vale per tutti i candidati, tranne quelli con un voto diverso. Con più favorevoli la domanda è ammessa, con più contrari è respinta; in parità segui lo statuto.
                        {{ $votanti === null ? 'Le presenze non sono segnate: il numero dei voti non viene controllato.' : "Presenti che possono votare sul punto: {$votanti}." }}
                    </p>
                    <div class="row g-3">
                        @foreach (['favorevoli' => 'Favorevoli', 'contrari' => 'Contrari', 'astenuti' => 'Astenuti'] as $voce => $etichetta)
                            <div class="col-4 col-md-2">
                                <label class="form-label" for="voto-{{ $voce }}">{{ $etichetta }}</label>
                                <input type="number" min="0" max="1000" name="{{ $voce }}" id="voto-{{ $voce }}" class="form-control @error($voce) is-invalid @enderror" value="{{ old($voce, $voce === 'favorevoli' ? $votanti : 0) }}" required>
                            </div>
                        @endforeach
                        <div class="col-6 col-md-3">
                            <label class="form-label" for="deliberaNumero">Delibera n.</label>
                            <input type="text" name="delibera_numero" id="deliberaNumero" class="form-control @error('delibera_numero') is-invalid @enderror" maxlength="50" value="{{ old('delibera_numero') }}" placeholder="es. 12/{{ $riunione->data_ora->year }}" required>
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label" for="deliberaData">Data</label>
                            <input type="date" name="delibera_data" id="deliberaData" class="form-control @error('delibera_data') is-invalid @enderror" value="{{ $dataDelibera }}" max="{{ now('Europe/Rome')->toDateString() }}" required>
                        </div>
                        <div class="col-12">
                            <input type="hidden" name="genera_tessera" value="0">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="genera_tessera" value="1" id="generaTessera" @checked(old('genera_tessera'))>
                                <label class="form-check-label" for="generaTessera">Genera subito la tessera a chi è ammesso</label>
                            </div>
                            <input type="hidden" name="genera_quota" value="0">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="genera_quota" value="1" id="generaQuota" @checked(old('genera_quota', '1'))>
                                <label class="form-check-label" for="generaQuota"><span data-testo-anno="Genera la quota associativa {anno}, da pagare">Genera la quota associativa {{ $annoQuota }}, da pagare</span></label>
                            </div>
                        </div>
                        <div class="col-12">
                            @include('iscrizioni._anno-delibera', ['data' => $dataDelibera, 'creaQuota' => (bool) old('genera_quota', '1')])
                        </div>
                    </div>
                </div>
                <div class="card-footer d-flex flex-wrap align-items-center gap-2">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Registra la delibera</button>
                    <span class="small text-muted">Chi è rinviato resta in attesa e non riceve email.</span>
                </div>
            </div>
        @elseif ($aperta)
            <p class="text-muted">I voti e gli esiti si registrano quando la riunione è svolta: dopo la seduta cambia lo stato in <a href="{{ route('riunioni.show', $riunione) }}">Modifica riunione</a>. Intanto puoi stampare la bozza da portare in riunione.</p>
        @endif
    </form>
@endif

@if ($gestisce && $altre->isNotEmpty())
    <form method="POST" action="{{ route('richieste-iscrizione.seduta') }}" class="card mb-4">
        @csrf
        <input type="hidden" name="riunione_id" value="{{ $riunione->id }}">
        <div class="card-header"><i class="bi bi-hourglass-split me-2"></i>Altre domande in attesa</div>
        <ul class="list-group list-group-flush">
            @foreach ($altre as $domanda)
                <li class="list-group-item">
                    <div class="form-check py-1">
                        <input class="form-check-input" type="checkbox" name="richieste[]" value="{{ $domanda->id }}" id="domanda-{{ $domanda->id }}">
                        <label class="form-check-label" for="domanda-{{ $domanda->id }}">{{ $domanda->nomeCandidato() }}
                            <span class="small text-muted d-block">{{ $domanda->socio?->tipoSocio?->nome ?? 'Tipo di socio non indicato' }} · domanda {{ $domanda->isCartacea() ? 'su carta ' : '' }}del {{ $domanda->dataDomanda()?->format('d/m/Y') }}</span>
                        </label>
                    </div>
                </li>
            @endforeach
        </ul>
        <div class="card-footer"><button type="submit" class="btn btn-outline-primary">Porta in seduta le domande scelte</button></div>
    </form>
@endif
@endsection

@push('scripts')
<script src="{{ asset('assets/js/anno-delibera.js') }}"></script>
<script @cspNonce>
    // Chi è respinto di solito ha voti suoi: i campi si aprono da soli
    function mostraVoto(esito) {
        var voto = esito.closest('li').querySelector('details');
        var respinto = esito.value === 'respinto';
        voto.querySelector('.nota-respinto').hidden = !respinto;
        var scheda = esito.closest('li').querySelector('.solo-respinto');
        scheda.hidden = !respinto;
        // Spento non parte: vedi sotto, il limite di campi di PHP
        scheda.querySelector('select').disabled = !respinto;
        if (respinto) voto.open = true;
        avvisaEliminazione();
    }
    // Prima di registrare si legge quante schede spariscono
    var modulo = document.getElementById('moduloDelibera');
    var conferma = modulo?.dataset.conferma;
    function avvisaEliminazione() {
        var daEliminare = document.querySelectorAll('.solo-respinto:not([hidden]) .scelta-scheda option[value="0"]:checked').length;
        modulo.dataset.conferma = conferma + (daEliminare === 0 ? '' : '\n\nATTENZIONE: ' + (daEliminare === 1 ? 'una scheda verrà eliminata' : daEliminare + ' schede verranno eliminate') + ' definitivamente, documenti compresi. Non si torna indietro.');
    }
    document.querySelectorAll('.scelta-scheda').forEach(function (scelta) { scelta.addEventListener('change', avvisaEliminazione); });
    if (modulo) avvisaEliminazione();
    var esiti = document.querySelectorAll('.esito-candidato');
    esiti.forEach(function (esito) { esito.addEventListener('change', function () { mostraVoto(esito); }); });
    document.getElementById('tuttiAmmessi')?.addEventListener('click', function () {
        esiti.forEach(function (esito) { esito.value = 'ammesso'; mostraVoto(esito); });
    });
    // I campi vuoti non partono: con molti candidati supererebbero il limite di campi di PHP
    document.getElementById('moduloDelibera')?.addEventListener('formdata', function (evento) {
        Array.from(evento.formData.entries()).forEach(function (voce) {
            if (voce[1] === '' && voce[0].startsWith('candidati[')) evento.formData.delete(voce[0]);
        });
    });
    // Con molte domande il lavoro va avanti da solo, un gruppo per volta
    var prosegui = document.getElementById('proseguiAmmissioni');
    if (prosegui) setTimeout(function () { prosegui.submit(); }, 800);
</script>
@endpush
