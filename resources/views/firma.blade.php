<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $richiesta->titolo }}</title>
    @include('partials.aspetto-testa', ['tema' => false])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width: 720px">
    <p class="text-muted mb-1">{{ $associazione?->nome }}</p>
    <h1 class="h3">{{ $richiesta->titolo }}</h1>
    @if (session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @include('partials.sessione-scaduta')
    @if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @if ($richiesta->testo)<p style="white-space: pre-line">{{ $richiesta->testo }}</p>@endif
    <p><a href="{{ $documento }}" class="btn btn-outline-primary" target="_blank" rel="noopener">Leggi il documento (PDF)</a></p>
    @if ($firma->firmato_il)
        <p>Firmato da {{ $firma->firmatario }} il {{ $firma->firmato_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}.</p>
    @elseif ($firma->rifiutato_il)
        <p>Firma rifiutata il {{ $firma->rifiutato_il->timezone('Europe/Rome')->format('d/m/Y') }}.</p>
    @elseif (! $firma->aperta())
        <p>Il termine per firmare è passato.</p>
    @else
        <div class="card mb-3"><div class="card-body">
            <h2 class="h5">1. Chiedi il codice</h2>
            <form method="POST" action="{{ $azione('codice') }}" class="d-flex flex-wrap gap-2">
                @csrf
                <button type="submit" name="canale" value="email" class="btn btn-primary">Mandamelo via email</button>
                @if ($telefono)<button type="submit" name="canale" value="sms" class="btn btn-primary">Mandamelo per SMS al numero che finisce per {{ substr($telefono, -3) }}</button>@endif
            </form>
        </div></div>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h5">2. Firma</h2>
            <form method="POST" action="{{ $azione('firma') }}">
                @csrf
                <div class="mb-3"><label class="form-label" for="firmatario">Nome e cognome di chi firma</label><input type="text" class="form-control" id="firmatario" name="firmatario" maxlength="150" required value="{{ old('firmatario', $firma->socio?->nome_completo) }}" autocomplete="name"></div>
                <div class="mb-3"><label class="form-label" for="in_qualita_di">Firmo</label><select class="form-select" id="in_qualita_di" name="in_qualita_di">@foreach (\App\Models\FirmaDocumento::QUALITA as $codice => $nome)<option value="{{ $codice }}" @selected(old('in_qualita_di') === $codice)>{{ $nome }}</option>@endforeach</select></div>
                <div class="mb-3"><label class="form-label" for="codice">Codice di 6 cifre</label><input type="text" class="form-control" id="codice" name="codice" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></div>
                <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="letto" name="letto" value="1" required><label class="form-check-label" for="letto">Ho letto il documento e lo firmo.</label></div>
                <button type="submit" class="btn btn-success">Firma</button>
            </form>
        </div></div>
        <form method="POST" action="{{ $azione('rifiuta') }}">@csrf<button type="submit" class="btn btn-link text-danger p-0">Non voglio firmare</button></form>
    @endif
</main>
</body>
</html>
