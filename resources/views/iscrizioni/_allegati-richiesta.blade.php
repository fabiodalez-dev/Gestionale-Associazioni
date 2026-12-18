{{--
    Firma e certificato medico inviati con il modulo di iscrizione (issue
    #104), serviti dal disco privato con le rotte autorizzate della
    richiesta. Il certificato non ancora registrato tra i documenti del
    socio si scarica da qui; dopo, sta nella scheda del socio.

    Parametri: $richiesta.
--}}
@php
    $documentoCertificato = $richiesta->certificatoDocumento;
@endphp
@if ($richiesta->haFirma() || $richiesta->haCertificatoDaRegistrare() || $documentoCertificato !== null)
    <div class="mt-2 small" data-allegati-richiesta>
        @if ($richiesta->haCertificatoDaRegistrare())
            <div class="mb-1">
                <i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>
                <a href="{{ route('richieste-iscrizione.certificato', $richiesta) }}">Certificato medico</a>
                <span class="text-muted">
                    ({{ \App\Models\DocumentoSocio::TIPI_DOCUMENTO[$richiesta->certificato_tipo] ?? $richiesta->certificato_tipo }}@if ($richiesta->certificato_scadenza), scade il {{ $richiesta->certificato_scadenza->format('d/m/Y') }}@endif)
                </span>
                @if ($richiesta->isInAttesa())
                    <div class="text-muted">Approvando, il certificato passa tra i documenti del socio.</div>
                @elseif ($richiesta->isApprovata() && $richiesta->socio)
                    @can('gestisci', $richiesta)
                        <form method="POST" action="{{ route('richieste-iscrizione.certificato.registra', $richiesta) }}" class="mt-1">
                            @csrf
                            <button type="submit" class="btn btn-outline-primary btn-sm">
                                <i class="bi bi-folder-check me-1" aria-hidden="true"></i>Controllato: registra tra i documenti del socio
                            </button>
                        </form>
                    @endcan
                @endif
            </div>
        @elseif ($documentoCertificato !== null && $richiesta->socio)
            <div class="mb-1 text-muted">
                <i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>Certificato medico registrato tra i
                <a href="{{ route('soci.show', [$richiesta->socio, 'tab' => 'documenti']) }}">documenti del socio</a>.
            </div>
        @endif
        @if ($richiesta->haFirma())
            <figure class="mb-0">
                <img src="{{ route('richieste-iscrizione.firma', $richiesta) }}" alt="Firma tracciata nel modulo di iscrizione"
                     class="border rounded bg-white" style="max-width: 260px; max-height: 90px;" loading="lazy">
                <figcaption class="text-muted">Firmata il {{ $richiesta->firmata_at?->format('d/m/Y H:i') }}</figcaption>
            </figure>
        @endif
    </div>
@endif
