@extends('layouts.app')

@section('title', 'Invii programmati — '.session('associazione_nome'))

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-calendar-check me-2"></i>Invii programmati</h1>
    <div class="d-flex flex-wrap gap-2">
        @can('viewAny', \App\Models\EmailQueue::class)
            <a href="{{ route('comunicazioni.index') }}" class="btn btn-outline-secondary"><i class="bi bi-send me-1"></i>Nuova comunicazione</a>
        @endcan
        @can('viewAny', \App\Models\NewsletterInviata::class)
            <a href="{{ route('newsletter.index') }}" class="btn btn-outline-secondary"><i class="bi bi-envelope-paper me-1"></i>Nuova newsletter</a>
        @endcan
    </div>
</div>

<p class="text-muted">Alla data scelta il gestionale calcola i destinatari e mette le email in coda. Gli orari sono italiani.</p>

@forelse ($programmate as $programmata)
    @php
        [$etichetta, $colore] = [
            'programmata' => ['Programmata', 'text-bg-primary'],
            'accodata' => ['Messa in coda', 'text-bg-success'],
            'non_inviata' => ['Non inviata', 'text-bg-danger'],
            'annullata' => ['Annullata', 'text-bg-secondary'],
        ][$programmata->stato];
        $ora = fn ($data) => $data->copy()->timezone(\App\Models\ComunicazioneProgrammata::FUSO);
    @endphp
    <div class="card mb-3">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div style="min-width: 0;">
                    <span class="badge {{ $colore }}">{{ $etichetta }}</span>
                    @if ($programmata->isNewsletter())<span class="badge text-bg-light border">Newsletter</span>@endif
                    <h2 class="h6 mt-2 mb-1 text-break">{{ $programmata->oggetto }}</h2>
                    <div>A partire dalle <strong>{{ $ora($programmata->invia_dal)->format('H:i') }}</strong> del <strong>{{ $ora($programmata->invia_dal)->format('d/m/Y') }}</strong></div>
                    <div class="text-muted small">
                        {{ $programmata->destinazione() ?? 'Destinatari non più esistenti' }}@if ($programmata->sedi_ids !== null), solo le sedi di chi l'ha programmata @endif
                        · programmata da {{ $programmata->autore->nome_completo ?? 'un utente eliminato' }} il {{ $ora($programmata->created_at)->format('d/m/Y H:i') }}
                    </div>
                    @if ($programmata->accodata_il)
                        <div class="text-muted small">{{ $programmata->destinatari }} email messe in coda il {{ $ora($programmata->accodata_il)->format('d/m/Y H:i') }}</div>
                    @endif
                    @if ($programmata->motivo)
                        <div class="text-danger mt-1">{{ $programmata->motivo }}</div>
                    @endif
                </div>
                @if ($programmata->isAperta())
                    @can('update', $programmata)
                        <div class="d-flex flex-wrap gap-2">
                            <a href="{{ route('programmate.edit', $programmata) }}" class="btn btn-outline-primary"><i class="bi bi-pencil me-1"></i>Modifica</a>
                            <form method="POST" action="{{ route('programmate.invia', $programmata) }}" data-conferma="Inviare subito, senza aspettare l'ora scelta?">
                                @csrf
                                <button type="submit" class="btn btn-outline-success"><i class="bi bi-send me-1"></i>Invia subito</button>
                            </form>
                            <form method="POST" action="{{ route('programmate.annulla', $programmata) }}" data-conferma="Annullare questo invio?">
                                @csrf
                                <button type="submit" class="btn btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Annulla</button>
                            </form>
                        </div>
                    @endcan
                @endif
            </div>
        </div>
    </div>
@empty
    <div class="card"><div class="card-body text-center text-muted py-5">Nessun invio programmato. Scegli data e ora quando scrivi una comunicazione o una newsletter.</div></div>
@endforelse

{{ $programmate->links() }}
@endsection
