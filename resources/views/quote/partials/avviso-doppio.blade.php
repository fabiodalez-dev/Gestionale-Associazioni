{{-- Issue #62: pagamento su quota già pagata, conferma esplicita --}}
@if (is_array(session('pagamento_doppio')))
    @php $doppio = session('pagamento_doppio'); @endphp
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2" data-pagamento-doppio>
        <span><i class="bi bi-exclamation-triangle me-1"></i>La quota è già {{ $doppio['dettagli'] }}. Se il socio ha pagato davvero una seconda volta, registra il pagamento tra quelli da verificare: la quota non cambia.</span>
        <form method="POST" action="{{ route('quote.pagamento', $doppio['quota_id']) }}" class="m-0">
            @csrf
            <input type="hidden" name="payment_method" value="{{ $doppio['payment_method'] }}">
            <input type="hidden" name="payment_date" value="{{ $doppio['payment_date'] }}">
            <input type="hidden" name="conferma_doppio" value="1">
            @if ($daSocio ?? false)<input type="hidden" name="da" value="socio">@endif
            <button type="submit" class="btn btn-sm btn-warning">Registra comunque</button>
        </form>
    </div>
@endif
