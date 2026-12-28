{{--
    Breadcrumb del mini-sito: nav Bootstrap + JSON-LD BreadcrumbList.
    $voci: lista di ['nome' => string, 'url' => string]; l'ultima voce è la
    pagina corrente (mostrata senza link, con aria-current).
--}}
@php
    /** @var list<array{nome: string, url: string}> $voci */
    $breadcrumbJsonLd = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => collect($voci)->values()->map(fn (array $voce, int $i) => [
            '@type' => 'ListItem',
            'position' => $i + 1,
            'name' => (string) $voce['nome'],
            'item' => url((string) $voce['url']),
        ])->all(),
    ];
@endphp
@if (\App\Support\PaginaIncorporata::origine(request()) === null)
<nav aria-label="{{ __('breadcrumb') }}" class="mb-3">
    <ol class="breadcrumb small">
        @foreach ($voci as $voce)
            @if ($loop->last)
                <li class="breadcrumb-item active" aria-current="page">{{ $voce['nome'] }}</li>
            @else
                <li class="breadcrumb-item"><a href="{{ $voce['url'] }}">{{ $voce['nome'] }}</a></li>
            @endif
        @endforeach
    </ol>
</nav>
@endif
<script type="application/ld+json" @cspNonce>{!! json_encode($breadcrumbJsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
