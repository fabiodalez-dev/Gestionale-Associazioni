@extends('layouts.app')

@section('title', 'Distinta di bonifici')

@php
    $euro = fn ($v) => '€ '.number_format((float) $v, 2, ',', '.');
    $oggi = \App\Support\OraItaliana::oggi();
    $aperta = $distinta->eseguita_il === null;
    $daFare = $bonifici->where('esito', \App\Models\Bonifico::ESITO_IN_CORSO);
    $iniziata = $distinta->iniziata();
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">Bonifici del {{ $distinta->esecuzione_il->format('d/m/Y') }}</h1>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('bonifici.index') }}" class="btn btn-outline-secondary">Tutte le distinte</a>
        @can('update', $distinta)
            @if ($aperta && ! $iniziata)<a href="{{ route('bonifici.file', $distinta) }}" class="btn btn-primary"><i class="bi bi-filetype-xml me-1"></i>Scarica il file</a>@endif
        @endcan
    </div>
</div>
<p>{{ $bonifici->count() }} bonifici, totale {{ $distinta->totaleScritto() }}, dal conto {{ $distinta->conto?->nome }} ({{ \App\Rules\Iban::mascherato($distinta->iban) }}). Codice {{ $distinta->messaggio }}.
    @if (! $aperta) Chiusa il {{ $distinta->eseguita_il->format('d/m/Y') }}.@endif</p>

<form method="POST" action="{{ route('bonifici.esegui', $distinta) }}" data-conferma="Registrare i bonifici? Rimborsi e fatture non segnati risulteranno pagati.">
    @csrf
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr>@if ($aperta)<th>Respinto</th>@endif<th>Beneficiario</th><th>Conto</th><th class="text-end">Importo</th><th>Esito</th></tr></thead>
            <tbody>
                @foreach ($bonifici as $bonifico)
                    <tr>
                        @if ($aperta)<td>@if ($bonifico->esito === \App\Models\Bonifico::ESITO_IN_CORSO)<input type="checkbox" class="form-check-input" name="respinti[]" value="{{ $bonifico->id }}" id="b-{{ $bonifico->id }}">@endif</td>@endif
                        <td><label for="b-{{ $bonifico->id }}">{{ $bonifico->beneficiario ?? 'Dati cancellati' }}</label>
                            <div class="small text-muted">@if ($bonifico->documento instanceof \App\Models\RimborsoSpese)<a href="{{ route('rimborsi.show', $bonifico->documento) }}">{{ $bonifico->causale }}</a>@else{{ $bonifico->causale }}@endif</div></td>
                        <td class="small text-break">@if ($bonifico->iban)@can('update', $distinta){{ $bonifico->iban }}@else{{ \App\Rules\Iban::mascherato($bonifico->iban) }}@endcan @endif</td>
                        <td class="text-end text-nowrap">{{ $euro($bonifico->importo) }}</td>
                        <td>{{ \App\Models\Bonifico::ESITI[$bonifico->esito] ?? $bonifico->esito }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if ($aperta && $daFare->isNotEmpty())
        @can('update', $distinta)
            <p class="small text-muted">Quando la banca ha eseguito i bonifici, segna quelli respinti e registra gli altri: vanno anche in prima nota. Se importi l'estratto conto, puoi farlo da lì.</p>
            <div class="row g-2 align-items-end">
                <div class="col-auto"><label class="form-label" for="data">Eseguiti il</label><input type="date" class="form-control" id="data" name="data" required min="{{ $distinta->nataIl() }}" max="{{ $oggi->toDateString() }}" value="{{ old('data', $distinta->esecuzione_il->min($oggi)->toDateString()) }}"></div>
                <div class="col-auto"><button type="submit" class="btn btn-success">Registra i bonifici</button></div>
            </div>
        @endcan
    @endif
</form>
@if ($aperta && ! $iniziata)
    @can('delete', $distinta)
        <form method="POST" action="{{ route('bonifici.destroy', $distinta) }}" class="mt-3" data-conferma="Eliminare la distinta? Se hai già caricato il file in banca, annullalo anche lì.">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Elimina distinta</button></form>
    @endcan
@endif
@endsection
