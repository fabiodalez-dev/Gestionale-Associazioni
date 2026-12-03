@extends('pubblico.layouts.app')

@section('title', 'Trasparenza — '.$associazione->nome)

@section('content')
    @include('pubblico._breadcrumb', ['voci' => [
        ['nome' => 'Home', 'url' => route('pubblico.home.show', $associazione->slug)],
        ['nome' => 'Trasparenza', 'url' => route('pubblico.trasparenza', $associazione->slug)],
    ]])

    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0"><i class="bi bi-journal-check me-2"></i>Trasparenza</h1>
        <a href="{{ route('pubblico.home.show', $associazione->slug) }}" class="small">Torna alla home</a>
    </div>

    @if ($gruppi->isNotEmpty())
        <p class="small text-muted mb-4">
            Elenco scaricabile:
            <a href="{{ route('pubblico.trasparenza.esporta', [$associazione->slug, 'csv']) }}">CSV</a> ·
            <a href="{{ route('pubblico.trasparenza.esporta', [$associazione->slug, 'json']) }}">JSON</a>
        </p>
    @endif

    @if ($gruppi->isEmpty())
        <div class="text-center text-muted py-5">
            <i class="bi bi-journal-check display-5 d-block mb-2"></i>
            Nessun documento pubblicato al momento.
        </div>
    @else
        @foreach ($gruppi as $categoria => $righe)
            <section class="mb-4">
                <h2 class="h5 mb-3 text-capitalize">
                    <i class="bi bi-folder2-open me-2"></i>{{ $categoria === 'bilancio' ? 'Bilanci' : ucfirst($categoria) }}
                </h2>
                <div class="card">
                    <ul class="list-group list-group-flush">
                        @foreach ($righe as $riga)
                            <li class="list-group-item d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div>
                                    <strong>{{ $riga['titolo'] }}</strong>
                                    @if ($riga['descrizione'] !== '')
                                        <div class="small text-muted">{{ $riga['descrizione'] }}</div>
                                    @endif
                                    <div class="small text-muted">
                                        @if ($riga['dimensione_kb'])
                                            {{ number_format($riga['dimensione_kb'], 0, ',', '.') }} KB ·
                                        @endif
                                        {{ $riga['pubblicato_il'] ? \Illuminate\Support\Carbon::parse($riga['pubblicato_il'])->format('d/m/Y') : '' }}
                                    </div>
                                </div>
                                <a href="{{ $riga['url'] }}" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-download me-1"></i>Scarica
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>
        @endforeach
    @endif
@endsection
