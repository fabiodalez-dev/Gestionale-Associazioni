{{-- Appunti dell'associazione su una risposta: $risposta, $progetti --}}
@php
    $protocollo = $risposta->protocollo;
    $daProtocollare = $risposta->daProtocollare() && auth()->user()?->can('create', \App\Models\RegistrazioneProtocollo::class) && auth()->user()?->can('viewAny', \App\Models\RegistrazioneProtocollo::class);
@endphp
<form method="POST" action="{{ route('moduli-online.risposte.istruttoria', $risposta) }}" class="border-top pt-2 mt-2 mb-2">
    @csrf @method('PUT')
    <div class="row g-2">
        <div class="col-md-3"><label class="form-label small mb-0" for="stato-{{ $risposta->id }}">Stato</label><select class="form-select form-select-sm" id="stato-{{ $risposta->id }}" name="stato">@foreach (\App\Models\RispostaModulo::STATI as $codice => $nome)@if ($codice !== \App\Models\RispostaModulo::PROTOCOLLATA || $protocollo)<option value="{{ $codice }}" @selected($risposta->stato === $codice)>{{ $nome }}</option>@endif @endforeach</select></div>
        @if ($progetti->isNotEmpty())
            <div class="col-md-4"><label class="form-label small mb-0" for="progetto-{{ $risposta->id }}">Progetto</label><select class="form-select form-select-sm" id="progetto-{{ $risposta->id }}" name="progetto_id"><option value="">Nessuno</option>@foreach ($progetti as $p)<option value="{{ $p->id }}" @selected($risposta->progetto_id === $p->id)>{{ $p->nome }}</option>@endforeach</select></div>
        @endif
        <div class="col-12"><label class="form-label small mb-0" for="nota-{{ $risposta->id }}">Nota interna</label><textarea class="form-control form-control-sm" id="nota-{{ $risposta->id }}" name="nota_interna" rows="2" maxlength="5000">{{ $risposta->nota_interna }}</textarea></div>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
        <button type="submit" class="btn btn-sm btn-outline-primary">Salva</button>
        @if ($daProtocollare)<a href="{{ route('protocollo.index', ['risposta' => $risposta->id]) }}#nuova" class="btn btn-sm btn-outline-secondary">Prepara in protocollo</a>@endif
        @if ($protocollo)<span class="small">Protocollo @can('view', $protocollo)<a href="{{ route('protocollo.index', ['cerca' => $protocollo->numero_completo]) }}">{{ $protocollo->numero_completo }}</a>@else{{ $protocollo->numero_completo }}@endcan @if ($protocollo->annullata_il)(annullata)@endif</span>@endif
    </div>
</form>
