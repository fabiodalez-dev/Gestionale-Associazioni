@extends('area-soci.layouts.app')

@section('title', 'I miei corsi - Area Riservata')

@php $numero = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, ',', '.'), '0'), ','); @endphp

@section('content')
    <div class="pt-3 pb-2 mb-3 border-bottom">
        <h1 class="h2"><i class="bi bi-calendar2-week me-2"></i>I miei corsi</h1>
        <p class="text-muted mb-0">Le tue lezioni, l'appello e le tue ore. L'appello si può fare fino a {{ $giorniAppello }} giorni dopo.</p>
    </div>

    @foreach (['oggi' => 'Oggi', 'prossime' => 'Prossime lezioni', 'passate' => 'Ultimi giorni'] as $chiave => $titolo)
        <h2 class="h5 mt-4">{{ $titolo }}</h2>
        @if ($lezioni->has($chiave))
            <div class="list-group">
                @foreach ($chiave === 'passate' ? $lezioni[$chiave]->reverse() : $lezioni[$chiave] as $lezione)
                    <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center gap-2" href="{{ route('area-soci.lezioni.show', $lezione) }}">
                        <span>
                            <span class="fw-semibold">{{ $lezione->corso->nome ?? $lezione->titolo }}</span> @include('eventi._badge-cambio', ['evento' => $lezione])
                            <span class="d-block small text-muted">{{ $lezione->data_evento->translatedFormat('D d/m, H:i') }}{{ $lezione->data_fine ? '–'.$lezione->data_fine->format('H:i') : '' }}{{ $lezione->luogo ? ' · '.$lezione->luogo : '' }}</span>
                        </span>
                        <i class="bi bi-chevron-right" aria-hidden="true"></i>
                    </a>
                @endforeach
            </div>
        @else
            <p class="text-muted">Nessuna lezione.</p>
        @endif
    @endforeach

    <h2 class="h5 mt-4">Le mie ore <span class="text-muted fw-normal">({{ $numero($da_liquidare) }} da liquidare)</span></h2>
    <p class="text-muted small">Le lezioni svolte le registra la segreteria. Qui segnali le ore fuori calendario: sostituzioni, riunioni, gare.</p>
    <form method="POST" action="{{ route('area-soci.ore.store') }}" class="card mb-3">
        @csrf
        <div class="card-body row g-2">
            <div class="col-6 col-md-3"><label class="form-label" for="ore-data">Data</label><input type="date" class="form-control @error('data') is-invalid @enderror" id="ore-data" name="data" required max="{{ \App\Support\OraItaliana::oggi()->toDateString() }}" value="{{ old('data') }}">@error('data')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
            <div class="col-6 col-md-2"><label class="form-label" for="ore-ore">Ore</label><input type="number" class="form-control @error('ore') is-invalid @enderror" id="ore-ore" name="ore" min="0.25" max="24" step="0.25" required value="{{ old('ore') }}">@error('ore')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
            <div class="col-md-3">
                <label class="form-label" for="ore-corso">Corso</label>
                <select class="form-select" id="ore-corso" name="corso_id">
                    <option value="">Nessuno</option>
                    @foreach ($corsi as $corso)
                        <option value="{{ $corso->id }}" @selected(old('corso_id') === $corso->id)>{{ $corso->nome }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4"><label class="form-label" for="ore-note">Attività</label><input type="text" class="form-control @error('note') is-invalid @enderror" id="ore-note" name="note" maxlength="500" required value="{{ old('note') }}">@error('note')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
            <div class="col-12"><button type="submit" class="btn btn-primary">Invia alla segreteria</button></div>
        </div>
    </form>
    @if ($proposte->isNotEmpty() || $ore->isNotEmpty())
        <ul class="list-group">
            @foreach ($proposte as $proposta)
                <li class="list-group-item d-flex justify-content-between gap-2">
                    <span>{{ $proposta->data->format('d/m/Y') }} · {{ $proposta->corso->nome ?? 'Senza corso' }}<span class="d-block small text-muted">{{ $proposta->note }}{{ $proposta->motivo ? ' · '.$proposta->motivo : '' }}</span></span>
                    <span class="text-end text-nowrap">{{ $numero($proposta->ore) }} h<span class="d-block small text-muted">{{ $proposta->stato === \App\Models\PropostaOre::STATO_RIFIUTATA ? 'Rifiutate' : 'In attesa' }}</span></span>
                </li>
            @endforeach
            @foreach ($ore as $ora)
                <li class="list-group-item d-flex justify-content-between gap-2">
                    <span>{{ $ora->data->format('d/m/Y') }} · {{ $ora->corso->nome ?? 'Senza corso' }}</span>
                    <span class="text-end text-nowrap">{{ $numero($ora->ore) }} h<span class="d-block small text-muted">{{ $ora->compenso_id ? 'Liquidate' : 'Da liquidare' }}</span></span>
                </li>
            @endforeach
        </ul>
    @endif
@endsection
