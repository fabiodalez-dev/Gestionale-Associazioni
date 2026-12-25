{{-- Dopo l'invio delle tessere: quante in coda e chi resta fuori. Dopo un'emissione di massa: invio di quelle emesse --}}
@php
    $esitoTessere = session('esito_tessere');
    $emesse = session('tessere_emesse');
    $mostrati = 50;
@endphp
@if (is_array($esitoTessere))
    @php
        $esclusi = collect($esitoTessere['esclusi']);
        $daStampare = $esclusi->where('motivo', \App\Services\Tessere\InvioTessere::SENZA_EMAIL)->pluck('tessera');
    @endphp
    <div class="alert alert-{{ $esitoTessere['in_coda'] > 0 ? 'success' : 'warning' }} alert-dismissible fade show mt-3" role="alert">
        <strong>{{ $esitoTessere['in_coda'] === 1 ? '1 tessera in coda' : $esitoTessere['in_coda'].' tessere in coda' }}.</strong>
        @if ($esitoTessere['in_coda'] > 0)
            {{ $esitoTessere['in_coda'] === 1 ? 'Parte' : 'Partono' }} con la coda di invio, nel limite orario della posta.
        @endif
        @if ($esclusi->isNotEmpty())
            <p class="mb-1 mt-2">{{ $esclusi->count() === 1 ? 'Resta fuori:' : 'Restano fuori in '.$esclusi->count().':' }}</p>
            <ul class="mb-0">
                @foreach ($esclusi->take($mostrati) as $escluso)
                    <li>{{ $escluso['nome'] }}: {{ $escluso['motivo'] }}@if ($escluso['motivo'] === \App\Services\Tessere\InvioTessere::SENZA_EMAIL) — <a href="{{ route('tessere.pdf', $escluso['tessera']) }}" target="_blank" rel="noopener" class="alert-link">stampa</a>@endif</li>
                @endforeach
                @if ($esclusi->count() > $mostrati)
                    <li>e altri {{ $esclusi->count() - $mostrati }}.</li>
                @endif
            </ul>
            {{-- Oltre, l'indirizzo della stampa diventa troppo lungo --}}
            @if ($daStampare->count() > 1 && $daStampare->count() <= $mostrati)
                <a href="{{ route('tessere.stampa-massiva', ['ids' => $daStampare->values()->all()]) }}" target="_blank" rel="noopener" class="alert-link d-inline-block mt-2">Stampa le {{ $daStampare->count() }} tessere di chi non ha un'email</a>
            @endif
        @endif
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Chiudi"></button>
    </div>
@endif
@if (is_array($emesse))
    @can('inviare', \App\Models\Tessera::class)
        @php $blocco = min($emesse['quante'], \App\Services\Tessere\InvioTessere::MASSIMO); @endphp
        <form method="POST" action="{{ route('tessere.invia-scelte') }}" class="alert alert-info d-flex flex-wrap align-items-center gap-2 mt-3" data-conferma="Inviare per email {{ $blocco === 1 ? '1 tessera' : $blocco.' tessere' }}?">
            @csrf
            <input type="hidden" name="lotto" value="{{ $emesse['lotto'] }}">
            <input type="hidden" name="da" value="{{ $emesse['da'] }}">
            <span>{{ $emesse['da'] > 0 ? 'Tessere emesse ora ancora da inviare' : 'Tessere emesse ora' }}: {{ $emesse['quante'] }}.@if ($emesse['quante'] > $blocco) Se ne inviano {{ $blocco }} per volta.@endif</span>
            <button type="submit" class="btn btn-primary"><i class="bi bi-envelope me-1"></i>{{ $emesse['da'] > 0 ? 'Invia le prossime' : 'Invia a quelle emesse ora' }}</button>
        </form>
    @endcan
@endif
