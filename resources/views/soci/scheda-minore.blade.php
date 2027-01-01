@extends('layouts.app')

@section('title', 'Scheda del minore')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <a class="small" href="{{ route('soci.show', $socio) }}"><i class="bi bi-arrow-left me-1"></i>{{ $socio->nome_completo }}</a>
        <h1 class="h2">Scheda del minore</h1>
        <p class="text-muted mb-0">Dati riservati: chi apre questa pagina resta nel registro degli accessi.</p>
    </div>

    @if (! $socio->isMinorenne())
        <p class="text-muted">La scheda è solo per i soci minorenni.</p>
    @elseif ($scheda === null)
        <p class="text-muted">Il tutore non ha ancora compilato la scheda. La trova nel suo account, tra i minori tutelati.</p>
    @else
        <div class="card mb-3"><div class="card-body">
            <p>
                @if ($scheda->firmata_il)<span class="badge bg-success">Firmata il {{ $scheda->firmata_il->timezone('Europe/Rome')->format('d/m/Y') }}{{ $scheda->firmata_da ? ' da '.$scheda->firmata_da : '' }}</span>@else<span class="badge bg-warning">Da firmare: le autorizzazioni non valgono ancora</span>@endif
                @if ($daRinnovare)<span class="badge bg-warning">Da rinnovare</span>@endif
                <span class="small text-muted">Compilata da {{ $scheda->compilata_da }} il {{ $scheda->aggiornata_il?->timezone('Europe/Rome')->format('d/m/Y') }}</span>
            </p>
            <dl class="row mb-0">
                <dt class="col-sm-4">Allergie e farmaci</dt><dd class="col-sm-8">{!! nl2br(e($scheda->dati['avvisi'] ?? '—')) !!}</dd>
                <dt class="col-sm-4">Altre note</dt><dd class="col-sm-8">{!! nl2br(e($scheda->dati['note'] ?? '—')) !!}</dd>
                <dt class="col-sm-4">Contatti di emergenza</dt>
                <dd class="col-sm-8">@forelse ($scheda->dati['contatti'] ?? [] as $contatto)<div>{{ $contatto['nome'] }}, {{ $contatto['telefono'] ?? '' }}</div>@empty — @endforelse</dd>
                <dt class="col-sm-4">Chi può ritirarlo</dt>
                <dd class="col-sm-8">@forelse ($scheda->dati['autorizzati'] ?? [] as $persona)<div>{{ $persona['nome'] }}{{ filled($persona['documento'] ?? null) ? ' ('.$persona['documento'].')' : '' }}</div>@empty Solo il tutore @endforelse</dd>
                <dt class="col-sm-4">Può uscire da solo</dt><dd class="col-sm-8">{{ ($scheda->dati['uscita_autonoma'] ?? false) ? 'Sì' : 'No' }}</dd>
            </dl>
        </div></div>
        <form method="POST" action="{{ route('soci.scheda-minore.destroy', $socio) }}" class="mb-3" data-conferma="Cancellare la scheda? Il tutore dovrà compilarla di nuovo.">
            @csrf @method('DELETE')
            <button type="submit" class="btn btn-outline-danger btn-sm">Cancella la scheda</button>
        </form>
    @endif

    @if ($socio->isMinorenne())
        <div class="card"><div class="card-header">Entrate e uscite</div><div class="card-body">
            @if ($attiva)@include('_minore-movimento', ['azione' => route('soci.scheda-minore.movimento', $socio), 'dentro' => $movimenti->first()?->tipo === 'entrata' && $movimenti->first()->registrato_il->gte(\App\Support\OraItaliana::mezzanotte())])@endif
            @if ($movimenti->isNotEmpty())
                <ul class="list-unstyled small mt-3 mb-0">
                    @foreach ($movimenti as $movimento)
                        <li>{{ $movimento->registrato_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}: {{ $movimento->tipo }}{{ $movimento->con_chi ? ', '.$movimento->con_chi : '' }} <span class="text-muted">(segnata da {{ $movimento->operatore }})</span></li>
                    @endforeach
                </ul>
            @endif
        </div></div>
    @endif
@endsection
