@extends('pubblico.layouts.app')

@section('title', $posizione->nome.' — '.$associazione->nome)

@section('content')
<div class="row justify-content-center"><div class="col-lg-8">
    <p><a href="{{ route('pubblico.volontariato.index', $associazione->slug) }}">{{ __('Tutte le posizioni') }}</a></p>
    <h1 class="h3">{{ $posizione->nome }}</h1>
    @include('pubblico.volontariato._dettagli')
    <div class="card"><div class="card-body">
        <h2 class="h5">{{ __('Candidati') }}</h2>
        <form method="POST" action="{{ route('pubblico.volontariato.store', [$associazione->slug, $posizione->id]) }}">
            @csrf
            <x-honeypot />
            @if ($sito !== null)<input type="hidden" name="ritorno" value="{{ $sito }}">@endif
            <div class="row g-3">
                @foreach ([
                    ['nome', 'text', __('Nome'), 100, 'given-name'], ['cognome', 'text', __('Cognome'), 100, 'family-name'],
                    ['email', 'email', __('Email'), 255, 'email'], ['telefono', 'tel', __('Telefono (facoltativo)'), 20, 'tel'],
                    ['data_nascita', 'date', __('Data di nascita'), null, 'bday'],
                ] as [$campo, $tipo, $etichetta, $massimo, $completa])
                    <div class="col-md-6">
                        <label for="campo-{{ $campo }}" class="form-label">{{ $etichetta }}</label>
                        <input type="{{ $tipo }}" name="{{ $campo }}" id="campo-{{ $campo }}" value="{{ old($campo) }}" class="form-control @error($campo) is-invalid @enderror"
                               @if ($massimo) maxlength="{{ $massimo }}" @endif autocomplete="{{ $completa }}" @required($campo !== 'telefono') @error($campo) aria-describedby="errore-{{ $campo }}" @enderror>
                        @error($campo)<div class="invalid-feedback" id="errore-{{ $campo }}">{{ $message }}</div>@enderror
                    </div>
                @endforeach
                {{-- Senza JavaScript il riquadro resta visibile: il controllo vero è sul server --}}
                <fieldset class="col-12" id="blocco-tutore">
                    <legend class="h6">{{ __('Dati del tutore') }}</legend>
                    <p class="text-muted small">{{ __('Se hai meno di 18 anni indica un genitore o tutore: contatteremo anche questa persona.') }}</p>
                    <div class="row g-3">
                        @foreach ([['tutore_nome', 'text', __('Nome del tutore'), 150], ['tutore_telefono', 'tel', __('Telefono del tutore'), 30], ['tutore_email', 'email', __('Email del tutore'), 255]] as [$campo, $tipo, $etichetta, $massimo])
                            <div class="col-md-4">
                                <label for="campo-{{ $campo }}" class="form-label">{{ $etichetta }}</label>
                                <input type="{{ $tipo }}" name="{{ $campo }}" id="campo-{{ $campo }}" value="{{ old($campo) }}" maxlength="{{ $massimo }}" class="form-control @error($campo) is-invalid @enderror" @error($campo) aria-describedby="errore-{{ $campo }}" @enderror>
                                @error($campo)<div class="invalid-feedback" id="errore-{{ $campo }}">{{ $message }}</div>@enderror
                            </div>
                        @endforeach
                    </div>
                </fieldset>
                <div class="col-12">
                    <label for="campo-messaggio" class="form-label">{{ __('Perché ti interessa e quando sei libero (facoltativo)') }}</label>
                    <textarea name="messaggio" id="campo-messaggio" rows="4" maxlength="1000" class="form-control @error('messaggio') is-invalid @enderror" aria-describedby="aiuto-messaggio">{{ old('messaggio') }}</textarea>
                    @error('messaggio')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text" id="aiuto-messaggio">{{ __('Non scrivere notizie sulla salute: non servono.') }}</div>
                </div>
                <div class="col-12">
                    <p class="small text-muted mb-2">{{ __('Usiamo questi dati solo per valutare la candidatura e contattarti.') }} @if ($mesi !== null){{ __('Se non va avanti li cancelliamo dopo :mesi mesi dalla decisione.', ['mesi' => $mesi]) }}@endif</p>
                    <div class="form-check">
                        <input type="checkbox" name="privacy" id="campo-privacy" value="1" class="form-check-input @error('privacy') is-invalid @enderror" @checked(old('privacy')) required>
                        <label for="campo-privacy" class="form-check-label">{{ __('Ho letto l\'informativa sul trattamento dei dati personali.') }}</label>
                        @error('privacy')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <a href="{{ route('privacy-policy.show', $associazione->id) }}" target="_blank" rel="noopener">{{ __('Informativa sulla privacy') }}</a>
                </div>
                <div class="col-12"><button type="submit" class="btn btn-primary">{{ __('Invia la candidatura') }}</button></div>
            </div>
        </form>
    </div></div>
    @if ($sito !== null)<div class="mt-4">@include('pubblico._torna-al-sito', ['classe' => 'btn-outline-secondary'])</div>@endif
</div></div>
@endsection

@push('scripts')
<script @cspNonce>
(function () {
    var nascita = document.getElementById('campo-data_nascita');
    var blocco = document.getElementById('blocco-tutore');

    function aggiorna() {
        var limite = new Date();
        limite.setFullYear(limite.getFullYear() - 18);
        var minore = nascita.value !== '' && new Date(nascita.value) > limite;
        blocco.classList.toggle('d-none', !minore);
        blocco.querySelectorAll('input').forEach(function (campo) { campo.required = minore; });
    }

    nascita.addEventListener('input', aggiorna);
    aggiorna();
})();
</script>
@endpush
