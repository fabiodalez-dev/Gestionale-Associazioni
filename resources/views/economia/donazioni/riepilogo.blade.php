@extends('layouts.app')

@section('title', 'Riepiloghi donazioni')

@php($euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.'))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">Donazioni del {{ $anno }}</h1>
    <div class="d-flex gap-2 flex-wrap">
        <form method="GET"><label class="visually-hidden" for="anno">Anno</label><select class="form-select" id="anno" name="anno" data-invio-automatico>@foreach (range(\App\Support\OraItaliana::oggi()->year, max(2017, \App\Support\OraItaliana::oggi()->year - 8)) as $a)<option value="{{ $a }}" @selected($a === $anno)>{{ $a }}</option>@endforeach</select></form>
        <a href="{{ route('donazioni.index') }}" class="btn btn-outline-secondary">Elenco donazioni</a>
    </div>
</div>

<div class="card mb-4"><div class="card-body">
    <div class="d-flex justify-content-between flex-wrap gap-2 mb-2">
        <h2 class="h5 mb-0">Attestazioni per i donatori</h2>
        @can('create', \App\Models\Donazione::class)
            @if ($donatori->whereNotNull('email')->isNotEmpty())
                <form method="POST" action="{{ route('donazioni.invia') }}" data-conferma="Inviare il riepilogo a tutti i donatori con un'email?">@csrf<input type="hidden" name="anno" value="{{ $anno }}"><button type="submit" class="btn btn-sm btn-outline-primary">Invia a tutti</button></form>
            @endif
        @endcan
    </div>
    <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>Donatore</th><th>Codice fiscale</th><th class="text-end">Tracciabili</th><th class="text-end">Contanti</th><th></th></tr></thead>
        <tbody>
            @forelse ($donatori as $donatore)
                <tr>
                    <td>{{ $donatore['nome'] }}<div class="small text-muted">{{ $donatore['email'] }}</div></td>
                    <td>
                        @if ($donatore['codice_fiscale'])
                            {{ $donatore['codice_fiscale'] }}
                        @elsecan('update', $donatore['donazioni'][0])
                            <form method="POST" action="{{ route('donazioni.donatore', $donatore['id']) }}" class="d-flex gap-1">@csrf @method('PUT')<input type="hidden" name="anno" value="{{ $anno }}"><input type="text" name="codice_fiscale" class="form-control form-control-sm text-uppercase" style="width: 11rem" maxlength="16" required aria-label="Codice fiscale di {{ $donatore['nome'] }}"><button type="submit" class="btn btn-sm btn-outline-secondary">Salva</button></form>
                        @else
                            Manca
                        @endif
                    </td>
                    <td class="text-end text-nowrap">{{ $euro($donatore['tracciabile']) }}</td>
                    <td class="text-end text-nowrap">{{ $euro($donatore['contanti']) }}</td>
                    <td class="text-end text-nowrap">
                        <a href="{{ route('donazioni.attestazione', [$donatore['id'], 'anno' => $anno]) }}" class="btn btn-sm btn-outline-secondary">PDF</a>
                        @can('create', \App\Models\Donazione::class)
                            @if ($donatore['email'])
                                <form method="POST" action="{{ route('donazioni.invia') }}" class="d-inline">@csrf<input type="hidden" name="anno" value="{{ $anno }}"><input type="hidden" name="donazione_id" value="{{ $donatore['id'] }}"><button type="submit" class="btn btn-sm btn-outline-primary">Invia</button></form>
                            @endif
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-3">Nessuna donazione con un donatore riconoscibile.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    <p class="small text-muted mb-0">I contanti non danno diritto a detrazioni: nel PDF sono indicati a parte.</p>
</div></div>

<div class="card mb-4"><div class="card-body">
    <h2 class="h5">File per il 730 precompilato</h2>
    <p>{{ $erogazioni->count() }} donatori, {{ $rimborsi->count() }} rimborsi di anni precedenti. Restano fuori i contanti, chi non ha dato il codice fiscale e chi si è opposto.</p>
    @if ($mancanti !== [])
        <div class="alert alert-warning">Da completare nei dati dell'associazione: {{ implode(' ', $mancanti) }}</div>
    @endif
    @can('create', \App\Models\Donazione::class)
        <form method="GET" action="{{ route('donazioni.tracciato-file') }}" class="row g-2 align-items-end">
            <input type="hidden" name="anno" value="{{ $anno }}">
            <div class="col-md-4"><label class="form-label" for="invio">Tipo di invio</label><select class="form-select" id="invio" name="invio"><option value="0">Ordinario</option><option value="1">Sostitutivo</option><option value="2">Annullamento</option></select></div>
            <div class="col-md-4"><label class="form-label" for="protocollo">Protocollo del file da sostituire</label><input type="text" inputmode="numeric" class="form-control" id="protocollo" name="protocollo" maxlength="17"></div>
            <div class="col-auto"><button type="submit" class="btn btn-primary" @disabled($mancanti !== [])>Scarica il file</button></div>
        </form>
    @endcan
    <p class="small text-muted mt-3 mb-0">Prima dell'invio controllalo con il software di controllo dell'Agenzia delle entrate. Termine e obbligo di invio dipendono dalle entrate dell'associazione: verificali con il consulente.</p>
</div></div>

@can('manageSettings', $associazione)
    <div class="card"><form method="POST" action="{{ route('donazioni.impostazioni') }}" class="card-body row g-2">
        @csrf
        @method('PUT')
        <h2 class="h5">Impostazioni</h2>
        <div class="col-md-6"><label class="form-label" for="tipologia">Tipo di ente</label><select class="form-select" id="tipologia" name="tipologia">@foreach (\App\Settings\DonazioniSettings::TIPOLOGIE as $codice => $nome)<option value="{{ $codice }}" @selected($impostazioni->tipologia === (string) $codice)>{{ $nome }}</option>@endforeach</select></div>
        <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="requisiti" name="requisiti" value="1" @checked($impostazioni->requisiti)><label class="form-check-label" for="requisiti">Rispetta i requisiti dell'art. 14, comma 2, D.L. 35/2005 (solo beni culturali e ricerca)</label></div></div>
        <div class="col-12"><div class="form-check"><input type="checkbox" class="form-check-input" id="ricevute" name="ricevute" value="1" @checked($impostazioni->ricevute)><label class="form-check-label" for="ricevute">Emetti una ricevuta numerata per ogni donazione e allegala al ringraziamento</label></div><div class="form-text">I numeri sono nella stessa serie delle ricevute delle quote. Senza, la ricevuta si emette dall'elenco delle donazioni, quando serve.</div></div>
        <div class="col-12"><label class="form-label" for="testo_attestazione">Testo sull'attestazione e sulle ricevute</label><textarea class="form-control" id="testo_attestazione" name="testo_attestazione" rows="3" maxlength="2000">{{ $impostazioni->testo_attestazione }}</textarea><div class="form-text">Per esempio l'iscrizione al RUNTS e la norma sulla detrazione, come indicato dal consulente.</div></div>
        <div class="col-12"><button type="submit" class="btn btn-outline-primary">Salva</button></div>
    </form></div>
@endcan
@endsection
