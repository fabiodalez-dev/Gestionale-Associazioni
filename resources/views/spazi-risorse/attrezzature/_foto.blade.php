{{-- Foto nella scheda: $attrezzatura --}}
@php($foto = $attrezzatura->getFirstMedia(\App\Models\Attrezzatura::COLLEZIONE_FOTO))
<section class="mt-4" aria-labelledby="titolo-foto">
    <h2 class="h4" id="titolo-foto"><i class="bi bi-image me-2"></i>Foto</h2>
    @if ($foto)<img src="{{ route('attrezzature.foto', $attrezzatura) }}" alt="{{ $attrezzatura->nome }}" class="img-fluid rounded mb-3" style="max-height: 16rem">@endif
    @can('update', $attrezzatura)
        <div class="d-flex flex-wrap gap-2 align-items-start">
            <form method="POST" action="{{ route('attrezzature.foto.store', $attrezzatura) }}" enctype="multipart/form-data" class="d-flex flex-wrap gap-2">
                @csrf
                <div><input type="file" class="form-control @error('foto') is-invalid @enderror" name="foto" required accept="image/jpeg,image/png,image/webp" aria-label="Foto">@error('foto')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                <button type="submit" class="btn btn-outline-primary">{{ $foto ? 'Cambia' : 'Carica' }}</button>
            </form>
            @if ($foto)<form method="POST" action="{{ route('attrezzature.foto.destroy', $attrezzatura) }}" data-conferma="Togliere la foto?">@csrf @method('DELETE')<button type="submit" class="btn btn-outline-danger">Togli</button></form>@endif
        </div>
    @endcan
</section>
