{{-- Date dei movimenti ricorrenti arrivate e non ancora registrate --}}
<div class="card mb-3" data-da-registrare>
    <div class="card-header d-flex justify-content-between align-items-center gap-2">
        <h2 class="h6 mb-0"><i class="bi bi-calendar2-range me-1"></i>Da registrare</h2>
        <a href="{{ route('movimenti-ricorrenti.index') }}" class="small">Movimenti ricorrenti</a>
    </div>
    @if ($errors->proposta->any())
        <div class="alert alert-danger m-3 mb-0">{{ $errors->proposta->first() }}</div>
    @endif
    <ul class="list-group list-group-flush">
        @foreach ($proposte as $proposta)
            @php($voce = $proposta->ricorrente)
            @php($simile = $voce->automatico ? app(\App\Services\Economia\MovimentiRicorrenti::class)->simile($proposta) : null)
            <li class="list-group-item">
                <form method="POST" action="{{ route('prima-nota.proposte.registra', $proposta) }}" class="row g-2 align-items-end">
                    @csrf
                    <div class="col-12 col-lg">
                        <div class="fw-semibold text-break">{{ $voce->descrizione }}</div>
                        <div class="small text-muted">{{ ucfirst($voce->tipo) }} del {{ $proposta->data->format('d/m/Y') }}{{ $voce->categoria ? ', '.$voce->categoria->nome : '' }}</div>
                        @if ($simile)<div class="small text-body">Non registrata da sola: c'è già un movimento uguale del {{ $simile->data->format('d/m/Y') }}. Se è questo, premi «Salta».</div>@endif
                    </div>
                    @can('registra', $voce)
                        <div class="col-6 col-lg-2">
                            <label class="form-label small mb-0" for="data-{{ $proposta->id }}">Data</label>
                            <input type="date" class="form-control" id="data-{{ $proposta->id }}" name="data" value="{{ $proposta->data->toDateString() }}" required>
                        </div>
                        <div class="col-6 col-lg-2">
                            <label class="form-label small mb-0" for="importo-{{ $proposta->id }}">Importo (&euro;)</label>
                            <input type="number" step="0.01" min="0.01" class="form-control" id="importo-{{ $proposta->id }}" name="importo" value="{{ $voce->importo }}" required>
                        </div>
                        <div class="col-auto"><button type="submit" class="btn btn-primary">Registra</button></div>
                        <div class="col-auto"><button type="submit" class="btn btn-outline-secondary" formaction="{{ route('prima-nota.proposte.salta', $proposta) }}" formnovalidate data-conferma="Saltare questa data senza registrare niente?">Salta</button></div>
                    @else
                        <div class="col-auto fw-semibold">&euro; {{ number_format((float) $voce->importo, 2, ',', '.') }}</div>
                    @endcan
                </form>
            </li>
        @endforeach
    </ul>
</div>
