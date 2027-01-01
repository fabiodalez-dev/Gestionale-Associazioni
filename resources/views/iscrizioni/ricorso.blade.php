<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Ricorso sulla domanda di iscrizione</title>
    @include('partials.aspetto-testa', ['tema' => false])
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4" style="max-width: 720px">
    <p class="text-muted mb-1">{{ $associazione?->nome }}</p>
    <h1 class="h3">Ricorso sulla domanda di iscrizione</h1>
    @include('partials.sessione-scaduta')
    @if ($errors->any())<div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>@endif
    @if ($richiesta->ricorso_chiesto_il)
        <div class="alert alert-success" role="status">Ricorso inviato il {{ $richiesta->ricorso_chiesto_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}. L'esito ti arriva via email.</div>
    @elseif ($richiesta->ricorsoAperto())
        <p>La tua domanda del {{ $richiesta->dataDomanda()?->format('d/m/Y') }} non è stata approvata.
            @if (filled($richiesta->motivo_rifiuto)) Motivo: {{ $richiesta->motivo_rifiuto }}@endif</p>
        <p>Entro il {{ $richiesta->ricorso_entro->format('d/m/Y') }} puoi chiedere che decida l'assemblea dei soci.</p>
        <form method="POST" action="{{ $azione }}">
            @csrf
            <div class="mb-3">
                <label class="form-label" for="motivi">Perché chiedi il riesame (facoltativo)</label>
                <textarea class="form-control" id="motivi" name="motivi" rows="5" maxlength="3000">{{ old('motivi') }}</textarea>
            </div>
            <button type="submit" class="btn btn-primary">Invia il ricorso</button>
        </form>
    @else
        <p>Il termine per il ricorso è passato.</p>
    @endif
</main>
</body>
</html>
