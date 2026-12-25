@extends('layouts.app')

@section('title', 'Rimborsi degli eventi')

@php use App\Models\RimborsoPrenotazione; @endphp

@section('content')
<div class="pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-calendar-x me-2"></i>Rimborsi degli eventi</h1>
    <p class="text-muted mb-0">Quanto resta da restituire a chi aveva pagato un evento annullato, o ha rinunciato alla nuova data. Il denaro lo restituisci tu; qui segni che è stato fatto e il gestionale scrive l'uscita in prima nota.</p>
</div>

<ul class="nav nav-tabs mb-3">
    @foreach (RimborsoPrenotazione::STATI as $codice => $nome)
        <li class="nav-item"><a class="nav-link {{ $stato === $codice ? 'active' : '' }}" @if ($stato === $codice) aria-current="page" @endif href="{{ route('rimborsi-eventi.index', ['stato' => $codice]) }}">{{ $nome }} ({{ (int) ($conteggi[$codice]->numero ?? 0) }})</a></li>
    @endforeach
</ul>

@if ($rimborsi->isNotEmpty())
    <p>Totale: <strong>€ {{ number_format((float) ($conteggi[$stato]->totale ?? 0), 2, ',', '.') }}</strong></p>
@endif

@forelse ($rimborsi as $rimborso)
    @php
        $prenotazione = $rimborso->prenotazione;
        $versamento = $rimborso->versamento();
        $persona = $prenotazione?->account;
        $gateway = $versamento?->gateway;
    @endphp
    <article class="card mb-3" data-rimborso="{{ $prenotazione?->codice }}">
        <div class="card-body">
            <div class="d-flex justify-content-between flex-wrap gap-2">
                <div>
                    <h2 class="h6 mb-1">{{ $persona && ! $persona->trashed() ? trim($persona->nome.' '.$persona->cognome) : 'Account eliminato' }} &middot; {{ $prenotazione?->codice }}</h2>
                    @if ($prenotazione?->socioTutelato)<div>Per {{ $prenotazione->socioTutelato->nome_completo }}</div>@endif
                    <div class="text-muted">{{ $rimborso->evento?->titolo }}{{ $rimborso->evento ? ', '.$rimborso->evento->data_evento->format('d/m/Y') : '' }}</div>
                    <div class="text-muted">{{ $rimborso->motivo }}{{ $rimborso->pagamento ? ' · '.$rimborso->pagamento->tipo : '' }}</div>
                    <div class="text-muted">Pagato {{ $rimborso->pagatoIl() ? 'il '.$rimborso->pagatoIl()->format('d/m/Y') : '' }}{{ $gateway ? ' con '.(RimborsoPrenotazione::METODI[$gateway] ?? ucfirst($gateway)) : '' }}@if ($versamento?->gateway_transaction_id && $gateway !== 'offline')<span class="text-break"> ({{ $versamento->gateway_transaction_id }})</span>@endif</div>
                    @if ($rimborso->stato === RimborsoPrenotazione::FATTO)
                        <div>Restituito il {{ $rimborso->rimborsato_il?->format('d/m/Y') }} con {{ RimborsoPrenotazione::METODI[$rimborso->metodo] ?? $rimborso->metodo }}</div>
                    @endif
                    @if (filled($rimborso->nota))<div>{{ $rimborso->nota }}</div>@endif
                    @if ($rimborso->chiuso_at)<div class="text-muted">Chiuso da {{ $rimborso->chiusoDa?->nome_completo ?? 'utente eliminato' }} il {{ $rimborso->chiuso_at->format('d/m/Y H:i') }}</div>@endif
                </div>
                <div class="fs-5 fw-semibold text-nowrap">€ {{ number_format((float) $rimborso->importo, 2, ',', '.') }}</div>
            </div>

            @if ($rimborso->stato !== RimborsoPrenotazione::FATTO)
                @can('update', $rimborso)
                    <details class="mt-3">
                        <summary class="btn btn-outline-success">Segna come fatto</summary>
                        <form method="POST" action="{{ route('rimborsi-eventi.fatto', $rimborso) }}" class="row g-2 mt-1" data-conferma="Confermi di aver già restituito € {{ number_format((float) $rimborso->importo, 2, ',', '.') }}? Si scrive l'uscita in prima nota.">
                            @csrf
                            <div class="col-sm-4"><label class="form-label" for="data-{{ $rimborso->id }}">Data *</label><input type="date" class="form-control" id="data-{{ $rimborso->id }}" name="rimborsato_il" required value="{{ today()->toDateString() }}" max="{{ today()->toDateString() }}"></div>
                            <div class="col-sm-4"><label class="form-label" for="metodo-{{ $rimborso->id }}">Come *</label><select class="form-select" id="metodo-{{ $rimborso->id }}" name="metodo" required>@foreach (RimborsoPrenotazione::METODI as $codice => $nome)<option value="{{ $codice }}" @selected($gateway === $codice)>{{ $nome }}</option>@endforeach</select></div>
                            <div class="col-sm-4"><label class="form-label" for="nota-{{ $rimborso->id }}">Nota</label><input type="text" class="form-control" id="nota-{{ $rimborso->id }}" name="nota" maxlength="255"></div>
                            <div class="col-12"><button type="submit" class="btn btn-success">Registra il rimborso</button></div>
                        </form>
                    </details>
                    @if ($rimborso->stato === RimborsoPrenotazione::DA_FARE)
                        <details class="mt-2">
                            <summary class="btn btn-outline-secondary">Non è dovuto</summary>
                            <form method="POST" action="{{ route('rimborsi-eventi.non-dovuto', $rimborso) }}" class="mt-2">
                                @csrf
                                <label class="form-label" for="perche-{{ $rimborso->id }}">Perché *</label>
                                <input type="text" class="form-control mb-2" id="perche-{{ $rimborso->id }}" name="nota" maxlength="255" required placeholder="Per esempio: ha scelto di lasciarlo come donazione">
                                <button type="submit" class="btn btn-secondary">Chiudi senza rimborso</button>
                            </form>
                        </details>
                    @endif
                @endcan
            @endif
        </div>
    </article>
@empty
    <p class="text-muted text-center py-5">{{ $stato === RimborsoPrenotazione::DA_FARE ? 'Nessun rimborso da fare.' : 'Nessun rimborso in questo elenco.' }}</p>
@endforelse

{{ $rimborsi->links() }}
@endsection
