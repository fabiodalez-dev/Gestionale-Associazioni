{{--
    Colore dell'associazione (ModuliSettings) per le pagine pubbliche: variabili CSS --brand* e --ds-accent*.
    Con il colore di partenza i toni --ds-accent* restano quelli di design-system.css.
--}}
@php
    $moduliStile = $associazione->moduli();
    $diPartenza = $moduliStile->coloreDiPartenza();
@endphp
<meta name="theme-color" content="{{ $moduliStile->colore_primario }}">
<style>
    :root {
        --brand: {{ $diPartenza ? '#0B7C72' : $moduliStile->colore_primario }};
        --brand-testo: {{ $moduliStile->coloreTesto() }};
        --brand-hover: color-mix(in srgb, var(--brand) 85%, {{ $moduliStile->coloreTesto() === '#FFFFFF' ? '#000' : '#fff' }});
        --brand-tenue: color-mix(in srgb, {{ $moduliStile->colore_primario }} 12%, #fff);
        --bs-primary: {{ $moduliStile->colore_primario }};
        --bs-primary-rgb: {{ $moduliStile->coloreRgb() }};
@unless ($diPartenza)
        --ds-accent: {{ $moduliStile->colore_primario }};
        --ds-accent-fondo: {{ $moduliStile->colore_primario }};
        --ds-accent-fondo-hover: var(--brand-hover);
        --ds-accent-su: {{ $moduliStile->coloreTesto() }};
        --ds-accent-hover: color-mix(in srgb, {{ $moduliStile->coloreLeggibile() }} 85%, #000);
        --ds-accent-subtle: color-mix(in srgb, {{ $moduliStile->colore_primario }} 12%, #fff);
        --ds-accent-softer: color-mix(in srgb, {{ $moduliStile->colore_primario }} 6%, #fff);
        --ds-accent-mid: color-mix(in srgb, {{ $moduliStile->colore_primario }} 40%, #fff);
        --ds-accent-ink: {{ $moduliStile->coloreLeggibile() }};
        --ds-accent-rgb: {{ $moduliStile->coloreRgb() }};
        --ds-accent-ring: rgba({{ $moduliStile->coloreRgb() }}, 0.2);
        --ds-shadow-accent: 0 2px 6px rgba({{ $moduliStile->coloreRgb() }}, 0.32);
@endunless
    }
@unless ($diPartenza)
    [data-bs-theme="dark"] {
        --ds-accent: {{ $moduliStile->coloreLeggibile(scuro: true) }};
        --ds-accent-hover: color-mix(in srgb, {{ $moduliStile->coloreLeggibile(scuro: true) }} 80%, #fff);
        --ds-accent-ink: {{ $moduliStile->coloreLeggibile(scuro: true) }};
        --ds-accent-subtle: rgba({{ $moduliStile->coloreRgb() }}, 0.16);
        --ds-accent-softer: rgba({{ $moduliStile->coloreRgb() }}, 0.08);
        --ds-accent-mid: rgba({{ $moduliStile->coloreRgb() }}, 0.38);
        --ds-accent-ring: color-mix(in srgb, {{ $moduliStile->coloreLeggibile(scuro: true) }} 40%, transparent);
    }
@endunless
</style>
