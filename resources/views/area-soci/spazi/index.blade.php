@extends('area-soci.layouts.app')

@section('title', 'Spazi - Area Riservata')

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom"><h1 class="h2"><i class="bi bi-door-open me-2"></i>Prenota uno spazio</h1></div>

    @if ($mie->isNotEmpty())
        <h2 class="h5">Le mie prenotazioni</h2>
        <ul class="list-group mb-4">
            @foreach ($mie as $prenotazione)
                <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <strong>{{ $prenotazione->spazio?->nome }}</strong><br>{{ $prenotazione->quando() }}
                        <div class="small text-muted">
                            {{ \App\Models\PrenotazioneSpazio::STATI[$prenotazione->stato] ?? $prenotazione->stato }}
                            @if ((float) $prenotazione->importo > 0) · € {{ number_format((float) $prenotazione->importo, 2, ',', '.') }}{{ $prenotazione->quota?->isPagata() ? ', pagata' : '' }}@endif
                        </div>
                        @if ($prenotazione->paga_entro && $prenotazione->quota?->isPagata() === false)
                            <div class="small text-danger">Da pagare entro il {{ $prenotazione->paga_entro->copy()->timezone('Europe/Rome')->format('d/m/Y H:i') }}</div>
                        @endif
                    </div>
                    <div class="d-flex gap-2">
                        @if (! in_array($prenotazione->stato, \App\Models\PrenotazioneSpazio::CHIUSI, true) && $prenotazione->quota?->hasValidPaymentToken())
                            <a class="btn btn-primary btn-sm" href="{{ route('pagamento.show', ['token' => $prenotazione->quota->payment_token]) }}">Paga ora</a>
                        @endif
                        @if (in_array($prenotazione->id, $annullabili, true))
                            <form method="POST" action="{{ route('area-soci.spazi.annulla', $prenotazione) }}" data-conferma="Annullare questa prenotazione?">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-sm">Annulla</button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($spazi->isEmpty())<p class="text-muted">Nessuno spazio da prenotare.</p>@endif
    <div class="row g-3">
        @foreach ($spazi as $spazio)
            <div class="col-md-6 col-lg-4">
                <div class="card h-100"><div class="card-body d-flex flex-column">
                    <h2 class="h5">{{ $spazio->nome }}</h2>
                    @if ($spazio->descrizione)<p class="small text-muted">{{ \Illuminate\Support\Str::limit($spazio->descrizione, 160) }}</p>@endif
                    <p class="small">{{ (float) $spazio->soci_tariffa > 0 ? '€ '.number_format((float) $spazio->soci_tariffa, 2, ',', '.') : 'Gratuito' }} per {{ $spazio->soci_durata }} minuti</p>
                    <a href="{{ route('area-soci.spazi.show', $spazio->id) }}" class="btn btn-outline-primary btn-sm mt-auto align-self-start stretched-link">Vedi gli orari</a>
                </div></div>
            </div>
        @endforeach
    </div>
@endsection
