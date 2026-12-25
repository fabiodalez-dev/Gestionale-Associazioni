{{-- Esito del controllo SPF, DKIM e DMARC. Riceve $settings, $esitoDominio e $dnsDisponibile --}}
@php($stati = \App\Services\Email\ControlloDominioPosta::STATI)
@if (! $dnsDisponibile)
    <div class="alert alert-warning mb-3">
        Il tuo hosting non permette al gestionale di leggere il DNS (funzione <code>dns_get_record</code> disattivata). Puoi fare il controllo a mano: vedi qui sotto.
    </div>
@elseif ($esitoDominio !== null)
    <p class="text-muted small mb-2">Dominio <strong>{{ $esitoDominio['dominio'] }}</strong>, controllato il {{ $settings->controllo_dominio_il->timezone('Europe/Rome')->format('d/m/Y H:i') }}</p>
    @foreach ($esitoDominio['cambiati'] as $cambiato)
        <div class="alert alert-warning py-2 mb-2">È cambiato dall'ultimo controllo. {{ $cambiato }}</div>
    @endforeach
    @php($righe = [...array_map(fn ($a) => ['nome' => 'Mittente', ...$a], $esitoDominio['avvisi']), ...collect($esitoDominio['voci'])->map(fn ($v, $k) => ['nome' => strtoupper($k), ...$v])->values()])
    <ul class="list-group mb-3">
        @foreach ($righe as $i => $riga)
            <li class="list-group-item" data-controllo="{{ strtolower($riga['nome']) }}">
                <div class="d-flex align-items-center gap-2 mb-1">
                    <strong>{{ $riga['nome'] }}</strong>
                    <span class="badge {{ $stati[$riga['stato']][1] }}">{{ $riga['nome'] === 'Mittente' && $riga['stato'] === 'ok' ? 'A posto' : $stati[$riga['stato']][0] }}</span>
                </div>
                <div>{{ $riga['testo'] }}</div>
                @if (isset($riga['record']))
                    <code class="d-block small text-break mt-1" style="white-space: pre-line;">{{ $riga['record'] }}</code>
                @endif
                @if (isset($riga['frase']))
                    <details class="mt-2">
                        <summary>Cosa scrivere a chi gestisce il dominio</summary>
                        <p class="border rounded p-2 my-2" id="frase-dominio-{{ $i }}">{{ $riga['frase'] }}</p>
                        <button type="button" class="btn btn-outline-secondary" data-copia-da="frase-dominio-{{ $i }}" data-copia-feedback="Copiato"><i class="bi bi-clipboard me-1"></i>Copia</button>
                    </details>
                @endif
            </li>
        @endforeach
    </ul>
@elseif ($settings?->controllo_dominio_il !== null)
    <p class="text-muted">Il mittente o il server è cambiato dopo l'ultimo controllo. Ripetilo.</p>
@endif
