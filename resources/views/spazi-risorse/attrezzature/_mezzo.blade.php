{{-- Dati del mezzo nella scheda: $attrezzatura --}}
<section class="mt-4" id="mezzo" aria-labelledby="titolo-mezzo">
    <h2 class="h4" id="titolo-mezzo"><i class="bi bi-truck me-2"></i>Mezzo</h2>
    @if ($attrezzatura->mezzo)
        <p>{{ $attrezzatura->targa ?: 'Senza targa' }} · {{ $attrezzatura->chilometri === null ? 'chilometri non scritti' : number_format($attrezzatura->chilometri, 0, ',', '.').' km' }}</p>
        <a href="{{ route('mezzi.show', $attrezzatura) }}" class="btn btn-primary mb-3">Foglio di viaggio</a>
    @endif
    @can('update', $attrezzatura)
        <details class="card" @if ($errors->hasAny(['mezzo', 'targa', 'chilometri'])) open @endif>
            <summary class="card-header">{{ $attrezzatura->mezzo ? 'Modifica i dati del mezzo' : 'È un mezzo? Indica targa e chilometri' }}</summary>
            <form method="POST" action="{{ route('mezzi.update', $attrezzatura) }}" class="card-body row g-2 mx-0">
                @csrf @method('PUT')
                <div class="col-12">
                    <input type="hidden" name="mezzo" value="0">
                    <div class="form-check"><input type="checkbox" class="form-check-input" id="mezzo-si" name="mezzo" value="1" @checked(old('mezzo', '1') === '1')><label class="form-check-label" for="mezzo-si">È un mezzo e ha un foglio di viaggio</label></div>
                </div>
                <div class="col-6"><label class="form-label" for="mezzo-targa">Targa</label><input type="text" class="form-control" id="mezzo-targa" name="targa" maxlength="15" value="{{ old('targa', $attrezzatura->targa) }}"></div>
                <div class="col-6"><label class="form-label" for="mezzo-chilometri">Chilometri</label><input type="number" inputmode="numeric" class="form-control" id="mezzo-chilometri" name="chilometri" min="0" max="9999999" value="{{ old('chilometri', $attrezzatura->chilometri) }}"></div>
                <div class="col-12"><button type="submit" class="btn btn-primary">Salva</button></div>
            </form>
        </details>
    @endcan
</section>
