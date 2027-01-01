{{-- Modalità ASD/SSD (issue #83): certificati medici dei soci attivi, da PanoramicaDashboard::asd() --}}
@php
    $conteggiCertificati = $asd['conteggi'];
    $etichetteCertificati = \App\Services\Asd\CertificatiMedici::ETICHETTE;
@endphp
<div class="card mb-4" data-widget="certificati-medici">
    <div class="card-head pb-3">
        <div>
            <h2>Certificati medici</h2>
            <div class="sub">Soci attivi</div>
        </div>
        <a href="{{ route('certificati-medici.index') }}">Vedi tutti</a>
    </div>
    <div class="px-4 pb-3 d-flex flex-wrap gap-2">
        @foreach (['scaduto' => 'bg-danger', 'mancante' => 'bg-danger', 'da_verificare' => 'bg-info', 'in_scadenza' => 'bg-warning', 'valido' => 'bg-success', 'esente' => 'bg-secondary'] as $statoCertificato => $classe)
            <a href="{{ route('certificati-medici.index', ['stato' => $statoCertificato]) }}" class="badge {{ $classe }} text-decoration-none" data-conteggio="{{ $statoCertificato }}">
                {{ $etichetteCertificati[$statoCertificato] }}: {{ $conteggiCertificati[$statoCertificato] }}
            </a>
        @endforeach
    </div>
    @if ($asd['da_sistemare']->isEmpty())
        <div class="panel-empty"><i class="bi bi-check2-circle"></i>Nessun certificato scaduto o in scadenza.</div>
    @else
        <ul class="panel-list">
            @foreach ($asd['da_sistemare'] as $riga)
                @php
                    $socioCertificato = $riga->socio;
                    $giorniCertificato = (int) \App\Support\OraItaliana::giorno()->diffInDays($riga->documento->data_scadenza, false);
                @endphp
                <li>
                    <a class="text-body fw-medium" href="{{ route('soci.show', [$socioCertificato, 'tab' => 'documenti']) }}">{{ $socioCertificato->nome }} {{ $socioCertificato->cognome }}</a>
                    <span class="small text-nowrap {{ $giorniCertificato < 0 ? 'text-danger' : 'text-warning' }}">
                        @if ($giorniCertificato < 0)
                            scaduto da {{ abs($giorniCertificato) }} gg
                        @elseif ($giorniCertificato === 0)
                            scade oggi
                        @else
                            scade tra {{ $giorniCertificato }} gg
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
</div>
