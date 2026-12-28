{{-- Password (o nuovo accesso con l'SSO, per chi non ne ha una) e codice, chiesti ogni volta. $id distingue i moduli della pagina. --}}
@php
    $senzaPassword = app(\App\Services\Accesso\SenzaPassword::class);
    $conPassword = ! $senzaPassword->riguarda(auth()->user());
    $daRiconfermare = $senzaPassword->daRiconfermare(request(), auth()->user());
@endphp
@if ($daRiconfermare)
    <p class="mb-2">Prima rifai l'accesso con {{ $daRiconfermare->nome() }}: poi torni qui e scrivi il codice dell'app di verifica.</p>
    <a href="{{ route($daRiconfermare->sigla().'.conferma') }}" class="btn btn-outline-primary"><i class="bi {{ $daRiconfermare->icona() }} me-2" aria-hidden="true"></i>Conferma con {{ $daRiconfermare->nome() }}</a>
@else
    <div class="row g-2">
        @if ($conPassword)
            <div class="col-md-6"><label class="form-label" for="password-{{ $id }}">La tua password</label><input type="password" class="form-control" id="password-{{ $id }}" name="password" required autocomplete="current-password"></div>
        @endif
        <div class="col-md-6"><label class="form-label" for="codice-{{ $id }}">Codice dell'app di verifica</label><input type="text" class="form-control" id="codice-{{ $id }}" name="codice" required inputmode="numeric" autocomplete="one-time-code" maxlength="10"></div>
    </div>
@endif
