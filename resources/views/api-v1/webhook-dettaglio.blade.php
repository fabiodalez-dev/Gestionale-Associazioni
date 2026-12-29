@extends('layouts.app')

@section('title', $webhook->nome)

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">{{ $webhook->nome }}</h1></div>
    <div class="d-flex flex-wrap gap-2"><a href="{{ route('webhook.index') }}" class="btn btn-outline-secondary">Tutti i webhook</a></div>
</div>
@if (session('segreto'))
    <div class="alert alert-warning"><p class="mb-1">Copia ora il segreto con cui verificare la firma: non lo mostreremo più.</p><code class="user-select-all">{{ session('segreto') }}</code></div>
@endif
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Impostazioni</h2>
    <form method="POST" action="{{ route('webhook.update', $webhook) }}">
        @csrf
        @method('PUT')
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="nome">Nome *</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome', $webhook?->nome) }}" required maxlength="100"></div>
            <div class="col-md-6"><label class="form-label" for="url">Indirizzo *</label><input type="url" class="form-control" id="url" name="url" value="{{ old('url', $webhook?->url) }}" required maxlength="500" placeholder="https://…"></div>
            <fieldset class="col-12"><legend class="form-label fs-6">Quando avvisare</legend>
                @foreach (\App\Models\WebhookUscita::EVENTI as $codice => $nome)
                    <div class="form-check"><input type="checkbox" class="form-check-input" id="e-{{ $loop->index }}" name="eventi[]" value="{{ $codice }}" @checked(in_array($codice, old('eventi', $webhook->eventi), true))><label class="form-check-label" for="e-{{ $loop->index }}">{{ $nome }} <code class="small">{{ $codice }}</code></label></div>
                @endforeach</fieldset>
            <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="attivo" name="attivo" value="1" @checked(old('attivo', $webhook?->attivo))><label class="form-check-label" for="attivo">Attivo</label></div></div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
        </div>
    </form>
    <div class="d-flex flex-wrap gap-2 mt-3">
        <form method="POST" action="{{ route('webhook.segreto', $webhook) }}" data-conferma="Creare un nuovo segreto? Quello attuale smette di valere subito.">@csrf<button type="submit" class="btn btn-sm btn-outline-secondary">Nuovo segreto</button></form>
        @can('delete', $webhook)<form method="POST" action="{{ route('webhook.destroy', $webhook) }}" class="d-inline" data-conferma="Eliminare il webhook e le sue consegne?">@csrf @method('DELETE')<button type="submit" class="btn btn-sm btn-outline-danger">Elimina</button></form>@endcan
    </div>
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Prova</h2>
    <form method="POST" action="{{ route('webhook.prova', $webhook) }}">
        @csrf
        <div class="row g-2 align-items-end">
            <div class="col-md-4"><label class="form-label" for="evento">Che cosa mandare</label><select class="form-select" id="evento" name="evento"><option value="prova">Messaggio di prova</option>@foreach (\App\Models\WebhookUscita::EVENTI as $codice => $nome)<option value="{{ $codice }}" @selected(old('evento') === $codice)>{{ $nome }} ({{ $codice }})</option>@endforeach</select></div>
            <div class="col-md-6"><label class="form-label" for="url_prova">Indirizzo di prova</label><input type="url" class="form-control @error('url_prova') is-invalid @enderror" id="url_prova" name="url_prova" value="{{ old('url_prova') }}" maxlength="500" placeholder="https://…/webhook-test/…" aria-describedby="aiuto-prova">@error('url_prova')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
            <div class="col-md-2"><button type="submit" class="btn btn-outline-primary w-100">Manda</button></div>
        </div>
        <div class="form-text" id="aiuto-prova">Il messaggio di prova va all'indirizzo salvato, se non ne indichi un altro. Gli eventi hanno dati inventati e <code>"prova": true</code>, e vanno solo all'indirizzo di prova, che non si salva. La firma è quella di questo webhook.</div>
    </form>
</div></div>
<div class="card mb-4"><div class="card-body">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h2 class="h5 mb-0">Consegne degli ultimi 30 giorni</h2>
        @if ($daRiprovare > 0 && $webhook->attivo)<form method="POST" action="{{ route('webhook.riprova-tutte', $webhook) }}">@csrf<button type="submit" class="btn btn-sm btn-outline-primary">Riprova le non riuscite ({{ min($daRiprovare, \App\Services\ApiV1\WebhookInUscita::MASSIMO_RIPROVE) }})</button></form>@endif</div>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Quando</th><th>Evento</th><th>Esito</th><th></th></tr></thead>
    <tbody>
        @forelse ($consegne as $c)
            <tr><td class="text-nowrap">{{ $c->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}</td><td><code>{{ $c->evento }}</code></td><td>{{ ['in_attesa' => 'In attesa', 'consegnata' => 'Consegnata', 'fallita' => 'Fallita'][$c->stato] ?? $c->stato }}@if ($c->errore)<div class="small text-muted">{{ $c->errore }} Tentativi: {{ $c->tentativi }}.</div>@endif</td>
                <td class="text-end">@if ($c->stato === 'fallita')<form method="POST" action="{{ route('webhook.riprova', [$webhook, $c]) }}">@csrf<button type="submit" class="btn btn-sm btn-outline-secondary">Riprova</button></form>@endif</td></tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessuna consegna.</td></tr>
        @endforelse
    </tbody>
</table></div>
    {{ $consegne->links() }}
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Verificare la firma</h2>
    <p>Ogni avviso è una richiesta POST in JSON. L'intestazione <code>X-Webhook-Firma</code> contiene <code>t</code> (secondi) e <code>v1</code>, l'HMAC-SHA256 di <code>t.corpo</code> calcolato con il segreto. Rifiuta le firme sbagliate o più vecchie di 5 minuti. <code>X-Webhook-Id</code> resta uguale nei nuovi tentativi: usalo per non elaborare due volte lo stesso avviso.</p>
    <h2 class="h5">Evitare i giri a vuoto</h2>
    <p class="mb-0">Nel JSON <code>origine</code> dice da dove viene la modifica: <code>web</code> (pannello, area soci, sito), <code>api</code> o <code>sistema</code> (lavori automatici). Con <code>api</code> c'è anche <code>credenziale</code>, con <code>tipo</code> e <code>id</code> della chiave o del token. Se il tuo programma aggiorna i soci via API, scarta gli avvisi con la sua credenziale: la trova in <code>GET /api/v1/health</code>.</p>
</div></div>
@endsection
