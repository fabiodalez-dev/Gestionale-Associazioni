@php /** @var string $id */ @endphp
<div class="mb-3">
    <label class="form-label small" for="{{ $id }}">Immagini (facoltative: fino a {{ \App\Models\DiscussioneMessaggio::MAX_ALLEGATI }}, jpg, png o webp, massimo 2 MB l'una)</label>
    <input type="file" name="immagini[]" id="{{ $id }}" class="form-control form-control-sm @if ($errors->has('immagini') || $errors->has('immagini.*')) is-invalid @endif" accept="image/jpeg,image/png,image/webp" multiple>
    @if ($errors->has('immagini') || $errors->has('immagini.*'))
        <div class="invalid-feedback">{{ $errors->first('immagini') ?: $errors->first('immagini.*') }}</div>
    @endif
</div>
