{{-- Pagamenti degli eventi prenotati dal socio, o per lui da chi ne ha la tutela (#404). $eventiPagati --}}
@if ($eventiPagati->isNotEmpty())
    <h5 class="mt-4 mb-3">Eventi</h5>
    <div class="table-responsive">
        <table class="table align-middle" data-eventi-pagati>
            <thead><tr><th>Evento</th><th>Stato</th><th class="text-end">Totale</th><th class="text-end">Versato</th><th>Da pagare</th></tr></thead>
            <tbody>
                @foreach ($eventiPagati as $prenotazione)
                    @php
                        [$colore, $stato] = \App\Models\Prenotazione::ETICHETTE[$prenotazione->stato] ?? ['bg-secondary', $prenotazione->stato];
                        $dovuto = $prenotazione->pagamentoDovuto();
                        $entro = $prenotazione->stato === \App\Models\Prenotazione::STATO_ACCONTO_PAGATO ? $dovuto?->entro : $prenotazione->pagareEntro();
                        $rimborsato = (float) $prenotazione->rimborsi->where('stato', \App\Models\RimborsoPrenotazione::FATTO)->sum('importo');
                        $daRimborsare = (float) $prenotazione->rimborsi->where('stato', \App\Models\RimborsoPrenotazione::DA_FARE)->sum('importo');
                        $aperto = in_array($prenotazione->stato, [\App\Models\Prenotazione::STATO_ACCONTO_PAGATO, \App\Models\Prenotazione::STATO_IN_ATTESA_PAGAMENTO], true);
                    @endphp
                    <tr>
                        <td>
                            @if ($prenotazione->evento === null || $prenotazione->evento->trashed()){{ $prenotazione->evento?->titolo ?? 'Evento' }}@else<a href="{{ route('eventi.prenotazioni.index', $prenotazione->evento_id) }}">{{ $prenotazione->evento->titolo }}</a>@endif
                            <div class="small text-muted">{{ $prenotazione->evento?->data_evento?->format('d/m/Y') }}, {{ $prenotazione->codice }}</div>
                        </td>
                        <td><span class="badge {{ $colore }}">{{ $stato }}</span></td>
                        <td class="text-end">€ {{ number_format((float) $prenotazione->importo_totale, 2, ',', '.') }}</td>
                        <td class="text-end">€ {{ number_format($prenotazione->versato(), 2, ',', '.') }}
                            @if ($rimborsato > 0)<div class="small text-muted">rimborsati € {{ number_format($rimborsato, 2, ',', '.') }}</div>@endif
                            @if ($daRimborsare > 0)<div class="small text-danger">da rimborsare € {{ number_format($daRimborsare, 2, ',', '.') }}</div>@endif
                        </td>
                        <td>
                            @if ($aperto)
                                {{ $dovuto === null ? '' : ucfirst($dovuto->tipo).', ' }}€ {{ number_format($prenotazione->importoDovuto(), 2, ',', '.') }}
                                @if ($entro)<div class="small {{ $entro->toDateString() < \App\Support\OraItaliana::oggi()->toDateString() ? 'text-danger' : 'text-muted' }}">entro il {{ $entro->format('d/m/Y') }}</div>@endif
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
