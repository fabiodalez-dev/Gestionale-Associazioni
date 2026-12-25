{{-- Intestazione che ordina l'elenco soci (#207): il pulsante invia #ordinaForm.
     Variabili: $colonna, $ordine (dell'elenco). --}}
@php $attiva = ltrim($ordine, '-') === $colonna; $decrescente = $attiva && str_starts_with($ordine, '-'); @endphp
<th @if ($attiva) aria-sort="{{ $decrescente ? 'descending' : 'ascending' }}" @endif>
    <button type="submit" form="ordinaForm" name="ordina" value="{{ $attiva && ! $decrescente ? '-' : '' }}{{ $colonna }}"
            class="ordina-colonna" title="Ordina per {{ mb_strtolower(\App\Services\Soci\ColonneElencoSoci::ORDINABILI[$colonna]) }}">
        {{ $colonna === 'nome' ? 'Socio' : \App\Services\Soci\ColonneElencoSoci::ORDINABILI[$colonna] }}
        <i class="bi {{ $attiva ? ($decrescente ? 'bi-arrow-down' : 'bi-arrow-up') : 'bi-arrow-down-up' }}" aria-hidden="true"></i>
    </button>
</th>
