{{-- Password (o nuovo accesso con l'SSO, per chi non ne ha una) e codice, chiesti ogni volta. $id distingue i moduli della pagina. Con $privilegi (azioni del super admin sul server) il codice si chiede solo a chi deve averlo: ConfermaIdentita::confermaPrivilegi(). $nomePassword è il nome della password se «password» serve ad altro; $facoltativa se la conferma dipende da ciò che si sceglie nel modulo. --}}
@php
    $nomePassword ??= 'password';
    $obbligatoria = ! ($facoltativa ?? false);
    $senzaPassword = app(\App\Services\Accesso\SenzaPassword::class);
    $conPassword = ! $senzaPassword->riguarda(auth()->user());
    $senzaCodice = ($privilegi ?? false) && $senzaPassword->bastaSenzaCodice(auth()->user());
    $daRiconfermare = $senzaPassword->daRiconfermare(request(), auth()->user());
@endphp
@if ($daRiconfermare)
    <p class="mb-2">Prima rifai l'accesso con {{ $daRiconfermare->nome() }}: poi torni qui{{ $senzaCodice ? '' : ' e scrivi il codice dell\'app di verifica' }}.</p>
    <a href="{{ route($daRiconfermare->sigla().'.conferma') }}" class="btn btn-outline-primary"><i class="bi {{ $daRiconfermare->icona() }} me-2" aria-hidden="true"></i>Conferma con {{ $daRiconfermare->nome() }}</a>
@elseif ($senzaCodice && ! $conPassword)
    <p class="mb-2">Hai appena rifatto l'accesso: puoi procedere.</p>
@else
    <div class="row g-2">
        @if ($conPassword)
            <div class="col-md-6"><label class="form-label" for="password-{{ $id }}">La tua password</label><input type="password" class="form-control" id="password-{{ $id }}" name="{{ $nomePassword }}" @required($obbligatoria) autocomplete="current-password"></div>
        @endif
        @unless ($senzaCodice)
        <div class="col-md-6"><label class="form-label" for="codice-{{ $id }}">Codice dell'app di verifica</label><input type="text" class="form-control" id="codice-{{ $id }}" name="codice" @required($obbligatoria) inputmode="numeric" autocomplete="one-time-code" maxlength="10"></div>
        @endunless
    </div>
@endif
