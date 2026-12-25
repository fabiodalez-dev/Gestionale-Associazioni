@extends('area-soci.layouts.app')

@section('title', 'Scheda del minore - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <a class="small" href="{{ route('area-soci.lezioni.show', $lezione) }}"><i class="bi bi-arrow-left me-1"></i>Torna alla lezione</a>
        <h1 class="h2">{{ $socio->nome_completo }}</h1>
        <p class="text-muted mb-0">Dati riservati: chi apre questa pagina resta nel registro degli accessi.</p>
    </div>
    @if ($scheda === null)
        <p class="text-muted">Il tutore non ha ancora compilato la scheda.</p>
    @else
        @if ($scheda->firmata_il === null)<p><span class="badge text-bg-warning">Il tutore non l'ha ancora firmata</span></p>@endif
        @if ($daRinnovare)<p><span class="badge text-bg-warning">Più vecchia di un anno: da rinnovare</span></p>@endif
        <div class="alert {{ filled($scheda->dati['avvisi'] ?? null) ? 'alert-danger' : 'alert-secondary' }}">
            <strong>Allergie e farmaci</strong><br>{!! nl2br(e($scheda->dati['avvisi'] ?? 'Nessuna indicazione.')) !!}
        </div>
        @if (! empty($scheda->dati['contatti']))
            <h2 class="h5">Contatti di emergenza</h2>
            <ul>@foreach ($scheda->dati['contatti'] as $contatto)<li>{{ $contatto['nome'] }}: <a href="tel:{{ preg_replace('/[^0-9+]/', '', $contatto['telefono'] ?? '') }}">{{ $contatto['telefono'] ?? '' }}</a></li>@endforeach</ul>
        @endif
    @endif
    @php $autorizzazioni = $scheda?->firmata_il === null ? [] : $scheda->dati; @endphp
    <h2 class="h5">Chi può ritirarlo</h2>
    <ul>
        @if (filled($socio->tutore_nome))<li>{{ $socio->tutore_nome }} (tutore)</li>@endif
        @foreach ($autorizzazioni['autorizzati'] ?? [] as $persona)<li>{{ $persona['nome'] }}{{ filled($persona['documento'] ?? null) ? ' ('.$persona['documento'].')' : '' }}</li>@endforeach
    </ul>
    <p>{{ ($autorizzazioni['uscita_autonoma'] ?? false) ? 'Può uscire da solo.' : 'Non può uscire da solo.' }}</p>
    @if ($scheda !== null && $scheda->firmata_il === null)<p class="text-muted">Le altre autorizzazioni valgono quando il tutore firma la scheda.</p>@endif

    @if ($lezione->data_evento->isSameDay(\App\Support\OraItaliana::adesso()))
        <div class="card"><div class="card-header">Entrata e uscita di oggi</div><div class="card-body">
            @include('_minore-movimento', ['azione' => route('area-soci.lezioni.minore.movimento', [$lezione, $socio->id])])
        </div></div>
    @endif
@endsection
