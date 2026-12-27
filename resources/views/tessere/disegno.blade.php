@extends('layouts.app')

@section('title', 'Disegna la tessera')

@push('styles')
<style>
    @font-face { font-family: 'Tessera DejaVu'; font-weight: normal; src: url('{{ route('tessere.disegno.font', 'normale') }}') format('truetype'); }
    @font-face { font-family: 'Tessera DejaVu'; font-weight: bold; src: url('{{ route('tessere.disegno.font', 'grassetto') }}') format('truetype'); }

    .dt-piano { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1rem; }
    @media (min-width: 992px) {
        .dt-piano { grid-template-columns: minmax(0, 1fr) 340px; align-items: start; }
        .dt-fermo { position: sticky; top: 1rem; }
    }
    .dt-barra { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
    .dt-banco { overflow: auto; background: var(--ds-surface-3); border-radius: 8px; padding: 0 12px 16px 0; }
    .dt-misura { position: relative; padding: 24px 0 0 28px; width: max-content; margin: 0 auto; }
    .dt-righello { position: absolute; font-size: 13px; line-height: 1; color: var(--ds-text-2); }
    .dt-righello span { position: absolute; }
    #righelloX { left: 28px; top: 4px; height: 18px; }
    #righelloX span { border-left: 1px solid currentColor; padding-left: 2px; height: 18px; }
    #righelloY { left: 4px; top: 24px; width: 20px; }
    #righelloY span { border-top: 1px solid currentColor; padding-top: 2px; width: 20px; }
    .dt-carta { position: relative; overflow: hidden; border-radius: calc(var(--mm) * 3.18); box-shadow: 0 2px 10px rgba(0, 0, 0, .25); --mm: 4px; }
    .dt-carta > img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; pointer-events: none; }
    #elementiCarta { position: absolute; inset: 0; }
    /* Griglia ogni 5 mm, sopra gli elementi ma trasparente al puntatore */
    .dt-griglia, .dt-taglio, .dt-sicurezza, .dt-guida { position: absolute; pointer-events: none; z-index: 100; }
    .dt-griglia { inset: 0; display: none; background-image: linear-gradient(to right, rgba(13, 110, 253, .28) 1px, transparent 1px), linear-gradient(to bottom, rgba(13, 110, 253, .28) 1px, transparent 1px); background-size: calc(var(--mm) * 5) calc(var(--mm) * 5); }
    .con-griglia .dt-griglia { display: block; }
    .dt-taglio { inset: 0; border: calc(var(--mm) * 1.2) solid rgba(220, 53, 69, .16); }
    .dt-sicurezza { inset: calc(var(--mm) * 3); border: 1px dashed rgba(220, 53, 69, .65); }
    .dt-guida { background: #d6336c; }
    #guidaX { left: 50%; top: 0; bottom: 0; width: 1px; }
    #guidaY { top: 50%; left: 0; right: 0; height: 1px; }
    .dt-elemento { position: absolute; cursor: move; }
    /* Le linee sottili si prendono anche un po' fuori */
    .dt-elemento::after { content: ''; position: absolute; inset: -5px; }
    .dt-elemento:hover { outline: 1px dashed #0d6efd; }
    .dt-elemento.is-scelto { outline: 2px solid #0d6efd; outline-offset: 1px; touch-action: none; }
    .dt-elemento:focus-visible { outline: 3px solid #0d6efd; outline-offset: 2px; }
    .dt-elemento.is-bloccato { cursor: default; }
    .dt-elemento.is-bloccato.is-scelto { outline-color: #6c757d; }
    .dt-dentro { position: absolute; inset: 0; overflow: hidden; font-family: 'Tessera DejaVu', 'DejaVu Sans', sans-serif; }
    /* Il testo si vede intero anche se le lettere escono dalla riga, come nel PDF */
    .dt-dentro:has(> .dt-riga) { overflow: visible; }
    .dt-riga, #metro { font-family: 'Tessera DejaVu', 'DejaVu Sans', sans-serif; letter-spacing: 0; font-kerning: none; font-variant-ligatures: none; text-rendering: geometricPrecision; white-space: nowrap; }
    #metro { position: absolute; left: -9999px; top: 0; font-size: 100px; visibility: hidden; }
    .dt-pieno { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; }
    .dt-foto, .dt-manca, .dt-vuoto { display: flex; align-items: center; justify-content: center; font: 13px/1.2 var(--ds-font); }
    .dt-foto { background: #c3c9d1; color: #343a40; }
    .dt-manca, .dt-vuoto { border: 1px dashed #6c757d; color: #495057; background: rgba(255, 255, 255, .5); }
    .dt-maniglia { position: absolute; width: 12px; height: 12px; background: #fff; border: 2px solid #0d6efd; border-radius: 50%; z-index: 2; touch-action: none; }
    .dt-maniglia::after { content: ''; position: absolute; inset: -14px; }
    .dt-no { left: -7px; top: -7px; cursor: nwse-resize; } .dt-se { right: -7px; bottom: -7px; cursor: nwse-resize; }
    .dt-ne { right: -7px; top: -7px; cursor: nesw-resize; } .dt-so { left: -7px; bottom: -7px; cursor: nesw-resize; }
    .dt-o { left: -7px; top: calc(50% - 6px); cursor: ew-resize; } .dt-e { right: -7px; top: calc(50% - 6px); cursor: ew-resize; }
    .dt-tavolozza { display: grid; grid-template-columns: repeat(auto-fill, minmax(135px, 1fr)); gap: .4rem; }
    .dt-tavolozza .btn { min-height: 40px; text-align: left; font-size: .8125rem; white-space: normal; }
    .dt-coppie { display: grid; grid-template-columns: 1fr 1fr; gap: .6rem; }
    .dt-livelli { list-style: none; margin: 0; padding: 0; max-height: 260px; overflow: auto; }
    .dt-livello { width: 100%; min-height: 40px; text-align: left; border: 0; border-bottom: 1px solid var(--ds-line); background: none; padding: .4rem .6rem; font-size: .8125rem; color: var(--ds-text); }
    .dt-livello.active { background: var(--ds-accent-subtle); font-weight: 600; }
    .dt-barra .btn, .dt-azioni .btn { min-height: 40px; }
    #editorTessera [hidden] { display: none !important; }
</style>
@endpush

@section('content')
@php
    $icone = ['nome_completo' => 'person', 'nome' => 'person', 'cognome' => 'person', 'numero_socio' => 'hash', 'numero_socio_breve' => 'hash', 'numero_tessera' => 'hash', 'anno' => 'calendar3', 'data_scadenza' => 'calendar-x', 'data_emissione' => 'calendar-check', 'tipo_socio' => 'tag', 'categoria' => 'tags', 'associazione' => 'building'];
    $altri = ['testo' => ['Testo libero', 'fonts'], 'logo' => ['Logo', 'image'], 'foto' => ['Foto del socio', 'person-square'], 'qr' => ['QR di verifica', 'qr-code'], 'linea' => ['Linea', 'dash-lg'], 'rettangolo' => ['Rettangolo', 'square']];
@endphp
<div id="editorTessera" data-token="{{ csrf_token() }}">
    <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 pt-3 pb-2 mb-3 border-bottom">
        <div>
            <h1 class="h2 mb-1"><i class="bi bi-palette me-2"></i>Disegna la tessera</h1>
            <div class="small">
                Modello: <strong>{{ $template->tipoSocio->nome ?? 'generico, per tutti i tipi di socio' }}</strong>
                <span id="statoUso" class="badge {{ $template->disegno !== null ? 'bg-success' : 'bg-secondary' }}">{{ $template->disegno !== null ? 'In uso' : 'Non in uso' }}</span>
                <span id="statoSalvataggio" class="text-muted"></span>
            </div>
        </div>
        <div class="dt-barra dt-azioni">
            <a href="{{ route('tessere.templates.index') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Template</a>
            <div class="btn-group">
                <button type="button" class="btn btn-outline-secondary" data-anteprima="cr80"><i class="bi bi-file-earmark-pdf me-1"></i>Anteprima PDF</button>
                <button type="button" class="btn btn-outline-secondary" data-anteprima="a4-10">Foglio A4</button>
            </div>
            <button type="button" class="btn btn-outline-primary" id="salva">Salva bozza</button>
            <button type="button" class="btn btn-primary" id="usa"><i class="bi bi-check-lg me-1"></i>Usa questo disegno</button>
        </div>
    </div>

    @if (! $template->attivo)
        <div class="alert alert-warning">Questo modello non è attivo: puoi disegnare e salvare la bozza, ma per usarla va prima attivato nella pagina dei template.</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif
    <div id="errore" class="alert alert-danger" role="alert" hidden>
        <span id="erroreTesto"></span>
        <div id="conflitto" class="mt-2 d-flex gap-2 flex-wrap" hidden>
            <button type="button" class="btn btn-sm btn-outline-danger" id="ricarica">Apri il disegno salvato e perdi le mie modifiche</button>
            <button type="button" class="btn btn-sm btn-danger" id="salvaComunque">Salva comunque il mio</button>
        </div>
    </div>
    <p id="esito" class="small text-success mb-2"></p>
    <div id="annuncio" class="visually-hidden" role="status" aria-live="polite"></div>

    <div class="dt-piano">
        <div class="dt-fermo">
            <div class="card">
                <div class="card-body">
                    <div class="dt-barra mb-3" role="toolbar" aria-label="Strumenti">
                        <div class="btn-group" role="group" aria-label="Lato della tessera">
                            <button type="button" class="btn btn-outline-primary active" data-faccia="fronte" aria-pressed="true">Fronte</button>
                            <button type="button" class="btn btn-outline-primary" data-faccia="retro" aria-pressed="false" hidden>Retro</button>
                        </div>
                        <button type="button" class="btn btn-outline-secondary" id="aggiungiRetro">Aggiungi il retro</button>
                        <button type="button" class="btn btn-outline-secondary" id="togliRetro" hidden>Togli il retro</button>
                        <div class="btn-group" role="group" aria-label="Annulla e ripeti">
                            <button type="button" class="btn btn-outline-secondary" id="annulla" title="Annulla" aria-label="Annulla"><i class="bi bi-arrow-counterclockwise"></i></button>
                            <button type="button" class="btn btn-outline-secondary" id="ripeti" title="Ripeti" aria-label="Ripeti"><i class="bi bi-arrow-clockwise"></i></button>
                        </div>
                        <div class="btn-group" role="group" aria-label="Zoom">
                            <button type="button" class="btn btn-outline-secondary" id="zoomMeno" aria-label="Riduci"><i class="bi bi-zoom-out"></i></button>
                            <button type="button" class="btn btn-outline-secondary" id="zoomAdatta" title="Adatta alla pagina"><span id="zoomValore">100%</span></button>
                            <button type="button" class="btn btn-outline-secondary" id="zoomPiu" aria-label="Ingrandisci"><i class="bi bi-zoom-in"></i></button>
                        </div>
                        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="griglia"><label class="form-check-label" for="griglia">Griglia</label></div>
                        <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="aggancio" checked><label class="form-check-label" for="aggancio">Aggancia</label></div>
                    </div>

                    <div class="dt-banco" id="banco">
                        <div class="dt-misura">
                            <div class="dt-righello" id="righelloX" aria-hidden="true"></div>
                            <div class="dt-righello" id="righelloY" aria-hidden="true"></div>
                            <div class="dt-carta" id="carta" tabindex="-1" role="group" aria-label="Tessera, 85,6 per 54 millimetri">
                                <img id="sfondoCarta" alt="" hidden>
                                <div id="elementiCarta"></div>
                                <div class="dt-griglia"></div>
                                <div class="dt-taglio"></div>
                                <div class="dt-sicurezza"></div>
                                <div class="dt-guida" id="guidaX" hidden></div>
                                <div class="dt-guida" id="guidaY" hidden></div>
                            </div>
                        </div>
                    </div>

                    <ul id="avvisi" class="alert alert-warning small mt-3 mb-0 ps-4" hidden></ul>

                    <div class="row g-2 align-items-end mt-2">
                        <div class="col-sm-6">
                            <label class="form-label" for="esempio">Dati di esempio</label>
                            <select class="form-select" id="esempio">
                                @foreach ($esempi as $chiave => $esempio)
                                    <option value="{{ $chiave }}">{{ $esempio['etichetta'] }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <p class="small text-muted mt-3 mb-0" id="aiutoTastiera">Trascina gli elementi, oppure sceglili e usa le frecce: mezzo millimetro alla volta, 5 con Maiusc. Canc elimina. Con il dito tocca prima l'elemento, poi trascinalo. Il bordo rosso può essere tagliato; tieni i testi dentro la linea tratteggiata.</p>
                </div>
            </div>
        </div>

        <div>
            <div class="card mb-3">
                <div class="card-header">Elemento scelto</div>
                <div class="card-body">
                    <p class="small text-muted mb-0" id="nessunoScelto">Scegli un elemento sulla tessera o nell'elenco.</p>
                    <div id="proprieta" hidden>
                        <p class="fw-semibold" id="nomeScelto"></p>
                        <div class="mb-2" data-per="testo">
                            <label class="form-label" for="pTesto">Testo</label>
                            <textarea class="form-control" id="pTesto" rows="3" maxlength="{{ \App\Services\Tessere\Disegno\DisegnoTessera::MAX_TESTO }}" data-prop="testo"></textarea>
                        </div>
                        <div class="mb-2" data-per="campo">
                            <label class="form-label" for="pPrefisso">Testo prima del dato</label>
                            <input type="text" class="form-control" id="pPrefisso" maxlength="{{ \App\Services\Tessere\Disegno\DisegnoTessera::MAX_PREFISSO }}" placeholder="Es. N. tessera" data-prop="prefisso">
                        </div>
                        <div class="dt-coppie">
                            <div><label class="form-label" for="pX">Da sinistra (mm)</label><input type="number" step="0.1" inputmode="decimal" class="form-control" id="pX" data-prop="x"></div>
                            <div><label class="form-label" for="pY">Dall'alto (mm)</label><input type="number" step="0.1" inputmode="decimal" class="form-control" id="pY" data-prop="y"></div>
                            <div><label class="form-label" for="pW">Larghezza (mm)</label><input type="number" step="0.1" inputmode="decimal" class="form-control" id="pW" data-prop="w"></div>
                            <div data-per="logo foto forma"><label class="form-label" for="pH">Altezza (mm)</label><input type="number" step="0.1" inputmode="decimal" class="form-control" id="pH" data-prop="h"></div>
                            <div data-per="campo testo"><label class="form-label" for="pDimensione">Carattere (pt)</label><input type="number" step="0.5" inputmode="decimal" class="form-control" id="pDimensione" data-prop="dimensione"></div>
                            <div data-per="campo testo forma"><label class="form-label" for="pColore">Colore</label><input type="color" class="form-control form-control-color w-100" id="pColore" data-prop="colore"></div>
                            <div data-per="campo testo">
                                <label class="form-label" for="pAllinea">Allineamento</label>
                                <select class="form-select" id="pAllinea" data-prop="allinea"><option value="left">A sinistra</option><option value="center">Al centro</option><option value="right">A destra</option></select>
                            </div>
                        </div>
                        <div class="form-check mt-2" data-per="campo testo"><input class="form-check-input" type="checkbox" id="pGrassetto" data-prop="grassetto"><label class="form-check-label" for="pGrassetto">Grassetto</label></div>
                        <div class="form-check mt-1" data-per="campo testo"><input class="form-check-input" type="checkbox" id="pMaiuscolo" data-prop="maiuscolo"><label class="form-check-label" for="pMaiuscolo">Tutto maiuscolo</label></div>
                        <p class="small text-muted mt-2 mb-0" data-per="campo">Se il dato è più largo del riquadro, il carattere si riduce da solo.</p>
                        <p class="small text-muted mt-2 mb-0" data-per="qr">Almeno {{ (int) \App\Services\Tessere\Disegno\DisegnoTessera::QR_MINIMO }} mm: più piccolo non si legge.</p>
                        <div class="dt-barra mt-3">
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="avanti">Avanti</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="indietro">Indietro</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="duplica">Duplica</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="blocca" aria-pressed="false"><span id="bloccaTesto">Blocca</span></button>
                            <button type="button" class="btn btn-outline-danger btn-sm" id="elimina">Elimina</button>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-header">Aggiungi</div>
                <div class="card-body">
                    <div class="dt-tavolozza">
                        @foreach ($campi as $chiave => $etichetta)
                            <button type="button" class="btn btn-outline-secondary" data-aggiungi="{{ $chiave }}"><i class="bi bi-{{ $icone[$chiave] }} me-1"></i>{{ $etichetta }}</button>
                        @endforeach
                        @foreach ($altri as $chiave => [$etichetta, $icona])
                            <button type="button" class="btn btn-outline-secondary" data-aggiungi="{{ $chiave }}"><i class="bi bi-{{ $icona }} me-1"></i>{{ $etichetta }}</button>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-header">Sfondo</div>
                <div class="card-body">
                    <label class="form-label" for="coloreSfondo">Colore</label>
                    <input type="color" class="form-control form-control-color w-100 mb-2" id="coloreSfondo">
                    <label class="form-label" for="fileSfondo">Immagine JPG o PNG</label>
                    <input type="file" class="form-control" id="fileSfondo" accept="image/jpeg,image/png">
                    <p class="small text-muted mt-1 mb-2">Copre tutta la tessera. L'ideale è 1011 × 638 pixel o più, senza testi vicino ai bordi. Massimo 8 MB.</p>
                    <button type="button" class="btn btn-outline-secondary" id="togliSfondo" hidden>Togli l'immagine</button>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-header">Elementi, dal più avanti</div>
                <div class="card-body p-0"><ul class="dt-livelli" id="livelli"></ul></div>
            </div>

            <div class="card mb-3">
                <div class="card-header">Disposizioni di partenza</div>
                <div class="card-body d-grid gap-2">
                    @foreach ($disposizioni as $chiave => $disposizione)
                        <button type="button" class="btn btn-outline-secondary text-start" data-disposizione="{{ $chiave }}">
                            <strong>{{ $disposizione['nome'] }}</strong><br><span class="small">{{ $disposizione['descrizione'] }}</span>
                        </button>
                    @endforeach
                    <p class="small text-muted mb-0">Sostituisce gli elementi del fronte. Con «Annulla» torni a prima.</p>
                </div>
            </div>

            <form method="POST" action="{{ route('tessere.disegno.classica', $template) }}" id="moduloClassica" data-conferma="Tornare alla tessera classica? Il disegno resta come bozza." @if ($template->disegno === null) hidden @endif>
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger w-100">{{ $template->tipo_socio_id === null ? 'Torna alla tessera classica' : 'Non usare più questo disegno' }}</button>
            </form>
        </div>
    </div>

    <form method="POST" action="{{ route('tessere.disegno.anteprima', $template) }}" target="_blank" id="moduloAnteprima" hidden>
        @csrf
        <input type="hidden" name="disegno" id="anteprimaDisegno">
        <input type="hidden" name="esempio" id="anteprimaEsempio">
        <input type="hidden" name="formato" id="anteprimaFormato">
    </form>
    <span id="metro" aria-hidden="true"></span>
</div>
@endsection

@push('scripts')
<script @cspNonce>window.datiEditorTessera = @json($dati);</script>
<script src="{{ asset('assets/js/disegno-tessera.js') }}?v={{ filemtime(public_path('assets/js/disegno-tessera.js')) }}"></script>
@endpush
