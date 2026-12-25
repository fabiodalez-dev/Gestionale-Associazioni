@php $noto = $campo === '' || isset($etichette[$campo]); @endphp
<li class="list-group-item d-flex flex-wrap align-items-center gap-2 {{ $noto ? '' : 'list-group-item-warning' }}">
    <input type="hidden" name="colonne[{{ $i }}][campo]" value="{{ $campo }}" data-campo>
    <span class="flex-grow-1" style="min-width:9rem"><span data-nome>{{ $etichette[$campo] ?? '' }}</span>@if (! $noto)<span class="small">Campo non disponibile: togli la colonna</span>@endif</span>
    <input type="text" class="form-control flex-grow-1" style="width:12rem" name="colonne[{{ $i }}][intestazione]" value="{{ $intestazione }}" maxlength="120" required aria-label="Intestazione della colonna" data-intestazione>
    <input type="text" class="form-control flex-grow-1 {{ $campo === $fisso ? '' : 'd-none' }}" style="width:10rem" name="colonne[{{ $i }}][valore]" value="{{ $valore }}" maxlength="200" placeholder="Valore su ogni riga" aria-label="Valore fisso" data-valore>
    <span class="btn-group">
        <button type="button" class="btn btn-outline-secondary" data-azione="su" aria-label="Sposta su" title="Sposta su"><i class="bi bi-arrow-up"></i></button>
        <button type="button" class="btn btn-outline-secondary" data-azione="giu" aria-label="Sposta giù" title="Sposta giù"><i class="bi bi-arrow-down"></i></button>
        <button type="button" class="btn btn-outline-danger" data-azione="togli" aria-label="Togli la colonna" title="Togli la colonna"><i class="bi bi-x-lg"></i></button>
    </span>
</li>
