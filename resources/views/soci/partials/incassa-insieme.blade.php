{{--
    Allo sportello: più quote del socio e del suo nucleo con un incasso solo.
    Richiede $quoteInsieme (SocioController::datiQuote).
--}}
@can('registraPagamento', new \App\Models\Quota)
    @if ($quoteInsieme->count() > 1)
        <details class="card mt-3" data-incassa-insieme @if (old('_form') === 'incassa_insieme') open @endif>
            <summary class="card-header">Incassa più quote insieme</summary>
            <form method="POST" action="{{ route('soci.quote.incassa', $socio) }}" class="card-body" data-scelta-quote data-conferma="Registrare il pagamento di tutte le quote scelte?">
                @csrf
                <input type="hidden" name="_form" value="incassa_insieme">
                @foreach ($quoteInsieme as $q)
                    <label class="d-flex align-items-center gap-3 py-2 border-bottom" for="insieme-{{ $q->id }}">
                        <input type="checkbox" class="form-check-input m-0 flex-shrink-0" id="insieme-{{ $q->id }}" name="quote[]" value="{{ $q->id }}" data-importo="{{ (int) round((float) $q->importo * 100) }}" @checked(in_array($q->id, (array) old('quote', []), true))>
                        <span class="flex-grow-1">{{ $q->socio?->nome_completo }}<span class="d-block small text-muted">{{ $q->tipo }} {{ $q->annoScritto() }}, scade il {{ $q->data_scadenza?->format('d/m/Y') ?? '—' }}</span></span>
                        <strong class="text-nowrap">€ {{ number_format((float) $q->importo, 2, ',', '.') }}</strong>
                    </label>
                @endforeach
                <div class="row g-3 mt-1 align-items-end">
                    <div class="col-sm-4">
                        <label class="form-label" for="insiemeMetodo">Metodo</label>
                        <select class="form-select" id="insiemeMetodo" name="payment_method" required>
                            @foreach (\App\Http\Requests\Quote\RegistraPagamentoRequest::METODI_OFFLINE as $metodo)
                                <option value="{{ $metodo }}" @selected(old('payment_method') === $metodo)>{{ ucfirst($metodo) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label" for="insiemeData">Data</label>
                        <input type="date" class="form-control" id="insiemeData" name="payment_date" value="{{ old('payment_date', \App\Support\OraItaliana::oggi()->toDateString()) }}" required>
                    </div>
                    @if ($asdAttiva)
                        <div class="col-sm-6">
                            <label class="form-label" for="insiemePagante">Pagato da (per le ricevute)</label>
                            <input type="text" class="form-control" id="insiemePagante" name="pagante_nome" maxlength="200" value="{{ old('pagante_nome') }}" autocomplete="off">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="insiemeCf">Codice fiscale</label>
                            <input type="text" class="form-control text-uppercase" id="insiemeCf" name="pagante_codice_fiscale" maxlength="16" value="{{ old('pagante_codice_fiscale') }}" autocomplete="off">
                        </div>
                    @endif
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mt-3">
                    <div>Totale: <strong>€ <span data-totale>0,00</span></strong></div>
                    <button type="submit" class="btn btn-primary" data-paga>Registra il pagamento</button>
                </div>
                <p class="small text-muted mb-0 mt-2">Ogni quota avrà la sua ricevuta e il suo movimento. Se una non si può registrare, non se ne registra nessuna.</p>
            </form>
        </details>
        @include('quote.partials.totale-scelte')
    @endif
@endcan
