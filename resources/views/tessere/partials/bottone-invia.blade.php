{{-- Pulsante «Invia per email» di una tessera; $esteso mostra anche il testo --}}
@can('update', $tessera)
    @if ($tessera->motivoNonInviabile() === null)
        <form method="POST" action="{{ route('tessere.invia', $tessera) }}" class="d-inline" data-conferma="Inviare per email la tessera {{ $tessera->numero_tessera }}?">
            @csrf
            <button type="submit" class="btn btn-sm btn-outline-secondary" title="Invia per email" aria-label="Invia per email la tessera {{ $tessera->numero_tessera }}">
                <i class="bi bi-envelope"></i>@if ($esteso ?? false) Invia per email @endif
            </button>
        </form>
    @endif
@endcan
