@extends('layouts.app')

@section('title', 'Webhook')

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <div><h1 class="h2 mb-0">Webhook</h1><p class="text-muted mb-0">Avvisano un altro programma (Zapier, Make, n8n, un tuo sito) quando succede qualcosa. Gli avvisi contengono nomi ed email: aggiungi il destinatario al registro dei trattamenti.</p></div>
    
</div>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Nome</th><th>Indirizzo</th><th>Stato</th></tr></thead>
    <tbody>
        @forelse ($webhook as $w)
            <tr><td>@can('update', $w)<a href="{{ route('webhook.show', $w) }}">{{ $w->nome }}</a>@else{{ $w->nome }}@endcan</td><td class="text-break">{{ parse_url($w->url, PHP_URL_HOST) }}</td><td>{{ $w->attivo ? 'Attivo' : 'Spento' }}</td></tr>
        @empty
            <tr><td colspan="3" class="text-center text-muted py-4">Nessun webhook.</td></tr>
        @endforelse
    </tbody>
</table></div>
@can('create', \App\Models\WebhookUscita::class)
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Nuovo webhook</h2>
    <form method="POST" action="{{ route('webhook.store') }}">
        @csrf
        <div class="row g-2">
            <div class="col-md-6"><label class="form-label" for="nome">Nome *</label><input type="text" class="form-control" id="nome" name="nome" value="{{ old('nome') }}" required maxlength="100"></div>
            <div class="col-md-6"><label class="form-label" for="url">Indirizzo *</label><input type="url" class="form-control" id="url" name="url" value="{{ old('url') }}" required maxlength="500" placeholder="https://…"></div>
            <fieldset class="col-12"><legend class="form-label fs-6">Quando avvisare</legend>
                @foreach (\App\Models\WebhookUscita::EVENTI as $codice => $nome)
                    <div class="form-check"><input type="checkbox" class="form-check-input" id="e-{{ $loop->index }}" name="eventi[]" value="{{ $codice }}" @checked(in_array($codice, old('eventi', []), true))><label class="form-check-label" for="e-{{ $loop->index }}">{{ $nome }} <code class="small">{{ $codice }}</code></label></div>
                @endforeach</fieldset>
            <div class="col-12"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
        </div>
    </form>
</div></div>
@endcan
@endsection
