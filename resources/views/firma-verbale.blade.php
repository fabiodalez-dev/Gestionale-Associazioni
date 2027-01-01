<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $verbale->nomeCompleto() }}</title>
    @include('partials.aspetto-testa', ['tema' => false])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width: 720px">
    <p class="text-muted mb-1">{{ $associazione?->nome }}</p>
    <h1 class="h3 text-break">{{ $verbale->nomeCompleto() }}</h1>
    <p>{{ $verbale->tipo_riunione }} del {{ $verbale->data_riunione->format('d/m/Y') }}. Firma: {{ $firmatario->nominativo }}{{ $firmatario->ruolo ? ', '.$firmatario->ruolo : '' }}.</p>
    @if (session('success'))<div class="alert alert-success" role="status">{{ session('success') }}</div>@endif
    @include('partials.sessione-scaduta')
    @if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif

    <article class="card mb-3"><div class="card-body text-break">
        @foreach (['presenti' => 'Presenti', 'ordine_del_giorno' => 'Ordine del giorno', 'deliberazioni' => 'Deliberazioni'] as $campo => $titolo)
            @if (filled($verbale->getAttribute($campo)))
                <h2 class="h5">{{ $titolo }}</h2>
                <p style="white-space: pre-line">{{ $verbale->getAttribute($campo) }}</p>
            @endif
        @endforeach
        @if ($allegati !== [])
            <h2 class="h5">Allegati</h2>
            <p class="mb-1">Fanno parte di ciò che firmi: aprili prima di firmare.</p>
            <ul class="mb-0 list-unstyled">
                @foreach ($allegati as $allegato)
                    <li><a class="d-inline-block py-2" href="{{ $firmatario->indirizzoFirmato('allegato', ['media' => $allegato['id']]) }}">{{ $allegato['nome'] }}</a></li>
                @endforeach
            </ul>
        @endif
    </div></article>

    @if ($firmatario->firmato_at)
        <p>{{ $firmatario->descrizioneFirma() }}.</p>
    @elseif ($impronta === null)
        <div class="alert alert-warning">Un allegato non si apre, quindi per ora non puoi firmare: avvisa l'associazione.</div>
    @else
        <div class="card mb-3"><div class="card-body">
            <h2 class="h5">1. Chiedi il codice</h2>
            <form method="POST" action="{{ $firmatario->indirizzoFirmato('codice') }}">
                @csrf
                <button type="submit" class="btn btn-primary">Mandamelo via email</button>
            </form>
        </div></div>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h5">2. Firma con codice</h2>
            <form method="POST" action="{{ $firmatario->indirizzoFirmato('firma') }}">
                @csrf
                <input type="hidden" name="impronta" value="{{ $impronta }}">
                <div class="mb-3"><label class="form-label" for="codice">Codice di 6 cifre</label><input type="text" class="form-control" id="codice" name="codice" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></div>
                <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="letto" name="letto" value="1" required><label class="form-check-label" for="letto">Ho letto il verbale{{ $allegati === [] ? '' : ' e gli allegati' }} e lo firmo.</label></div>
                <button type="submit" class="btn btn-success">Firma</button>
            </form>
            <p class="text-muted small mb-0 mt-3">Con la firma si salvano nome, data, ora, indirizzo IP, tipo di browser e l'impronta di ciò che hai letto.</p>
        </div></div>
    @endif
</main>
</body>
</html>
