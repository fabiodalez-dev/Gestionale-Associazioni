@php($foto = $raccolta->getFirstMedia(\App\Models\RaccoltaFondi::COLLEZIONE_FOTO))
<div class="card mb-4"><div class="card-body">
    <h2 class="h5">Pagina sul sito</h2>
    @if ($raccolta->pubblica && $associazione->isVisibilePubblicamente())
        @php($indirizzo = route('pubblico.raccolte.show', [$associazione->slug, $raccolta->id]))
        <p>Raccolti {{ $euro($raccolto) }}{{ $raccolta->obiettivo ? ' su '.$euro($raccolta->obiettivo) : '' }}. <a href="{{ $indirizzo }}" target="_blank" rel="noopener" class="text-break">{{ $indirizzo }}</a></p>
        @can('update', $raccolta)
            @if ($associazione->impostazioni(\App\Settings\TelegramSettings::class)->attivoEConfigurato() && \App\Services\Comunicazione\CanaleTelegram::pubblicabile($raccolta))
                <p><a href="{{ route('raccolte.telegram.show', $raccolta) }}" class="btn btn-sm btn-outline-primary"><i class="bi bi-telegram me-1"></i>Invia sul canale Telegram{{ $raccolta->telegram_inviato_at ? ' (già inviata)' : '' }}</a></p>
            @endif
        @endcan
        @if (\App\Support\PaginaIncorporata::protetta() && \App\Support\RitornoSito::origine($associazione) !== null)
            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <label class="form-label mb-0" for="codice_raccolta">Codice per mostrarla in {{ \App\Support\RitornoSito::origine($associazione) }}</label>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-copia-da="codice_raccolta" data-copia-feedback="Copiato" data-copia-ripristina="2000">Copia</button>
                </div>
                <textarea class="form-control form-control-sm font-monospace" id="codice_raccolta" rows="3" readonly>{{ \App\Support\PaginaIncorporata::codice($associazione, 'raccolta-'.$raccolta->id, $raccolta->nome, 'pubblico.raccolte.show', ['raccolta' => $raccolta->id]) }}</textarea>
                <div class="form-text">Il pulsante «Dona ora» apre la raccolta a pagina intera, perché i pagamenti non funzionano dentro un'altra pagina.</div>
            </div>
        @endif
    @elseif ($raccolta->pubblica)
        <div class="alert alert-warning">Il sito dell'associazione è spento: la pagina non si vede.</div>
    @endif
    <p class="form-text">Mostra testo, foto, obiettivo e quanto è stato raccolto, con la donazione. Contano tutte le entrate collegate a questa raccolta, anche quelle registrate a mano; una donazione restituita scala. I nomi di chi dona non compaiono. Si dona dal {{ $raccolta->dal->format('d/m/Y') }} al {{ $raccolta->al->format('d/m/Y') }}.</p>
    <form method="POST" action="{{ route('raccolte.pagina', $raccolta) }}" enctype="multipart/form-data" class="row g-2">
        @csrf @method('PUT')
        <div class="col-12"><label class="form-label" for="testo">A che cosa serve</label><textarea class="form-control @error('testo') is-invalid @enderror" id="testo" name="testo" rows="5" maxlength="5000">{{ old('testo', $raccolta->testo) }}</textarea>@error('testo')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div class="col-md-4"><label class="form-label" for="obiettivo">Obiettivo in euro</label><input type="number" step="0.01" min="0.01" class="form-control @error('obiettivo') is-invalid @enderror" id="obiettivo" name="obiettivo" value="{{ old('obiettivo', $raccolta->obiettivo) }}">@error('obiettivo')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div class="col-md-8"><label class="form-label" for="foto">{{ $foto ? 'Cambia la foto' : 'Foto' }}</label><input type="file" class="form-control @error('foto') is-invalid @enderror" id="foto" name="foto" accept="image/jpeg,image/png,image/webp">@error('foto')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
        <div class="col-12">
            @if ($foto)<div class="form-check"><input type="checkbox" class="form-check-input" id="togli_foto" name="togli_foto" value="1"><label class="form-check-label" for="togli_foto">Togli la foto</label></div>@endif
            <div class="form-check"><input type="checkbox" class="form-check-input" id="pubblica" name="pubblica" value="1" @checked(old('_token') ? old('pubblica') : $raccolta->pubblica)><label class="form-check-label" for="pubblica">Mostra la pagina sul sito</label></div>
        </div>
        <div class="col-12"><button type="submit" class="btn btn-primary">Salva la pagina</button></div>
    </form>
</div></div>
