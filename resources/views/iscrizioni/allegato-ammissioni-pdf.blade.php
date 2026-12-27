<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <title>Allegato al verbale: ammissione di nuovi soci</title>
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        @page { margin: 40px 40px 55px; }
        body { font-size: 11px; color: #222; line-height: 1.4; }
        h1 { font-size: 15px; margin: 12px 0 6px; }
        h2 { font-size: 12px; margin: 18px 0 6px; }
        table { width: 100%; border-collapse: collapse; margin: 8px 0; }
        th, td { border: 1px solid #ccc; padding: 5px 6px; font-size: 10px; text-align: left; }
        th { background: #f2f2f2; }
        tr { page-break-inside: avoid; }
        .bozza { border: 2px solid #b02a37; color: #b02a37; padding: 6px 10px; font-size: 13px; font-weight: bold; text-align: center; }
        .firme td { height: 26px; }
        .pie { position: fixed; bottom: -35px; left: 0; right: 0; font-size: 9px; color: #666; text-align: center; }
        .pie .pagina::after { content: counter(page); }
    </style>
</head>
<body>
    <div class="pie">{{ $bozza ? 'BOZZA — ' : '' }}{{ $associazione->nome }} — pagina <span class="pagina"></span></div>
    @if ($bozza)
        <p class="bozza">BOZZA — {{ $seduta->registrata() ? 'delibera non ancora applicata a tutte le domande' : 'delibera non ancora registrata' }}</p>
    @endif
    {!! $logoImg !!}
    <p><strong>{{ $associazione->nome }}</strong>@if ($associazione->codice_fiscale), C.F. {{ $associazione->codice_fiscale }}@endif</p>
    <h1>Allegato al verbale{{ $riunione->verbale?->numero_completo ? ' n. '.$riunione->verbale->numero_completo : '' }}: ammissione di nuovi soci</h1>
    <p>
        {{ $riunione->organoLabel() }} del {{ $riunione->data_ora->format('d/m/Y') }}{{ filled($riunione->luogo) ? ', '.$riunione->luogo : '' }}<br>
        Delibera n. {{ $seduta->delibera_numero ?? '__________' }} del {{ $seduta->delibera_data?->format('d/m/Y') ?? '____________' }}<br>
        @if ($seduta->registrata())
            Voti: favorevoli {{ $seduta->favorevoli }}, contrari {{ $seduta->contrari }}, astenuti {{ $seduta->astenuti }}, salvo dove è indicato un voto diverso.
        @else
            Voti: favorevoli ______ contrari ______ astenuti ______
        @endif
    </p>

    <table>
        <thead>
            <tr>
                <th style="width: 20px;">N.</th><th>Candidato</th>
                @if ($seduta->registrata())<th>N. socio</th>@endif
                @if ($conNascita)<th>Data di nascita</th>@endif
                <th>Tipo di socio</th><th>Domanda del</th><th>Esito</th><th>Favorevoli</th><th>Contrari</th><th>Astenuti</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($candidati as $candidato)
                @php
                    $domanda = $candidato->richiesta;
                    $voti = $candidato->voti($seduta);
                    $nascita = $domanda?->socio?->data_nascita?->format('d/m/Y') ?? rescue(fn () => filled($domanda?->dati_form['data_nascita'] ?? null) ? \Illuminate\Support\Carbon::parse($domanda->dati_form['data_nascita'])->format('d/m/Y') : null, null, false);
                @endphp
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $domanda?->nomeCandidato() }}</td>
                    @if ($seduta->registrata())<td>{{ ($candidato->applicato(\App\Models\CandidatoSeduta::AMMESSO) ? $domanda?->socio?->numero_socio : null) ?: '—' }}</td>@endif
                    @if ($conNascita)<td>{{ $nascita ?? '—' }}</td>@endif
                    <td>{{ $candidato->tipo_socio ?? $domanda?->socio?->tipoSocio?->nome ?? '—' }}</td>
                    <td>{{ $domanda?->dataDomanda()?->format('d/m/Y') }}</td>
                    <td>{{ \App\Models\CandidatoSeduta::ESITI[$candidato->esito] ?? '' }}@if ($candidato->errore) (da completare)@endif</td>
                    @foreach (['favorevoli', 'contrari', 'astenuti'] as $voce)
                        <td>{{ $voti[$voce] ?? ($candidato->esito ? '—' : '') }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($seduta->registrata())
        <p>Ammessi: {{ $candidati->where('esito', 'ammesso')->count() }}. Respinti: {{ $candidati->where('esito', 'respinto')->count() }}. Rinviati: {{ $candidati->where('esito', 'rinviato')->count() }}.</p>
    @endif

    @if ($motivi !== [])
        <h2>Motivi del rigetto</h2>
        @foreach ($motivi as $riga => $rigetto)
            <p>{{ $riga }}. <strong>{{ $rigetto['nome'] }}</strong>: {!! nl2br(e($rigetto['motivo'])) !!}</p>
        @endforeach
    @endif

    <h2>Firme</h2>
    <table class="firme">
        <thead><tr><th style="width: 35%;">Nome</th><th style="width: 25%;">Carica</th><th>Firma</th></tr></thead>
        <tbody>
            @forelse ($riunione->partecipanti as $partecipante)
                <tr><td>{{ $partecipante->nomeCompleto() }}</td><td>{{ $partecipante->carica_ruolo }}</td><td></td></tr>
            @empty
                <tr><td></td><td>Presidente</td><td></td></tr>
                <tr><td></td><td>Segretario</td><td></td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
