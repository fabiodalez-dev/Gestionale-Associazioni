{{--
    Anno di quota e tessera quando la delibera è di un anno già finito (#268).
    Vuole $annoSociale, $data (data della delibera, Y-m-d o null) e $creaQuota.
    anno-delibera.js lo aggiorna quando cambiano la data o la spunta sulla quota.
--}}
@php
    $inCorso = $annoSociale->inCorso();
    $dellaDelibera = $annoSociale->dellaDelibera($data);
    $diversi = $dellaDelibera !== $inCorso;
    $finito = $diversi && (int) old('anno_tesseramento', $inCorso) === $dellaDelibera;
    $nome = ucfirst($annoSociale->nome());
    // Con la tessera che dura un anno dall'emissione la scadenza non dipende dall'anno
    $associazioneQuota = \App\Models\Associazione::query()->find(session('associazione_id'));
    $prossimo = \App\Services\Iscrizioni\AnnoProssimo::sceglibile($associazioneQuota);
    $tesseraAnnuale = $associazioneQuota?->tesseramento()->scadenzaAnnuale();
@endphp
<fieldset class="alert alert-warning mb-0" data-anno-delibera data-in-corso="{{ $inCorso }}" data-inizio="{{ $annoSociale->inizio($inCorso)->format('m-d') }}"
          data-cifre="{{ $annoSociale->sociale() ? 4 : ($annoSociale->stagionale() ? 2 : 0) }}" @if (! $diversi) hidden @endif>
    <legend class="fs-6 mb-2">Alla data della delibera era ancora in corso {{ $annoSociale->nomeConArticolo() }} <strong data-anno-finito>{{ $annoSociale->etichetta($dellaDelibera) }}</strong>, oggi {{ $annoSociale->conArticolo($inCorso) }}. Per quale dei due creare quota e tessera?</legend>
    <div class="form-check">
        <input class="form-check-input" type="radio" name="anno_tesseramento" value="{{ $inCorso }}" id="annoInCorso" @checked(! $finito) @disabled(! $diversi)>
        <label class="form-check-label" for="annoInCorso">{{ $nome }} {{ $annoSociale->etichetta($inCorso) }}, in corso</label>
    </div>
    <div class="form-check">
        <input class="form-check-input" type="radio" name="anno_tesseramento" value="{{ $dellaDelibera }}" id="annoFinito" @checked($finito) @disabled(! $diversi)>
        <label class="form-check-label" for="annoFinito">{{ $nome }} <span data-anno-finito>{{ $annoSociale->etichetta($dellaDelibera) }}</span></label>
    </div>
    <p class="small mt-2 mb-0">Se scegli <span data-anno-finito>{{ $annoSociale->etichetta($dellaDelibera) }}</span>{{ $tesseraAnnuale ? ',' : ' la tessera nasce già scaduta e' }} per {{ $annoSociale->conArticolo($inCorso) }} servirà un'altra quota.</p>
    @error('anno_tesseramento')<div class="small text-danger mt-1">{{ $message }}</div>@enderror
</fieldset>
@if ($prossimo !== null)
    {{-- Ammissioni di fine anno (#286): senza la spunta vale l'anno in corso --}}
    <div class="mt-2" data-anno-prossimo="{{ $prossimo }}" @if ($diversi) hidden @endif>
        <div class="form-check">
            <input class="form-check-input" type="checkbox" name="anno_tesseramento" value="{{ $prossimo }}" id="annoProssimo" aria-describedby="annoProssimoAiuto" @checked(! $diversi && (int) old('anno_tesseramento') === $prossimo) @disabled($diversi)>
            <label class="form-check-label" for="annoProssimo">Quota e tessera direttamente per {{ $annoSociale->conArticolo($prossimo) }}</label>
        </div>
        <div class="form-text" id="annoProssimoAiuto">Per {{ $annoSociale->conArticolo($inCorso) }} non si paga niente e chi è ammesso non compare fra i soci da rinnovare. Fino al {{ $annoSociale->inizio($prossimo)->format('d/m/Y') }} resta però fuori dalle assemblee in cui vota solo chi ha pagato la quota.</div>
        @if (! $diversi) @error('anno_tesseramento')<div class="small text-danger mt-1">{{ $message }}</div>@enderror @endif
    </div>
@endif
<div class="mt-2" data-scadenza-quota @if (! $creaQuota) hidden @endif>
    <label class="form-label" for="quotaScadenza">La quota va pagata entro il</label>
    <input type="date" name="quota_scadenza" id="quotaScadenza" class="form-control w-auto @error('quota_scadenza') is-invalid @enderror" value="{{ old('quota_scadenza') }}" min="{{ now('Europe/Rome')->toDateString() }}" aria-describedby="quotaScadenzaAiuto" @required($finito) @disabled(! $creaQuota)>
    @error('quota_scadenza')<div class="invalid-feedback">{{ $message }}</div>@enderror
    <div class="form-text" id="quotaScadenzaAiuto" data-scadenza-regola @if ($finito) hidden @endif>Facoltativo. Se la lasci vuota: {{ $associazioneQuota ? app(\App\Services\Quote\TermineQuota::class)->regolaAmmissione($associazioneQuota) : 'la fine dell\'anno della quota' }}.</div>
</div>
