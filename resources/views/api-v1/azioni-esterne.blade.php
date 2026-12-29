@extends('layouts.app')

@section('title', 'Azioni esterne')

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2 mb-0">Azioni esterne</h1>
    <p class="text-muted mb-0">Pulsanti che mandano una richiesta a un altro programma, con l'operatore e gli identificativi dei soci scelti. Il programma legge i dati con una sua chiave API: aggiungilo al registro dei trattamenti. Li usa chi può modificare i soci, l'evento, la domanda o il progetto, solo per ciò che vede.</p>
</div>
<div class="table-responsive mb-3"><table class="table table-hover align-middle">
    <thead><tr><th>Nome</th><th>Dove compare</th><th>Indirizzo</th><th>Stato</th></tr></thead>
    <tbody>
        @forelse ($azioni as $a)
            <tr><td><a href="{{ route('azioni-esterne.show', $a) }}"><i class="bi {{ $a->icona }} me-1"></i>{{ $a->nome }}</a></td><td>{{ implode(', ', array_intersect_key(\App\Models\AzioneEsterna::POSIZIONI, array_flip($a->posizioni))) }}</td><td class="text-break">{{ parse_url($a->url, PHP_URL_HOST) }}</td><td>{{ $a->attivo ? 'Attiva' : 'Spenta' }}</td></tr>
        @empty
            <tr><td colspan="4" class="text-center text-muted py-4">Nessuna azione.</td></tr>
        @endforelse
    </tbody>
</table></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Nuova azione</h2>
    <form method="POST" action="{{ route('azioni-esterne.store') }}">
        @csrf
        <div class="row g-3">
            @include('api-v1._azione-esterna-campi', ['azione' => null])
            <div class="col-12"><button type="submit" class="btn btn-primary">Aggiungi</button></div>
        </div>
    </form>
</div></div>
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Registro degli ultimi {{ $giorni }} giorni</h2>
    <div class="table-responsive mb-3"><table class="table table-hover align-middle">
        <thead><tr><th>Quando</th><th>Operatore</th><th>Azione</th><th>Da dove</th><th>Soci</th><th>Esito</th></tr></thead>
        <tbody>
            @forelse ($chiamate as $c)
                <tr><td class="text-nowrap">{{ $c->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i') }}</td><td>{{ $c->utente?->nome_completo ?? 'Utente eliminato' }}</td><td>{{ $c->azione_nome }}</td><td>{{ \App\Models\AzioneEsterna::ORIGINI[$c->origine] ?? $c->origine }}</td><td>{{ $c->numero_soci }}</td>
                    <td>{{ ['in_corso' => 'In corso', 'riuscita' => 'Riuscita', 'fallita' => 'Non riuscita'][$c->stato] ?? $c->stato }}@if ($c->errore)<div class="small text-muted">{{ $c->errore }}</div>@endif @if ($c->gettone_usato_il)<div class="small text-muted">Gettone verificato.</div>@endif</td></tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-4">Nessuna chiamata.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    {{ $chiamate->links() }}
</div></div>
@endsection
