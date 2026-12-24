@extends('area-soci.layouts.app')

@section('title', 'Estratto conto - '.$socio->nome_completo)

@php
    use App\Models\EstrattoContoRiga;
    use App\Models\Prenotazione;
    use App\Models\Quota;
    use Illuminate\Support\Facades\Route;

    $euro = fn (float $v) => '€ '.number_format($v, 2, ',', '.');
    $tipoQuota = (new Quota)->getMorphClass();
    $tipoPrenotazione = (new Prenotazione)->getMorphClass();
    $progressivo = 0.0;
@endphp

@section('content')
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2 mb-0">Estratto conto</h1>
        <a href="{{ route('area-soci.estratto-conto.export') }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-download me-1"></i>Scarica CSV</a>
    </div>

    <div class="card mb-4">
        <div class="card-body">
            <div class="text-muted small">Saldo</div>
            <div class="h3 mb-0 {{ $saldo > 0 ? 'text-danger' : ($saldo < 0 ? 'text-success' : '') }}" data-saldo="{{ number_format($saldo, 2, '.', '') }}">
                {{ $euro(abs($saldo)) }}
                <span class="h6 fw-normal text-muted">{{ $saldo > 0 ? 'da pagare' : ($saldo < 0 ? 'a credito' : 'in pari') }}</span>
            </div>
            <p class="small text-muted mb-0 mt-2">Quote e prenotazioni a pagamento degli eventi, in ordine di data. Una correzione compare come storno: le righe non vengono mai cancellate.</p>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><i class="bi bi-journal-text me-2"></i>Movimenti</div>
        <div class="card-body p-0">
            @if ($righe->isEmpty())
                <p class="text-muted m-3">Nessun movimento registrato.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr><th>Data</th><th>Descrizione</th><th class="text-end">Addebito</th><th class="text-end">Pagamento</th><th class="text-end">Saldo</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($righe as $riga)
                                @php
                                    $importo = (float) $riga->importo;
                                    $progressivo += $importo;
                                    $pagamentoValido = $riga->tipo === EstrattoContoRiga::TIPO_PAGAMENTO && ! $riga->storno;
                                @endphp
                                <tr class="{{ $riga->storno || $riga->isStorno() ? 'text-muted' : '' }}">
                                    <td>{{ $riga->data?->format('d/m/Y') }}</td>
                                    <td>
                                        {{ $riga->descrizione }}
                                        @if ($riga->storno)<span class="badge bg-secondary ms-1">stornata</span>@endif
                                        @if ($pagamentoValido && $riga->origine_type === $tipoQuota && Route::has('area-soci.quote.ricevuta'))
                                            <a href="{{ route('area-soci.quote.ricevuta', $riga->origine_id) }}" class="small ms-1"><i class="bi bi-file-earmark-pdf"></i> Ricevuta</a>
                                        @elseif ($pagamentoValido && $riga->origine_type === $tipoPrenotazione && Route::has('area-soci.prenotazioni.ricevuta'))
                                            <a href="{{ route('area-soci.prenotazioni.ricevuta', $riga->origine_id) }}" class="small ms-1"><i class="bi bi-file-earmark-pdf"></i> Ricevuta</a>
                                        @elseif ($pagamentoValido && $riga->origine_type === (new \App\Models\PagamentoPrenotazione)->getMorphClass() && ($parte = \App\Models\PagamentoPrenotazione::query()->find($riga->origine_id)))
                                            <a href="{{ route('area-soci.prenotazioni.ricevuta', [$parte->prenotazione_id, 'pagamento' => $parte->id]) }}" class="small ms-1"><i class="bi bi-file-earmark-pdf"></i> Ricevuta</a>
                                        @endif
                                    </td>
                                    <td class="text-end">{{ $importo > 0 ? $euro($importo) : '' }}</td>
                                    <td class="text-end">{{ $importo < 0 ? $euro(-$importo) : '' }}</td>
                                    <td class="text-end">{{ $euro($progressivo) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endsection
