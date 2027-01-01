@extends('layouts.app')

@section('title', 'Rimborso spese')

@php($euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.'))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">{{ $rimborso->descrizione }}</h1>
    <div class="d-flex flex-wrap gap-2">
        @if ($rimborso->tipo === \App\Models\RimborsoSpese::TIPO_SPESE)<a href="{{ route('rimborsi.distinta', $rimborso) }}" class="btn btn-outline-primary"><i class="bi bi-file-earmark-pdf me-1"></i>Nota spese in PDF</a>@endif
        <a href="{{ route('rimborsi.index') }}" class="btn btn-outline-secondary">Tutti i rimborsi</a>
    </div>
</div>
<p>{{ $rimborso->socio?->nome_completo }}, richiesta del {{ \App\Support\OraItaliana::di($rimborso->created_at)?->format('d/m/Y') }}. Stato: <strong>{{ ['richiesto' => 'da approvare', 'approvato' => 'approvato, da pagare', 'rifiutato' => 'rifiutato', 'pagato' => 'pagato il '.$rimborso->pagato_il?->format('d/m/Y')][$rimborso->stato] }}</strong>.
    @if ($rimborso->deciso_il)Deciso da {{ $rimborso->deciso?->nome_completo }} il {{ \App\Support\OraItaliana::di($rimborso->deciso_il)?->format('d/m/Y') }}.@endif {{ $rimborso->motivazione }}@if ($rimborso->su_carta) Registrato dalla segreteria con il modulo firmato dal volontario.@endif</p>
<div class="table-responsive"><table class="table align-middle">
    <thead><tr><th>Data</th><th>Spesa</th><th>Prova</th><th class="text-end">Importo</th></tr></thead>
    <tbody>
        @foreach ($rimborso->voci as $voce)
            <tr><td>{{ \Illuminate\Support\Carbon::parse($voce['data'])->format('d/m/Y') }}</td><td>{{ $voce['descrizione'] }}@if ($conto = \App\Models\RimborsoSpese::conto($voce))<br><small>{{ $conto }}</small>@endif</td><td>{{ $rimborso->tipo === \App\Models\RimborsoSpese::TIPO_FORFETTARIO ? 'Forfettario' : ($voce['autocertificata'] ? 'Autocertificazione' : 'Giustificativo') }}</td><td class="text-end text-nowrap">{{ $euro($voce['importo']) }}</td></tr>
        @endforeach
        <tr class="fw-bold"><td colspan="3">Totale</td><td class="text-end text-nowrap">{{ $euro($rimborso->totale) }}</td></tr>
    </tbody>
</table></div>
@if ($rimborso->iban)
    <p>Bonifico su <strong>@can('update', $rimborso){{ $rimborso->iban }}@else{{ \App\Rules\Iban::mascherato($rimborso->iban) }}@endcan</strong>, intestato a {{ $rimborso->intestatario_conto ?? $rimborso->socio?->nome_completo }}.</p>
@endif
@include('allegati._elenco', ['tipo' => 'rimborsi', 'modello' => $rimborso])
@can('update', $rimborso)
    <div class="card mt-3"><div class="card-body">
        @if (in_array($rimborso->stato, ['richiesto', 'approvato'], true))
            <form method="POST" action="{{ route('rimborsi.decidi', $rimborso) }}" class="row g-2 align-items-end mb-3">
                @csrf
                <div class="col-md-6"><label class="form-label" for="motivazione">Nota per il volontario</label><input type="text" class="form-control" id="motivazione" name="motivazione" maxlength="255" value="{{ old('motivazione') }}"></div>
                <div class="col-auto d-flex gap-2">
                    @if ($rimborso->stato === 'richiesto')<button type="submit" name="stato" value="approvato" class="btn btn-success">Approva</button>@endif
                    <button type="submit" name="stato" value="rifiutato" class="btn btn-outline-danger">Rifiuta</button>
                </div>
            </form>
        @endif
        @if ($distinta = $rimborso->bonificoInCorso?->distinta)
            <p class="alert alert-info">È nella <a href="{{ route('bonifici.show', $distinta) }}">distinta dei bonifici del {{ $distinta->esecuzione_il->format('d/m/Y') }}</a>: registra lì il pagamento.</p>
        @elseif ($rimborso->daPagare())
            <details class="mb-3" @if ($errors->hasAny(['iban', 'intestatario_conto'])) open @endif><summary>{{ $rimborso->iban ? 'Cambia il conto' : 'Scrivi l\'IBAN per il bonifico' }}</summary>
                <form method="POST" action="{{ route('rimborsi.iban', $rimborso) }}" class="mt-2">@csrf @method('PUT')
                    @include('economia.rimborsi._conto', ['conto' => $rimborso])
                    <button type="submit" class="btn btn-sm btn-outline-primary">Salva il conto</button>
                </form>
            </details>
        @endif
        @if ($rimborso->stato === 'approvato' && ! $distinta)
            <form method="POST" action="{{ route('rimborsi.paga', $rimborso) }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-6 col-md-3"><label class="form-label" for="data">Pagato il</label><input type="date" class="form-control" id="data" name="data" required value="{{ \App\Support\OraItaliana::oggi()->toDateString() }}"></div>
                <div class="col-6 col-md-3"><label class="form-label" for="metodo">Metodo</label><select class="form-select" id="metodo" name="metodo">@foreach (\App\Http\Controllers\Economia\RimborsoSpeseController::METODI as $codice => $nome)<option value="{{ $codice }}">{{ $nome }}</option>@endforeach</select></div>
                <div class="col-auto"><button type="submit" class="btn btn-primary">Registra pagamento</button></div>
            </form>
        @elseif ($rimborso->stato === 'pagato')
            <form method="POST" action="{{ route('rimborsi.annulla', $rimborso) }}" data-conferma="Annullare il pagamento? Sparisce anche l'uscita in prima nota, con i giustificativi allegati a quella riga.">@csrf<button type="submit" class="btn btn-outline-danger">Annulla pagamento</button></form>
        @elseif ($rimborso->stato === 'rifiutato')
            <p class="mb-0 text-muted">La richiesta è chiusa. Il volontario può presentarne una nuova.</p>
        @endif
    </div></div>
@endcan
@endsection
