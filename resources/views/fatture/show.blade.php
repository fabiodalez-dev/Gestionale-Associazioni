@extends('layouts.app')

@section('title', ucfirst($fattura->etichetta()))

@php($euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.'))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">{{ ucfirst($fattura->etichetta()) }}</h1>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('fatture.index', ['anno' => $fattura->data->year]) }}" class="btn btn-outline-secondary">Tutte le fatture</a>
        <a href="{{ route('fatture.pdf', $fattura) }}" class="btn btn-outline-secondary"><i class="bi bi-file-earmark-pdf me-1"></i>Copia PDF</a>
        @if ($fattura->xml && $recapiti)
            <a href="{{ route('fatture.xml', $fattura) }}" class="btn btn-primary"><i class="bi bi-filetype-xml me-1"></i>Scarica XML</a>
        @endif
    </div>
</div>

@if ($manca !== [])
    <div class="alert alert-warning">
        <strong>Dati che mancano per emetterla</strong>
        <ul class="mb-0">@foreach ($manca as $dato)<li>{{ $dato }}</li>@endforeach</ul>
        <span class="small">Il cliente si completa nei <a href="{{ route('contatti-esterni.index', ['q' => $fattura->contattoEsterno?->nome]) }}">contatti esterni</a>.</span>
    </div>
@endif

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card"><div class="card-body">
            <p class="mb-1"><strong>{{ $cliente['nome'] ?? 'Cliente eliminato' }}</strong></p>
            <p class="text-muted small">@if ($recapiti){{ $cliente['indirizzo'] ?? '' }}, {{ $cliente['cap'] ?? '' }} {{ $cliente['comune'] ?? '' }} {{ $cliente['provincia'] ?? '' }}<br>@endif
                {{ collect([filled($cliente['partita_iva'] ?? null) ? 'P. IVA '.$cliente['partita_iva'] : null, $recapiti && filled($cliente['codice_fiscale'] ?? null) ? 'C.F. '.$cliente['codice_fiscale'] : null])->filter()->implode(', ') }}</p>
            @if ($fattura->causale)<p>{{ $fattura->causale }}</p>@endif
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Descrizione</th><th class="text-end">Quantità</th><th class="text-end">Prezzo</th><th class="text-end">Totale</th></tr></thead>
                    <tbody>
                        @foreach ($fattura->righe as $riga)
                            <tr><td>{{ $riga['descrizione'] }}</td><td class="text-end">{{ rtrim(rtrim(number_format((float) $riga['quantita'], 2, ',', '.'), '0'), ',') }}</td><td class="text-end text-nowrap">{{ $euro($riga['prezzo']) }}</td><td class="text-end text-nowrap">{{ $euro($riga['totale']) }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr><td colspan="3" class="text-end">Imponibile</td><td class="text-end text-nowrap">{{ $euro($fattura->imponibile) }}</td></tr>
                        <tr><td colspan="3" class="text-end">{{ \App\Models\Movimento::etichettaTrattamentoIva((float) $fattura->aliquota_iva, $fattura->natura_iva) }}</td><td class="text-end text-nowrap">{{ $euro($fattura->imposta) }}</td></tr>
                        <tr class="fw-bold"><td colspan="3" class="text-end">Totale</td><td class="text-end text-nowrap" data-totale>{{ $euro($fattura->totale) }}</td></tr>
                        @if ($fattura->esigibilita === 'S')<tr><td colspan="3" class="text-end">Da incassare (l'IVA la versa l'ente)</td><td class="text-end text-nowrap">{{ $euro($fattura->importoDovuto()) }}</td></tr>@endif
                        @foreach ($fattura->noteCredito as $nota)<tr><td colspan="3" class="text-end"><a href="{{ route('fatture.show', $nota) }}">{{ ucfirst($nota->etichetta()) }}</a></td><td class="text-end text-nowrap">- {{ $euro($nota->importoDovuto()) }}</td></tr>@endforeach
                    </tfoot>
                </table>
            </div>
        </div></div>
    </div>
    <div class="col-lg-4">
        <div class="card"><div class="card-body">
            <p>Data {{ $fattura->data->format('d/m/Y') }}@if ($fattura->scadenza), scadenza {{ $fattura->scadenza->format('d/m/Y') }}@endif</p>
            @if ($fattura->isBozza())
                @can('update', $fattura)
                    <form method="POST" action="{{ route('fatture.emetti', $fattura) }}" data-conferma="Emettere la fattura? Riceve il numero e non si modifica più.">
                        @csrf
                        <button type="submit" class="btn btn-success w-100 mb-2" @disabled($manca !== [])>Emetti</button>
                    </form>
                    <a href="{{ route('fatture.edit', $fattura) }}" class="btn btn-outline-primary w-100 mb-2">Modifica</a>
                @endcan
                @if ($fattura->numero === null)
                    @can('delete', $fattura)
                        <form method="POST" action="{{ route('fatture.destroy', $fattura) }}" data-conferma="Eliminare la bozza?">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-outline-danger w-100">Elimina bozza</button>
                        </form>
                    @endcan
                @endif
            @else
                <p class="small text-muted text-break">File {{ $nomeFile }}</p>
                @if ($fattura->incassata_il)
                    <p class="text-success"><i class="bi bi-check-circle me-1"></i>Saldata il {{ $fattura->incassata_il->format('d/m/Y') }}</p>
                    @can('update', $fattura)
                        <form method="POST" action="{{ route('fatture.annulla-incasso', $fattura) }}" data-conferma="Annullare? Il movimento esce dalla prima nota.">
                            @csrf
                            <button type="submit" class="btn btn-outline-secondary w-100">Annulla saldo</button>
                        </form>
                    @endcan
                @else
                    @unless ($fattura->isDaSaldare())
                        <p><i class="bi bi-check-circle me-1"></i>{{ $fattura->compensata ? 'Scalata dalla fattura '.$fattura->fatturaCollegata?->numeroCompleto().', che non era ancora incassata: niente da restituire.' : 'Stornata per intero: niente da incassare.' }}</p>
                    @endunless
                    @can('update', $fattura)
                        @if ($fattura->isDaSaldare())
                        <p>{{ $fattura->tipo === \App\Models\FatturaEmessa::TIPO_NOTA_CREDITO ? 'Da restituire' : 'Da incassare' }}: <strong data-da-saldare>{{ $euro($fattura->daIncassare()) }}</strong></p>
                        <form method="POST" action="{{ route('fatture.incassa', $fattura) }}" class="mb-3">
                            @csrf
                            <label class="form-label" for="data">Saldata il</label>
                            <input type="date" class="form-control mb-2" id="data" name="data" value="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" required>
                            <label class="form-label" for="metodo">Metodo</label>
                            <input type="text" class="form-control mb-2" id="metodo" name="metodo" maxlength="50" value="bonifico">
                            <button type="submit" class="btn btn-success w-100">Registra in prima nota</button>
                        </form>
                        @endif
                        <form method="POST" action="{{ route('fatture.riapri', $fattura) }}" data-conferma="Riaprirla? Fallo solo se il Sistema di interscambio l'ha scartata.">
                            @csrf
                            <button type="submit" class="btn btn-outline-warning w-100">È stata scartata: correggi</button>
                        </form>
                    @endcan
                @endif
                @can('create', \App\Models\FatturaEmessa::class)
                    @if ($fattura->tipo === \App\Models\FatturaEmessa::TIPO_FATTURA)
                        <a href="{{ route('fatture.create', ['rettifica' => $fattura->id]) }}" class="btn btn-outline-secondary w-100 mt-2">Nota di credito</a>
                    @endif
                @endcan
            @endif
        </div></div>
    </div>
</div>
@endsection
