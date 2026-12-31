{{-- Immagine di copertina: $evento null quando si crea --}}
@php
    $copertina = $evento?->copertina();
    $esterna = $copertina === null && filled($evento?->immagine_url);
@endphp
<div class="mb-3">
    <label for="copertina" class="form-label">Immagine di copertina</label>
    @if ($copertina !== null)
        <img src="{{ $copertina }}" alt="Immagine di adesso" class="d-block rounded mb-2" style="max-height: 120px; max-width: 100%;">
    @endif
    <input type="file" class="form-control @error('copertina') is-invalid @enderror" id="copertina" name="copertina"
           accept=".jpg,.jpeg,.png,.webp" aria-describedby="copertina-aiuto">
    @error('copertina')<div class="invalid-feedback">{{ $message }}</div>@enderror
    <div class="form-text" id="copertina-aiuto">
        JPEG, PNG o WebP, al massimo 5 MB. Si salva nel gestionale, più piccola e senza il luogo dello scatto; chi visita il sito la può vedere.
    </div>
    @if ($esterna)
        <div class="alert alert-warning small py-2 mt-2 mb-0">
            L'immagine di questo evento era indicata con un indirizzo, di un altro sito o di una pagina del gestionale: così non si mostra più, perché un altro sito saprebbe chi visita la pagina. Caricala qui.
        </div>
    @endif
    @if ($copertina !== null || $esterna)
        <div class="form-check mt-2">
            <input class="form-check-input" type="checkbox" id="togli_copertina" name="togli_copertina" value="1" @checked(old('togli_copertina'))>
            <label class="form-check-label" for="togli_copertina">Togli l'immagine</label>
        </div>
    @endif
</div>
