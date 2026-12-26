{{-- Pulsante che mostra ai soci o toglie: $azione, $visibile, $conferma. --}}
<form method="POST" action="{{ $azione }}" class="d-inline" data-conferma="{{ $visibile ? 'Togliere ai soci la possibilità di leggerlo?' : $conferma }}">
    @csrf
    <input type="hidden" name="visibile_ai_soci" value="{{ $visibile ? 0 : 1 }}">
    <button type="submit" class="btn btn-sm {{ $visibile ? 'btn-outline-success' : 'btn-outline-secondary' }}" title="{{ $visibile ? 'Togli ai soci' : 'Mostra ai soci' }}">
        <i class="bi bi-people"></i><span class="visually-hidden">{{ $visibile ? 'Togli ai soci' : 'Mostra ai soci' }}</span>
    </button>
</form>
