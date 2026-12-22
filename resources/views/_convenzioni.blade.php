    <div class="row g-3 mb-4">
        @foreach ($convenzioni as $c)
            <div class="col-md-6"><div class="card h-100"><div class="card-body">
                <h2 class="h5">{{ $c->nome }}</h2>
                <p class="fw-semibold mb-1">{{ $c->vantaggio }}</p>
                @if ($c->descrizione)<p style="white-space: pre-line">{{ $c->descrizione }}</p>@endif
                <p class="small text-muted mb-0">{{ implode(', ', array_filter([$c->indirizzo, $c->contatto])) }}@if ($c->al) {{ __('Fino al :data.', ['data' => $c->al->format('d/m/Y')]) }}@endif @if ($c->sito)<a href="{{ $c->sito }}" target="_blank" rel="noopener noreferrer">{{ __('Sito') }}</a>@endif</p>
            </div></div></div>
        @endforeach
    </div>
