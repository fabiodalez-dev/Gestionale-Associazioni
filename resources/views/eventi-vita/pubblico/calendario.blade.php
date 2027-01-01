@extends('pubblico.layouts.app')

@section('title', __('Calendario eventi — ').$associazione->nome)

{{-- Canonical: il mese corrente senza parametro, gli altri con ?mese=AAAA-MM --}}
@section('canonical', $mese->format('Y-m') === \App\Support\OraItaliana::oggi()->format('Y-m') ? route('pubblico.calendario', $associazione->slug) : route('pubblico.calendario', ['associazione' => $associazione->slug, 'mese' => $mese->format('Y-m')]))

@push('head')
    <link rel="alternate" type="text/calendar" title="{{ __('Calendario eventi — ').$associazione->nome }}" href="{{ route('pubblico.calendario.ics', $associazione->slug) }}">
@endpush

@section('content')
    @php
        $feed = route('pubblico.calendario.ics', $associazione->slug);
        $nomiMesi = ['', __('Gennaio'), __('Febbraio'), __('Marzo'), __('Aprile'), __('Maggio'), __('Giugno'), __('Luglio'), __('Agosto'), __('Settembre'), __('Ottobre'), __('Novembre'), __('Dicembre')];
        $oggi = \App\Support\OraItaliana::oggi()->format('Y-m-d');
    @endphp

    @include('pubblico._breadcrumb', ['voci' => [
        ['nome' => __('Home'), 'url' => route('pubblico.home.show', $associazione->slug)],
        ['nome' => __('Eventi'), 'url' => route('pubblico.eventi.index', $associazione->slug)],
        ['nome' => __('Calendario'), 'url' => route('pubblico.calendario', $associazione->slug)],
    ]])

    <div class="d-flex justify-content-between flex-wrap align-items-center mb-3 gap-2">
        <h1 class="h3 mb-0"><i class="bi bi-calendar3 me-2"></i>{{ $nomiMesi[(int) $mese->format('n')] }} {{ $mese->format('Y') }}</h1>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ preg_replace('#^https?://#', 'webcal://', $feed) }}" class="btn btn-primary btn-sm">
                <i class="bi bi-calendar-plus me-1"></i>{{ __('Iscriviti al calendario') }}
            </a>
            <input type="hidden" id="indirizzo-calendario" value="{{ $feed }}">
            <button type="button" class="btn btn-outline-primary btn-sm" data-copia-da="indirizzo-calendario" data-copia-feedback="{{ __('Copiato') }}" data-copia-ripristina="2000">{{ __('Copia indirizzo') }}</button>
            <a href="{{ $feed }}" class="btn btn-outline-primary btn-sm" download="calendario.ics">{{ __('Scarica (.ics)') }}</a>
        </div>
    </div>

    <div class="d-flex justify-content-between align-items-center mb-3">
        <a href="{{ route('pubblico.calendario', ['associazione' => $associazione->slug, 'mese' => $mesePrecedente]) }}"
           class="btn btn-outline-secondary btn-sm"><i class="bi bi-chevron-left"></i> {{ __('Precedente') }}</a>
        <a href="{{ route('pubblico.calendario', $associazione->slug) }}" class="btn btn-outline-primary btn-sm">{{ __('Oggi') }}</a>
        <a href="{{ route('pubblico.calendario', ['associazione' => $associazione->slug, 'mese' => $meseSuccessivo]) }}"
           class="btn btn-outline-secondary btn-sm">{{ __('Successivo') }} <i class="bi bi-chevron-right"></i></a>
    </div>

    <div class="card shadow-sm" style="border-radius: var(--ds-radius-lg); overflow: hidden;">
        <div class="table-responsive">
            <table class="table table-bordered align-top mb-0" data-no-schede style="table-layout: fixed; min-width: 700px;">
                <thead class="table-light">
                    <tr>
                        @foreach ([__('Lun'), __('Mar'), __('Mer'), __('Gio'), __('Ven'), __('Sab'), __('Dom')] as $giorno)
                            <th class="text-center small">{{ $giorno }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($settimane as $settimana)
                        <tr>
                            @foreach ($settimana as $giorno)
                                @php
                                    $chiave = $giorno->format('Y-m-d');
                                    $delMese = $giorno->month === $mese->month;
                                    $eventiGiorno = $eventiPerGiorno->get($chiave, collect());
                                @endphp
                                <td class="{{ $delMese ? '' : 'bg-body-tertiary text-muted' }}" style="height: 96px;">
                                    <div class="small fw-semibold mb-1 {{ $chiave === $oggi ? 'text-primary' : '' }}">{{ $giorno->day }}</div>
                                    @foreach ($eventiGiorno as $evento)
                                        <a href="{{ route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $evento->id]) }}"
                                           class="d-block text-decoration-none text-truncate small mb-1 px-1 rounded {{ $evento->isAnnullato() ? 'bg-danger-subtle' : 'bg-success-subtle' }}"
                                           title="{{ $evento->titolo }} — {{ $evento->data_evento->format('H:i') }}">
                                            {{ $evento->data_evento->format('H:i') }}
                                            @if ($evento->solo_soci)
                                                <i class="bi bi-person-badge" title="{{ __('Riservato ai soci') }}"></i>
                                            @endif
                                            {{ $evento->isAnnullato() ? __('Annullato').':' : '' }} {{ $evento->titolo }}
                                        </a>
                                    @endforeach
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <p class="text-muted small mt-2 mb-0">
        <i class="bi bi-person-badge me-1"></i>{{ __('= evento riservato ai soci.') }} {{ __('Il feed') }} <a href="{{ $feed }}">calendario.ics</a> {{ __('si aggiorna automaticamente nel tuo calendario.') }} {{ __('Gli eventi riservati ai soci non ci sono: si vedono in questa pagina.') }}
    </p>
@endsection
