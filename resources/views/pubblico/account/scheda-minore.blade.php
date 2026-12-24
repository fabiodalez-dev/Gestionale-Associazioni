@extends('pubblico.layouts.app')

@section('title', __('Scheda riservata di ').$socio->nome)

@section('content')
    @php $dati = $scheda?->dati ?? []; @endphp
    <h1 class="h3 mb-4">{{ __('Scheda riservata') }}: {{ $socio->nome_completo }}</h1>
    @include('pubblico.account._nav')
    @include('pubblico.account._tutela-nav')

    @if ($errors->any())
        <div class="alert alert-danger" role="alert">@foreach ($errors->all() as $errore)<div>{{ __($errore) }}</div>@endforeach</div>
    @endif
    @if (! $attiva)<div class="alert alert-info">{{ __('L\'associazione non usa più le schede dei minori. Puoi cancellare quella che hai scritto.') }}</div>@else
    @if ($daRinnovare)<div class="alert alert-warning">{{ __('La scheda ha più di un anno: controllala e salvala di nuovo.') }}</div>@endif

    @if ($scheda !== null && $scheda->firmata_il === null)
        <div class="card mb-4"><div class="card-body">
            <h2 class="h5">{{ __('Firma la scheda') }}</h2>
            <p>{{ __('Scrivi il codice di 6 cifre arrivato alla tua email. Vale 10 minuti.') }}</p>
            <form method="POST" action="{{ route('pubblico.account.tutele.scheda.firma', [$associazione->slug, $tutela]) }}" class="d-flex flex-wrap gap-2 mb-2">
                @csrf
                <label class="visually-hidden" for="codice">{{ __('Codice') }}</label>
                <input type="text" class="form-control w-auto" id="codice" name="codice" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
                <button type="submit" class="btn btn-primary">{{ __('Firma') }}</button>
            </form>
            <form method="POST" action="{{ route('pubblico.account.tutele.scheda.codice', [$associazione->slug, $tutela]) }}">
                @csrf
                <button type="submit" class="btn btn-link p-0">{{ __('Mandami un altro codice') }}</button>
            </form>
        </div></div>
    @elseif ($scheda !== null)
        <p class="text-success"><i class="bi bi-check-circle me-1"></i>{{ __('Scheda firmata il') }} {{ $scheda->firmata_il->timezone('Europe/Rome')->format('d/m/Y') }}{{ $scheda->firmata_da ? ' ('.$scheda->firmata_da.')' : '' }}</p>
    @endif

    <form method="POST" action="{{ route('pubblico.account.tutele.scheda.store', [$associazione->slug, $tutela]) }}" class="card mb-4"><div class="card-body">
        @csrf
        <div class="mb-3">
            <label class="form-label" for="avvisi">{{ __('Allergie e farmaci') }}</label>
            <textarea class="form-control" id="avvisi" name="avvisi" rows="3" maxlength="2000">{{ old('avvisi', $dati['avvisi'] ?? '') }}</textarea>
            <div class="form-text">{{ __('Lo legge chi segue le lezioni, per intervenire in caso di bisogno.') }}</div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="note">{{ __('Altre note per la segreteria') }}</label>
            <textarea class="form-control" id="note" name="note" rows="3" maxlength="2000">{{ old('note', $dati['note'] ?? '') }}</textarea>
        </div>
        <fieldset class="mb-3">
            <legend class="fs-6 fw-semibold">{{ __('Contatti di emergenza') }}</legend>
            @for ($i = 0; $i < 3; $i++)
                <div class="row g-2 mb-2">
                    <div class="col-sm-6"><input type="text" class="form-control" name="contatti[{{ $i }}][nome]" maxlength="150" placeholder="{{ __('Nome e cognome') }}" aria-label="{{ __('Nome e cognome') }}" value="{{ old("contatti.$i.nome", $dati['contatti'][$i]['nome'] ?? '') }}"></div>
                    <div class="col-sm-6"><input type="tel" class="form-control" name="contatti[{{ $i }}][telefono]" maxlength="30" placeholder="{{ __('Telefono') }}" aria-label="{{ __('Telefono') }}" value="{{ old("contatti.$i.telefono", $dati['contatti'][$i]['telefono'] ?? '') }}"></div>
                </div>
            @endfor
        </fieldset>
        <fieldset class="mb-3">
            <legend class="fs-6 fw-semibold">{{ __('Chi può ritirarlo, oltre a te') }}</legend>
            @for ($i = 0; $i < 5; $i++)
                <div class="row g-2 mb-2">
                    <div class="col-sm-6"><input type="text" class="form-control" name="autorizzati[{{ $i }}][nome]" maxlength="150" placeholder="{{ __('Nome e cognome') }}" aria-label="{{ __('Nome e cognome') }}" value="{{ old("autorizzati.$i.nome", $dati['autorizzati'][$i]['nome'] ?? '') }}"></div>
                    <div class="col-sm-6"><input type="text" class="form-control" name="autorizzati[{{ $i }}][documento]" maxlength="100" placeholder="{{ __('Documento (facoltativo)') }}" aria-label="{{ __('Documento (facoltativo)') }}" value="{{ old("autorizzati.$i.documento", $dati['autorizzati'][$i]['documento'] ?? '') }}"></div>
                </div>
            @endfor
        </fieldset>
        <div class="form-check mb-3">
            <input type="hidden" name="uscita_autonoma" value="0">
            <input class="form-check-input" type="checkbox" id="uscita_autonoma" name="uscita_autonoma" value="1" @checked(old('uscita_autonoma', $dati['uscita_autonoma'] ?? false))>
            <label class="form-check-label" for="uscita_autonoma">{{ __('Può uscire da solo alla fine dell\'attività') }}</label>
        </div>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="consenso" name="consenso" value="1" required>
            <label class="form-check-label" for="consenso">{{ __('Acconsento al trattamento di questi dati, anche sulla salute, per la sicurezza del minore durante le attività. Posso ritirare il consenso cancellando la scheda.') }}</label>
        </div>
        <button type="submit" class="btn btn-primary">{{ __('Salva e ricevi il codice per firmare') }}</button>
    </div></form>

    @endif

    <p class="small text-muted">{{ __('La scheda si cancella da sola quando finiscono i corsi, e comunque dopo un anno.') }}</p>
    @if ($scheda !== null)
        <form method="POST" action="{{ route('pubblico.account.tutele.scheda.destroy', [$associazione->slug, $tutela]) }}">
            @csrf @method('DELETE')
            <button type="submit" class="btn btn-outline-danger btn-sm">{{ __('Ritira il consenso e cancella la scheda') }}</button>
        </form>
    @endif
@endsection
