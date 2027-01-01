{{-- Una scadenza. $voce, $tipoBadge --}}
@php
    [$icona, $colore, $etichetta] = $tipoBadge[$voce['tipo']] ?? ['dot', 'secondary', $voce['tipo']];
    $scaduta = $voce['data'] !== null && $voce['data']->lt(\App\Support\OraItaliana::oggi());
@endphp
<tr>
    <td class="{{ $scaduta ? 'text-danger fw-semibold' : '' }}">
        {{ $voce['data']?->format('d/m/Y') }}
        @if ($scaduta)
            <i class="bi bi-exclamation-triangle ms-1" title="Scaduta"></i>
        @endif
    </td>
    <td><span class="badge bg-{{ $colore }}"><i class="bi bi-{{ $icona }} me-1"></i>{{ $etichetta }}</span></td>
    <td>{{ $voce['titolo'] }}</td>
    <td class="text-muted">{{ $voce['dettaglio'] }}</td>
    <td class="text-end">
        @if (! empty($voce['url']))
            <a href="{{ $voce['url'] }}" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-right"></i></a>
        @endif
    </td>
</tr>
