{{--
    Riepilogo di un'importazione di codici da file (issue #66): conteggio per
    esito e tabella delle righe non riuscite, dal flash "esito_file"
    (App\Support\RiepilogoLettureFile::perSessione).
--}}
@if (is_array(session('esito_file')))
    @php
        $esitoFile = session('esito_file');
        $coloriEsitoFile = [
            'registrato' => 'success',
            'gia_registrato' => 'warning',
            'non_trovato' => 'danger',
            'non_valido' => 'danger',
            'ripetuto' => 'secondary',
        ];
    @endphp
    <div class="alert alert-light border mt-3" role="status" id="riepilogo-letture-file">
        <div class="fw-semibold mb-2"><i class="bi bi-file-earmark-check me-1"></i>{{ $esitoFile['titolo'] ?? 'Importazione da file' }}</div>
        <div class="d-flex flex-wrap gap-2 mb-2">
            @foreach (($esitoFile['conteggi'] ?? []) as $esito => $numero)
                <span class="badge bg-{{ $coloriEsitoFile[$esito] ?? 'secondary' }}" data-esito="{{ $esito }}">
                    {{ \App\Support\EsitoLettura::etichetta($esito) }}: {{ $numero }}
                </span>
            @endforeach
        </div>
        @if (! empty($esitoFile['errori']))
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead><tr><th>Riga</th><th>Codice</th><th>Motivo</th></tr></thead>
                    <tbody>
                        @foreach ($esitoFile['errori'] as $errore)
                            <tr>
                                <td>{{ $errore['riga'] }}</td>
                                <td><code>{{ $errore['codice'] }}</code></td>
                                <td>{{ $errore['messaggio'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @if (! empty($esitoFile['avvisi']))
            <div class="fw-semibold mt-3 mb-1 text-warning-emphasis"><i class="bi bi-exclamation-triangle me-1"></i>Ingressi registrati con un avviso</div>
            <div class="table-responsive">
                <table class="table table-sm mb-0" data-avvisi-letture>
                    <thead><tr><th>Riga</th><th>Codice</th><th>Socio</th><th>Avviso</th></tr></thead>
                    <tbody>
                        @foreach ($esitoFile['avvisi'] as $avviso)
                            <tr>
                                <td>{{ $avviso['riga'] }}</td>
                                <td><code>{{ $avviso['codice'] }}</code></td>
                                <td>{{ $avviso['socio'] }}</td>
                                <td>{{ $avviso['avviso'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endif
