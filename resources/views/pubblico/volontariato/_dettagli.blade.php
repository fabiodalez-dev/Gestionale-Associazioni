{{-- Che cosa si fa, impegno, dove e che cosa serve. Parametro: $posizione (Mansione con la sede) --}}
@if ($posizione->descrizione)<p style="white-space: pre-line">{{ $posizione->descrizione }}</p>@endif
@if ($posizione->impegno || $posizione->sede || $posizione->cosa_serve)
    <dl>
        @if ($posizione->impegno)<dt>{{ __('Impegno') }}</dt><dd>{{ $posizione->impegno }}</dd>@endif
        @if ($posizione->sede)<dt>{{ __('Dove') }}</dt><dd>{{ $posizione->sede->nome }}</dd>@endif
        @if ($posizione->cosa_serve)<dt>{{ __('Che cosa serve') }}</dt><dd style="white-space: pre-line">{{ $posizione->cosa_serve }}</dd>@endif
    </dl>
@endif
