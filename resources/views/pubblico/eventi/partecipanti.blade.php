@extends('pubblico.layouts.app')

@section('title', __('Dati per la prenotazione').' — '.$evento->titolo)

@section('content')
<div class="row justify-content-center">
    <div class="col-md-10 col-lg-8">
        <h1 class="h3">{{ __('Dati per la prenotazione') }}</h1>
        <p class="text-muted">{{ $evento->titolo }}, {{ $evento->data_evento->format('d/m/Y H:i') }}. {{ count($postiScelti) }} {{ count($postiScelti) === 1 ? __('posto') : __('posti') }}</p>

        @if ($errors->any())
            <div class="alert alert-danger" role="alert"><ul class="mb-0">@foreach ($errors->all() as $errore)<li>{{ $errore }}</li>@endforeach</ul></div>
        @endif

        <form method="POST" action="{{ $invia }}">
            @csrf
            <input type="hidden" name="dati" value="1">
            <input type="hidden" name="posti" value="{{ count($postiScelti) }}">
            @foreach ($scelte as $id => $quantita)
                <input type="hidden" name="tariffe[{{ $id }}]" value="{{ $quantita }}">
            @endforeach

            @if ($chiede['raccogli'])
                @foreach ($postiScelti as $i => $posto)
                    @php($valore = fn (string $campo) => old("partecipanti.$i.$campo", $i === 0 ? $primo[$campo] : null))
                    <fieldset class="card mb-3"><div class="card-body">
                        <legend class="fs-6 fw-semibold">{{ __('Partecipante') }} {{ $i + 1 }}{{ $posto['tariffa'] !== null ? ', '.$posto['tariffa'] : '' }}</legend>
                        <input type="hidden" name="partecipanti[{{ $i }}][tariffa_id]" value="{{ $posto['tariffa_id'] }}">
                        <div class="row g-3">
                            @foreach (array_filter(['nome' => __('Nome'), 'cognome' => __('Cognome'), 'codice_fiscale' => $chiede['codice_fiscale'] ? __('Codice fiscale') : null, 'data_nascita' => $chiede['data_nascita'] ? __('Data di nascita') : null]) as $campo => $etichetta)
                                <div class="col-sm-6">
                                    <label class="form-label" for="{{ $campo }}_{{ $i }}">{{ $etichetta }}</label>
                                    <input type="{{ $campo === 'data_nascita' ? 'date' : 'text' }}" class="form-control @error("partecipanti.$i.$campo") is-invalid @enderror" id="{{ $campo }}_{{ $i }}" name="partecipanti[{{ $i }}][{{ $campo }}]" value="{{ $valore($campo) }}" @if ($campo !== 'data_nascita') maxlength="{{ $campo === 'codice_fiscale' ? 16 : 100 }}" @endif autocomplete="{{ $i === 0 ? ['nome' => 'given-name', 'cognome' => 'family-name', 'data_nascita' => 'bday'][$campo] ?? 'off' : 'off' }}" required>
                                </div>
                            @endforeach
                        </div>
                        @if ($chiede['contatto_emergenza'])
                            <div class="row g-3 mt-0" role="group" aria-labelledby="emergenza_{{ $i }}">
                                <p class="col-12 mb-0 small text-muted" id="emergenza_{{ $i }}">{{ __('Chi avvisiamo in caso di emergenza? Meglio qualcuno che non partecipa. Puoi lasciare vuoto.') }}</p>
                                @foreach (['emergenza_nome' => [__('Nome e relazione'), 'text', 100], 'emergenza_telefono' => [__('Telefono in caso di emergenza'), 'tel', 30]] as $campo => [$etichetta, $tipo, $lunghezza])
                                    <div class="col-sm-6">
                                        <label class="form-label" for="{{ $campo }}_{{ $i }}">{{ $etichetta }}</label>
                                        <input type="{{ $tipo }}" class="form-control @error("partecipanti.$i.$campo") is-invalid @enderror" id="{{ $campo }}_{{ $i }}" name="partecipanti[{{ $i }}][{{ $campo }}]" value="{{ old("partecipanti.$i.$campo") }}" maxlength="{{ $lunghezza }}" autocomplete="off">
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div></fieldset>
                @endforeach
            @endif

            @if ($chiede['telefono'])
                <div class="mb-3">
                    <label class="form-label" for="telefono">{{ __('Telefono di riferimento') }}</label>
                    <input type="tel" class="form-control @error('telefono') is-invalid @enderror" id="telefono" name="telefono" value="{{ old('telefono', $telefono) }}" maxlength="30" autocomplete="tel" required>
                </div>
            @endif

            @if ($chiede['presa_visione'] !== '')
                <input type="hidden" name="versione" value="{{ $versione }}">
                @if ($regolamento !== null)
                    <p><i class="bi bi-file-earmark-pdf me-1"></i><a href="{{ route('pubblico.eventi.documenti.apri', ['associazione' => $associazione->slug, 'evento' => $evento->id, 'media' => $regolamento->id]) }}" target="_blank" rel="noopener">{{ __('Leggi il documento') }}: {{ \App\Http\Controllers\AllegatiController::nomeAllegato($regolamento) }}</a></p>
                @endif
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input @error('presa_visione') is-invalid @enderror" id="presa_visione" name="presa_visione" value="1" required>
                    <label class="form-check-label" for="presa_visione">{!! nl2br(e($chiede['presa_visione'])) !!}</label>
                </div>
            @endif

            @if ($chiede['raccogli'] || $chiede['telefono'])
                <p class="small text-muted">{{ __('L\'associazione usa questi dati solo per organizzare l\'evento e per l\'assicurazione. Se scrivi i dati di altre persone, avvisale.') }}@if ($chiede['contatto_emergenza']) {{ __('I contatti di emergenza servono solo durante l\'uscita e si cancellano :giorni giorni dopo.', ['giorni' => \App\Console\Commands\ContattiEmergenzaPulisci::GIORNI_DOPO]) }}@endif</p>
            @endif

            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">{{ __('Conferma la prenotazione') }}</button>
                <a href="{{ $indietro }}" class="btn btn-outline-secondary">{{ __('Indietro') }}</a>
            </div>
        </form>
    </div>
</div>
@endsection
