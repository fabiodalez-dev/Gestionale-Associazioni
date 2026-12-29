{{-- Griglia dei permessi dell'API: $campo, $prefisso degli id, $selezionati, $globale, $mostraAssociazioni --}}
@use(App\Services\ApiV1\PermessiApi)
<fieldset class="mb-3" data-permessi-api>
    <legend class="form-label fs-6">Permessi <span class="text-danger">*</span></legend>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-2" data-no-schede>
            <thead><tr><th scope="col">Dati</th><th scope="col">Lettura</th><th scope="col">Scrittura</th></tr></thead>
            <tbody>
                @foreach (PermessiApi::RISORSE as $risorsa => $voce)
                    @continue($risorsa === 'associazioni' && ! $globale && ! $mostraAssociazioni)
                    <tr>
                        <th scope="row" class="fw-normal"><span class="fw-semibold">{{ $voce['nome'] }}</span><div class="small text-muted">{{ implode('. ', array_column($voce['azioni'], 'descrizione')) }}.</div></th>
                        @foreach ([PermessiApi::LETTURA => 'lettura', PermessiApi::SCRITTURA => 'scrittura'] as $azione => $etichetta)
                            <td>
                                @isset($voce['azioni'][$azione])
                                    @php($permesso = $risorsa.':'.$azione)
                                    <input class="form-check-input" type="checkbox" name="{{ $campo }}[]" value="{{ $permesso }}" id="{{ $prefisso }}-{{ $permesso }}" title="{{ $permesso }}" aria-label="{{ $voce['nome'] }}, {{ $etichetta }}" data-permesso @checked(in_array($permesso, $selezionati, true))>
                                @else
                                    <span class="text-muted" aria-hidden="true">–</span>
                                @endisset
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <button type="button" class="btn btn-sm btn-outline-secondary mb-2" data-permessi-attuali>Seleziona tutti quelli attuali</button>
    <div class="form-check">
        <input class="form-check-input" type="checkbox" name="{{ $campo }}[]" value="{{ PermessiApi::TUTTO }}" id="{{ $prefisso }}-tutto" data-permesso-tutto @checked(in_array(PermessiApi::TUTTO, $selezionati, true))>
        <label class="form-check-label" for="{{ $prefisso }}-tutto">Accesso totale (<code>*</code>)</label>
        <div class="form-text">Comprende anche ciò che si aggiungerà con i prossimi aggiornamenti. Se non serve, scegli le singole voci.</div>
    </div>
</fieldset>

@pushOnce('scripts')
<script @cspNonce>
    document.querySelectorAll('[data-permessi-api]').forEach(function (griglia) {
        const voci = Array.from(griglia.querySelectorAll('[data-permesso]'));
        const tutto = griglia.querySelector('[data-permesso-tutto]');
        const bottone = griglia.querySelector('[data-permessi-attuali]');
        // Con l'accesso totale le singole voci non contano
        const aggiorna = function () {
            voci.forEach((v) => { v.disabled = tutto.checked; });
            bottone.disabled = tutto.checked;
        };
        tutto.addEventListener('change', aggiorna);
        bottone.addEventListener('click', function () {
            // L'elenco delle associazioni vale solo per le chiavi globali
            const globale = document.getElementById('apiKeyGlobale');
            voci.forEach((v) => { v.checked = v.value !== 'associazioni:read' || ! globale || ! griglia.closest('form').contains(globale) || globale.checked; });
        });
        aggiorna();
    });
</script>
@endPushOnce
