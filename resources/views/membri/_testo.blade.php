{{-- Testo di una versione e conferma di lettura. $azione: dove si conferma, null se qui non si può. --}}
<p class="text-muted">{{ __('Versione :numero, in vigore dal :data', ['numero' => $versione->numero, 'data' => $versione->valida_dal?->format('d/m/Y')]) }}</p>
@if ($versione->novita)
    <div class="alert alert-info"><strong>{{ __('Cosa cambia') }}</strong><div class="text-break">{!! nl2br(e($versione->novita)) !!}</div></div>
@endif
{{-- HTML pulito con Purifier quando si salva la bozza --}}
<div class="card mb-4"><div class="card-body text-break overflow-x-auto">{!! $versione->testo !!}</div></div>
@if ($presa)
    <div class="alert alert-success">{{ __('Letto e confermato il :data.', ['data' => $presa->confermata_at->timezone('Europe/Rome')->format('d/m/Y')]) }}</div>
@elseif ($versione->chiedi_presa_visione)
    <div class="card mb-4"><div class="card-body">
        @if ($azione)
            <p>{{ __('Confermi solo di aver letto il testo: non è un consenso. Se non confermi, non cambia niente.') }}</p>
            <form method="POST" action="{{ $azione }}">
                @csrf
                <button type="submit" class="btn btn-primary">{{ __('Ho letto il testo') }}</button>
            </form>
        @else
            <p class="mb-0">{{ __('Per un minorenne risponde chi ne ha la tutela.') }}</p>
        @endif
    </div></div>
@endif
