{{-- Una convocazione con la risposta: area soci dell'atleta e account del tutore --}}
@php $gara = $convocato->convocazione; @endphp
<div class="card mb-3"><div class="card-body">
    <h2 class="h5">{{ $gara->titolo }} <span class="text-muted fw-normal">({{ $gara->squadra->nome }})</span></h2>
    <p class="mb-2">
        {{ $gara->inizio->format('d/m/Y H:i') }}{{ $gara->luogo ? ', '.$gara->luogo : '' }}
        @if ($gara->ritrovo)<br>{{ __('Ritrovo: :quando', ['quando' => $gara->ritrovo->format('d/m/Y H:i')]) }}@endif
    </p>
    @if ($gara->note)<p class="mb-2">{!! nl2br(e($gara->note)) !!}</p>@endif
    @if ($gara->risultato)<p class="mb-2">{{ __('Risultato: :risultato', ['risultato' => $gara->risultato]) }}</p>@endif
    @if ($gara->annullata)
        <p class="mb-0"><span class="badge text-bg-secondary">{{ __('Annullata') }}</span></p>
    @else
        <p class="mb-2"><span class="badge {{ ['presente' => 'text-bg-success', 'assente' => 'text-bg-secondary'][$convocato->stato] ?? 'text-bg-warning' }}">{{ __(\App\Models\Convocato::STATI[$convocato->stato] ?? $convocato->stato) }}</span></p>
        @if ($azione !== null && ! $servizio->chiusa($gara))
            <form method="POST" action="{{ $azione }}">
                @csrf
                <p class="small text-muted mb-2">{{ __('Rispondi entro il :data. Puoi cambiare idea fino all\'inizio.', ['data' => $gara->rispondi_entro->format('d/m/Y')]) }}</p>
                <div class="mb-2"><label class="form-label" for="motivo-{{ $convocato->id }}">{{ __('Se manca, perché (facoltativo)') }}</label><input type="text" class="form-control" id="motivo-{{ $convocato->id }}" name="motivo" maxlength="255" value="{{ $convocato->motivo }}"></div>
                <button type="submit" name="stato" value="presente" class="btn btn-success">{{ __('Ci sarà') }}</button>
                <button type="submit" name="stato" value="assente" class="btn btn-outline-secondary">{{ __('Non ci sarà') }}</button>
            </form>
        @endif
    @endif
</div></div>
