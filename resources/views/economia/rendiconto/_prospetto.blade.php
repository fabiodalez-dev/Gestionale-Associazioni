{{-- Schema dei Modelli D ed E, condiviso da pagina e PDF. Il Modello E
     mostra solo i totali di sezione. --}}
@php
    /** @var \App\Services\Economia\RendicontoPerCassa $rendiconto */
    $euro = fn (?float $valore) => $valore === null ? '—' : number_format($valore, 2, ',', '.');
    $sezioni = $rendiconto->sezioni();
    $totali = $rendiconto->totali();
    $saldi = $rendiconto->disponibilita();
    $anni = array_map($rendiconto->calendario->etichetta(...), [$rendiconto->anno, $rendiconto->anno - 1]);
    $investimenti = \App\Support\VociRendiconto::INVESTIMENTI;
    $riga = fn (string $etichetta, array $importi, string $chiave) => compact('etichetta', 'importi', 'chiave');
    $blocchi = [
        ['sezioni' => array_diff_key($sezioni, [$investimenti => 1]), 'righe' => [
            $riga('Totale uscite della gestione', $totali['uscite'], 'uscite'),
            $riga('Totale entrate della gestione', $totali['entrate'], 'entrate'),
            $riga("Avanzo/disavanzo d'esercizio prima delle imposte", $totali['prima_imposte'], 'prima-imposte'),
            $riga('Imposte', $totali['imposte'], 'imposte'),
            $riga("Avanzo/disavanzo d'esercizio prima di investimenti e disinvestimenti patrimoniali e finanziamenti", $totali['gestione'], 'gestione'),
        ]],
        ['sezioni' => [$investimenti => $sezioni[$investimenti]], 'righe' => [
            $riga('Imposte', $totali['imposte_investimenti'], 'imposte-investimenti'),
            $riga('Avanzo/disavanzo da entrate e uscite per investimenti e disinvestimenti patrimoniali e finanziamenti', $totali['investimenti'], 'investimenti'),
            $riga('Avanzo/disavanzo complessivo', $totali['complessivo'], 'complessivo'),
        ]],
    ];
@endphp
@foreach ($blocchi as $blocco)
    <table class="{{ $classe }}">
        <thead>
            <tr>
                <th>Uscite</th><th class="num">{{ $anni[0] }}</th><th class="num">{{ $anni[1] }}</th>
                <th>Entrate</th><th class="num">{{ $anni[0] }}</th><th class="num">{{ $anni[1] }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($blocco['sezioni'] as $codice => $sezione)
                @php $prefisso = $codice === $investimenti ? '' : $codice.') '; @endphp
                <tr class="sezione">
                    @foreach (['uscite', 'entrate'] as $lato)
                        <th>{{ $prefisso.$sezione[$lato]['titolo'] }}</th>
                        @foreach ($sezione[$lato]['totale'] as $importo)
                            <th class="num">{{ $modello === 'E' ? $euro($importo) : '' }}</th>
                        @endforeach
                    @endforeach
                </tr>
                @if ($modello === 'D')
                    @for ($n = 1; $n <= max(count($sezione['uscite']['voci']), count($sezione['entrate']['voci'])); $n++)
                        <tr>
                            @foreach (['uscite', 'entrate'] as $lato)
                                @if ($voce = $sezione[$lato]['voci'][$n] ?? null)
                                    <td>{{ $n }}) {{ $voce['voce'] }}</td>
                                    @foreach ($voce['importi'] as $importo)
                                        <td class="num">{{ $euro($importo) }}</td>
                                    @endforeach
                                @else
                                    <td></td><td></td><td></td>
                                @endif
                            @endforeach
                        </tr>
                    @endfor
                    <tr class="totale">
                        @foreach (['uscite', 'entrate'] as $lato)
                            <td>Totale</td>
                            @foreach ($sezione[$lato]['totale'] as $importo)
                                <td class="num">{{ $euro($importo) }}</td>
                            @endforeach
                        @endforeach
                    </tr>
                @endif
                {{-- Lo schema ministeriale non prevede l'avanzo della sezione E --}}
                @if (! in_array($codice, ['E', $investimenti], true))
                    <tr class="avanzo">
                        <td colspan="4">Avanzo/disavanzo {{ $sezione['nome'] }}</td>
                        @foreach ($sezione['avanzo'] as $importo)
                            <td class="num" @if ($loop->first) data-avanzo="{{ $codice }}" @endif>{{ $euro($importo) }}</td>
                        @endforeach
                    </tr>
                @endif
            @endforeach
            @foreach ($blocco['righe'] as $r)
                <tr class="totale">
                    <td colspan="4">{{ $r['etichetta'] }}</td>
                    @foreach ($r['importi'] as $importo)
                        <td class="num" @if ($loop->first) data-totale="{{ $r['chiave'] }}" @endif>{{ $euro($importo) }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
@endforeach
<table class="{{ $classe }}">
    <thead><tr><th>Cassa e banca {{ $rendiconto->calendario->solare() ? 'al 31 dicembre' : 'a fine esercizio' }}</th><th class="num">{{ $anni[0] }}</th><th class="num">{{ $anni[1] }}</th></tr></thead>
    <tbody>
        <tr><td>Cassa</td>@foreach ($saldi['cassa'] as $saldo)<td class="num">{{ $euro($saldo) }}</td>@endforeach</tr>
        <tr><td>Depositi bancari e postali</td>@foreach ($saldi['banca'] as $saldo)<td class="num">{{ $euro($saldo) }}</td>@endforeach</tr>
    </tbody>
</table>
