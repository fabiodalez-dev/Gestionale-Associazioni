{{-- Risultati lista tessere (renderizzato anche in modalità AJAX) --}}
@if ($tessere->isEmpty())
    <div class="text-center text-muted py-5">
        <i class="bi bi-credit-card-2-front" style="font-size:3rem;"></i>
        <p class="mt-2 mb-0">Nessuna tessera trovata per i filtri selezionati.</p>
    </div>
@else
    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead>
                <tr>
                    @can('inviare', \App\Models\Tessera::class)
                        <th style="width: 40px"><input type="checkbox" class="form-check-input" id="tutteTessere" aria-label="Seleziona tutte le tessere"></th>
                    @endcan
                    <th>Socio</th>
                    <th>N. Tessera</th>
                    <th>Anno</th>
                    <th>Emissione</th>
                    <th>Scadenza</th>
                    <th>Tipo</th>
                    <th>Stato</th>
                    <th>Evento</th>
                    <th class="text-end">Azioni</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($tessere as $tessera)
                    @php
                        $statoVis = $tessera->statoVisualizzato();
                        $badgeClass = match ($statoVis) {
                            \App\Models\Tessera::STATO_ATTIVA => 'bg-success',
                            \App\Models\Tessera::STATO_SCADUTA => 'bg-danger',
                            \App\Models\Tessera::STATO_SOSPESA => 'bg-warning text-dark',
                            default => 'bg-secondary',
                        };
                        $giorniAllaScadenza = $tessera->data_scadenza
                            ? (int) \App\Support\OraItaliana::oggi()->diffInDays($tessera->data_scadenza, false)
                            : null;
                    @endphp
                    <tr>
                        @can('inviare', \App\Models\Tessera::class)
                            <td><input type="checkbox" class="form-check-input tessera-check" form="inviaTessereForm" name="tessere[]" value="{{ $tessera->id }}" aria-label="Seleziona la tessera {{ $tessera->numero_tessera }}"></td>
                        @endcan
                        <td>
                            <strong>{{ $tessera->socio?->cognome }} {{ $tessera->socio?->nome }}</strong>
                            <div class="small text-muted">N. socio: {{ $tessera->socio?->numero_socio }}</div>
                        </td>
                        <td>{{ $tessera->numero_tessera }}</td>
                        <td>{{ $tessera->annoScritto() }}</td>
                        <td>{{ $tessera->data_emissione?->format('d/m/Y') }}</td>
                        <td>
                            {{ $tessera->data_scadenza?->format('d/m/Y') }}
                            @if ($tessera->isScadutaEffettiva())
                                <span class="badge bg-danger ms-1">Scaduta</span>
                            @elseif ($giorniAllaScadenza !== null && $giorniAllaScadenza <= $sogliaInScadenza)
                                <span class="badge bg-warning text-dark ms-1">In scadenza</span>
                            @endif
                        </td>
                        <td>{{ $tessera->socio?->tipoSocio?->nome ?? $tessera->template_tessera ?? 'Default' }}</td>
                        <td><span class="badge {{ $badgeClass }}">{{ $statoVis }}</span>
                            @include('tessere.partials.stato-invio')
                        </td>
                        <td>{{ $tessera->eventoCreazione?->titolo ?? '—' }}</td>
                        <td class="text-end text-nowrap">
                            @include('tessere.partials.bottone-invia')
                            <div class="btn-group">
                                <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" title="PDF tessera" aria-label="PDF tessera">
                                    <i class="bi bi-file-earmark-pdf"></i>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    @foreach ($formatiStampa as $valoreFormato => $etichettaFormato)
                                    <li>
                                        <a class="dropdown-item" target="_blank" rel="noopener"
                                           href="{{ route('tessere.pdf', ['tessera' => $tessera, 'formato' => $valoreFormato]) }}">
                                            {{ $etichettaFormato }}
                                        </a>
                                    </li>
                                    @endforeach
                                </ul>
                            </div>
                            <a href="{{ route('tessere.stampa', $tessera) }}" target="_blank" class="btn btn-sm btn-outline-secondary" title="Stampa card">
                                <i class="bi bi-printer"></i>
                            </a>
                            @can('update', $tessera)
                            <button type="button"
                                    class="btn btn-sm btn-outline-primary btn-edit-tessera"
                                    title="Modifica"
                                    data-id="{{ $tessera->id }}"
                                    data-socio-id="{{ $tessera->socio_id }}"
                                    data-numero="{{ $tessera->numero_tessera }}"
                                    data-anno="{{ $tessera->anno_validita }}"
                                    data-emissione="{{ $tessera->data_emissione?->toDateString() }}"
                                    data-scadenza="{{ $tessera->data_scadenza?->toDateString() }}"
                                    data-stato="{{ $tessera->stato }}"
                                    data-evento-id="{{ $tessera->evento_creazione_id }}"
                                    data-update-url="{{ route('tessere.update', $tessera) }}">
                                <i class="bi bi-pencil"></i>
                            </button>
                            @endcan
                            @can('delete', $tessera)
                            <form method="POST" action="{{ route('tessere.destroy', $tessera) }}" class="d-inline"
                                  data-conferma="Eliminare definitivamente la tessera {{ $tessera->numero_tessera }}?">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Elimina">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </form>
                            @endcan
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
