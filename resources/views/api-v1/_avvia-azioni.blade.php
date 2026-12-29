{{-- Pulsanti delle azioni esterne su una voce: $azioni, $da, $risorsa, $su (testo della conferma); $soloIcona nelle righe degli elenchi --}}
@foreach ($azioni as $azione)
    <form method="POST" action="{{ route('azioni-esterne.avvia', $azione) }}" class="d-inline">
        @csrf
        <input type="hidden" name="da" value="{{ $da }}">
        <input type="hidden" name="risorsa_id" value="{{ $risorsa->getKey() }}">
        <button type="submit" class="btn btn-outline-secondary{{ ($soloIcona ?? false) ? ' btn-sm rounded-0' : '' }}" title="{{ $azione->nome }}" data-conferma="Avviare «{{ $azione->nome }}» per {{ $su }}? La richiesta va a {{ parse_url($azione->url, PHP_URL_HOST) }}."><i class="bi {{ $azione->icona }}{{ ($soloIcona ?? false) ? '' : ' me-1' }}"></i><span @class(['visually-hidden' => $soloIcona ?? false])>{{ $azione->nome }}</span></button>
    </form>
@endforeach
