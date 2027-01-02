@extends('layouts.app')

@section('title', 'Configurazioni — '.$associazione->nome)

@php
    $sezioni = [
        'info' => ['bi-card-text', 'Dati anagrafici'],
        'logo' => ['bi-image', 'Logo'],
        'sedi' => ['bi-geo-alt', 'Sedi'],
        'tesseramento' => ['bi-credit-card-2-front', 'Tesseramento'],
        'template-email' => ['bi-envelope', 'Template email scadenza'],
        'privacy' => ['bi-shield-check', 'Privacy Policy'],
        'campi-obbligatori' => ['bi-ui-checks', 'Campi obbligatori'],
        'tessera-template' => ['bi-postcard', 'Template tessera'],
        'pagamenti' => ['bi-credit-card', 'Pagamenti online'],
        'accesso' => ['bi-envelope-check', 'Area dei soci'],
        'google-calendar' => ['bi-calendar-week', 'Google Calendar'],
        'wallet' => ['bi-wallet2', 'Tessera sul telefono'],
        'sms' => ['bi-chat-dots', 'SMS'],
        'telegram' => ['bi-telegram', 'Canale Telegram'],
        'moduli' => ['bi-palette', 'Moduli pubblici'],
        'corsi' => ['bi-calendar2-week', 'Corsi e laboratori'],
        'volontariato' => ['bi-arrow-left-right', 'Sostituzioni dei turni'],
        'beneficiari' => ['bi-box2-heart', 'Beneficiari e servizi'],
        'asd' => ['bi-trophy', 'Modalità ASD/SSD'],
        'comunicazione' => ['bi-megaphone', 'Comunicazione'],
        'dettatura' => ['bi-mic', 'Dettatura vocale'],
        'invito' => ['bi-qr-code', 'Invita al mini-sito'],
    ];
    // Sezione del modulo comunicazione disponibile solo se le rotte sono caricate
    if (! \Illuminate\Support\Facades\Route::has('configurazioni.comunicazione')) {
        unset($sezioni['comunicazione']);
    }
    if (! array_key_exists($section, $sezioni)) {
        $section = 'info';
    }
@endphp

@section('content')
<div class="d-flex justify-content-between flex-wrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2"><i class="bi bi-gear me-2"></i>Configurazioni</h1>
    <span class="text-muted">{{ $associazione->nome }}</span>
</div>

<div class="row">
    <div class="col-lg-3 mb-3">
        <div class="list-group">
            @foreach ($sezioni as $chiave => [$icona, $label])
                <a class="list-group-item list-group-item-action {{ $section === $chiave ? 'active' : '' }}"
                   href="{{ route('configurazioni.index', ['section' => $chiave]) }}">
                    <i class="bi {{ $icona }} me-2"></i>{{ $label }}
                </a>
            @endforeach
        </div>
        <div class="card mt-3">
            <div class="card-header">Altre configurazioni</div>
            <div class="list-group list-group-flush">
                @php $nav = fn (string $name, array $params = []) => \Illuminate\Support\Facades\Route::has($name) ? route($name, $params) : '#'; @endphp
                <a class="list-group-item list-group-item-action" href="{{ $nav('configurazioni.modulo-iscrizione') }}">Modulo di iscrizione</a>
                @can('esportaTutto', $associazione)
                <a class="list-group-item list-group-item-action" href="{{ $nav('esportazione.index') }}">Esporta tutti i dati</a>
                @endcan
                <a class="list-group-item list-group-item-action" href="{{ $nav('tipi-socio.index') }}">Tipi Socio</a>
                <a class="list-group-item list-group-item-action" href="{{ $nav('categorie-socio.index') }}">Categorie Socio</a>
                @can('viewAny', \App\Models\Utente::class)
                <a class="list-group-item list-group-item-action" href="{{ $nav('amministratori.index') }}">Amministratori</a>
                @endcan
                @foreach (app(\App\Plugin\Agganci::class)->visibili(\App\Plugin\Agganci::IMPOSTAZIONI) as $voce)
                <a class="list-group-item list-group-item-action" href="{{ $voce['url'] }}">{{ $voce['titolo'] }}</a>
                @endforeach
            </div>
        </div>
    </div>

    <div class="col-lg-9">
        {{-- ============ DATI ANAGRAFICI ============ --}}
        @if ($section === 'info')
            <div class="card">
                <div class="card-header"><i class="bi bi-card-text me-2"></i>Dati anagrafici</div>
                <div class="card-body">
                    <form method="POST" action="{{ route('configurazioni.info') }}">
                        @csrf
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="cfg_nome">Nome *</label>
                                <input type="text" class="form-control" id="cfg_nome" name="nome" required value="{{ old('nome', $associazione->nome) }}">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="cfg_email">Email *</label>
                                <input type="email" class="form-control" id="cfg_email" name="email" required value="{{ old('email', $associazione->email) }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="cfg_piva">Partita IVA</label>
                                <input type="text" class="form-control" id="cfg_piva" name="partita_iva" value="{{ old('partita_iva', $associazione->partita_iva) }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="cfg_cf">Codice fiscale</label>
                                <input type="text" class="form-control" id="cfg_cf" name="codice_fiscale" value="{{ old('codice_fiscale', $associazione->codice_fiscale) }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="cfg_tel">Telefono</label>
                                <input type="text" class="form-control" id="cfg_tel" name="telefono" value="{{ old('telefono', $associazione->telefono) }}">
                            </div>
                            <div class="col-md-5">
                                <label class="form-label" for="cfg_ind">Indirizzo</label>
                                <input type="text" class="form-control" id="cfg_ind" name="indirizzo" value="{{ old('indirizzo', $associazione->indirizzo) }}">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="cfg_citta">Città</label>
                                <input type="text" class="form-control" id="cfg_citta" name="citta" data-indirizzo="citta" data-indirizzi-url="{{ url('indirizzi') }}" value="{{ old('citta', $associazione->citta) }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="cfg_prov">Provincia</label>
                                <input type="text" class="form-control" id="cfg_prov" name="provincia" data-indirizzo="provincia" data-indirizzi-url="{{ url('indirizzi') }}" maxlength="2" value="{{ old('provincia', $associazione->provincia) }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="cfg_cap">CAP</label>
                                <input type="text" class="form-control" id="cfg_cap" name="cap" data-indirizzo="cap" data-indirizzi-url="{{ url('indirizzi') }}" maxlength="5" value="{{ old('cap', $associazione->cap) }}">
                            </div>
                            @php $tipoEnte = $associazione->impostazioni(\App\Settings\EnteSettings::class)->tipo; @endphp
                            <div class="col-md-6">
                                <label class="form-label" for="cfg_tipo_ente">Tipo di ente</label>
                                <select class="form-select @error('tipo_ente') is-invalid @enderror" id="cfg_tipo_ente" name="tipo_ente" aria-describedby="cfg_tipo_ente_aiuto">
                                    @if ($tipoEnte === '')<option value="">Non indicato</option>@endif
                                    @foreach (\App\Settings\EnteSettings::TIPI as $codice => $nome)
                                        <option value="{{ $codice }}" @selected(old('tipo_ente', $tipoEnte) === $codice)>{{ $nome }}</option>
                                    @endforeach
                                </select>
                                @error('tipo_ente')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-text" id="cfg_tipo_ente_aiuto">Decide quali <a href="{{ route('soglie.index') }}">soglie di legge</a> seguire. Per ASD e SSD c'è anche la sezione <a href="{{ route('configurazioni.index', ['section' => 'asd']) }}">ASD/SSD</a>.</div>
                            </div>
                        </div>
                        <button class="btn btn-primary mt-3" type="submit">Salva dati anagrafici</button>
                    </form>
                </div>
            </div>
        @endif

        {{-- ============ ACCESSO DEI SOCI ============ --}}
        @if ($section === 'accesso')
            <div class="card">
                <div class="card-header"><i class="bi bi-envelope-check me-2"></i>Area dei soci</div>
                <div class="card-body">
                    <form method="POST" action="{{ route('configurazioni.accesso') }}">
                        @csrf
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="link_email" name="link_email" value="1" @checked($associazione->impostazioni(\App\Settings\AccessoSettings::class)->link_email)>
                            <label class="form-check-label" for="link_email">Permetti di entrare con un link via email</label>
                        </div>
                        <p class="text-muted small">Vale per l'area soci e per gli account del sito. Il link dura {{ \App\Services\Accesso\AccessoConLink::MINUTI }} minuti e si usa una volta sola; la password continua a funzionare. Se più soci usano la stessa casella, chi la legge può entrare per ognuno di loro. Gli amministratori accedono sempre con la password.</p>
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="passkey" name="passkey" value="1" @checked($associazione->impostazioni(\App\Settings\AccessoSettings::class)->passkey)>
                            <label class="form-check-label" for="passkey">Permetti ai soci di entrare con una passkey</label>
                        </div>
                        <p class="text-muted small">Impronta, volto o codice del telefono al posto della password. Ognuno aggiunge il suo dispositivo dal profilo dell'area soci, dopo aver confermato chi è; la password serve comunque e, se cambia, le passkey si tolgono.@unless (\App\Services\Accesso\PasskeySoci::disponibili()) <strong>Qui non funzionano ancora: serve un indirizzo in HTTPS con un nome di dominio.</strong>@endunless</p>
                        @php
                            $oidc = app(\App\Services\Accesso\AccessoOidc::class);
                        @endphp
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="oidc" name="oidc" value="1" @checked($associazione->impostazioni(\App\Settings\AccessoSettings::class)->oidc)>
                            <label class="form-check-label" for="oidc">Permetti ai soci di entrare con {{ $oidc->attivo() ? $oidc->nome() : 'il Single Sign-On' }}</label>
                        </div>
                        <p class="text-muted small">È il provider OpenID Connect di questa installazione. Ogni socio collega il suo account dal profilo dell'area soci, dopo aver confermato chi è; la password serve comunque. Il collegamento si toglie se cambiano la password o l'email, o se il socio esce. I gruppi che possono entrare nel pannello qui non contano.@unless ($oidc->attivo()) <strong>Qui non funziona ancora: il provider non è configurato.</strong>@endunless</p>
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="vista_semplice" name="vista_semplice" value="1" @checked($associazione->impostazioni(\App\Settings\AreaSociSettings::class)->vista_semplice)>
                            <label class="form-check-label" for="vista_semplice">Vista semplice dell'area soci</label>
                        </div>
                        <p class="text-muted small">All'inizio i soci trovano quattro pulsanti grandi: la mia tessera, da pagare, eventi, chiedi aiuto. Tutto il resto è sotto «Altro». La misura del testo la sceglie ognuno per sé, con il pulsante <i class="bi bi-type" aria-hidden="true"></i> in alto.</p>
                        <button class="btn btn-primary" type="submit">Salva</button>
                    </form>
                </div>
            </div>
        @endif

        {{-- ============ LOGO ============ --}}
        @if ($section === 'logo')
            <div class="card">
                <div class="card-header"><i class="bi bi-image me-2"></i>Logo associazione</div>
                <div class="card-body">
                    @if ($associazione->logoUrl())
                        <p><img src="{{ $associazione->logoUrl('miniatura') }}" alt="Logo {{ $associazione->nome }}" style="max-height: 120px;" class="rounded border p-2"></p>
                    @else
                        <p class="text-muted">Nessun logo caricato.</p>
                    @endif
                    <form method="POST" action="{{ route('configurazioni.logo') }}" enctype="multipart/form-data">
                        @csrf
                        <div class="mb-3">
                            <label class="form-label" for="cfg_logo">Nuovo logo (JPG/PNG, max 2 MB)</label>
                            <input type="file" class="form-control" id="cfg_logo" name="logo_file" accept=".jpg,.jpeg,.png" required>
                        </div>
                        <button class="btn btn-primary" type="submit">Carica logo</button>
                    </form>
                </div>
            </div>
        @endif

        {{-- ============ SEDI ============ --}}
        @if ($section === 'sedi')
            <div class="card" id="sedi">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-geo-alt me-2"></i>Sedi</span>
                    <button class="btn btn-sm btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#modalSede" id="btnNuovaSede">
                        <i class="bi bi-plus-lg me-1"></i>Nuova sede
                    </button>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Nome</th><th>Indirizzo</th><th>Città</th><th>Prov.</th><th>CAP</th><th>Responsabile</th><th class="text-end">Azioni</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($sedi as $sede)
                                <tr>
                                    <td><strong>{{ $sede->nome }}</strong></td>
                                    <td>{{ $sede->indirizzo }}</td>
                                    <td>{{ $sede->citta }}</td>
                                    <td>{{ $sede->provincia }}</td>
                                    <td>{{ $sede->cap }}</td>
                                    <td>{{ $sede->responsabile }}</td>
                                    <td class="text-end">
                                        @php $sedeJson = json_encode($sede->only(['id', 'nome', 'indirizzo', 'citta', 'provincia', 'cap', 'responsabile'])); @endphp
                                        <button class="btn btn-sm btn-outline-primary btn-edit-sede" type="button"
                                                data-bs-toggle="modal" data-bs-target="#modalSede"
                                                data-sede="{{ $sedeJson }}">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <form method="POST" action="{{ route('sedi.destroy', $sede->id) }}" class="d-inline"
                                              data-conferma="Eliminare questa sede?">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-center text-muted py-4">Nessuna sede presente.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="modal fade" id="modalSede" tabindex="-1" aria-hidden="true" aria-labelledby="modalSedeTitolo">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form method="POST" action="{{ route('sedi.save') }}">
                            @csrf
                            <input type="hidden" name="id" id="sede_id" value="{{ old('id') }}">
                            <div class="modal-header">
                                <h5 class="modal-title" id="modalSedeTitolo">Nuova sede</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                            </div>
                            <div class="modal-body">
                                <div class="row g-3">
                                    <div class="col-12">
                                        <label class="form-label" for="sede_nome">Nome *</label>
                                        <input type="text" class="form-control" id="sede_nome" name="nome" required value="{{ old('nome') }}">
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="sede_indirizzo">Indirizzo</label>
                                        <input type="text" class="form-control" id="sede_indirizzo" name="indirizzo" value="{{ old('indirizzo') }}">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label" for="sede_citta">Città</label>
                                        <input type="text" class="form-control" id="sede_citta" name="citta" data-indirizzo="citta" data-indirizzi-url="{{ url('indirizzi') }}" value="{{ old('citta') }}">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label" for="sede_provincia">Provincia</label>
                                        <input type="text" class="form-control" id="sede_provincia" name="provincia" data-indirizzo="provincia" data-indirizzi-url="{{ url('indirizzi') }}" maxlength="2" value="{{ old('provincia') }}">
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label" for="sede_cap">CAP</label>
                                        <input type="text" class="form-control" id="sede_cap" name="cap" data-indirizzo="cap" data-indirizzi-url="{{ url('indirizzi') }}" maxlength="5" value="{{ old('cap') }}">
                                    </div>
                                    <div class="col-12">
                                        <label class="form-label" for="sede_responsabile">Responsabile</label>
                                        <input type="text" class="form-control" id="sede_responsabile" name="responsabile" value="{{ old('responsabile') }}">
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annulla</button>
                                <button type="submit" class="btn btn-primary">Salva sede</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @endif

        {{-- ============ TESSERAMENTO ============ --}}
        @if ($section === 'tesseramento')
            <div class="card">
                <div class="card-header"><i class="bi bi-credit-card-2-front me-2"></i>Tesseramento</div>
                <div class="card-body">
                    <form method="POST" action="{{ route('configurazioni.tesseramento') }}">
                        @csrf
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label" for="cfg_scadenza">Tipo scadenza default</label>
                                @php
                                    $asdTesseramento = $associazione->asd();
                                    $annoSocialeCfg = \App\Services\Tessere\AnnoSociale::per($associazione);
                                @endphp
                                <select class="form-select" id="cfg_scadenza" name="tipo_scadenza_default">
                                    <option value="solare" @selected(old('tipo_scadenza_default', $associazione->tesseramento()->tipo_scadenza_default) === 'solare')>Anno Solare (31 Dicembre)</option>
                                    <option value="annuale" @selected(old('tipo_scadenza_default', $associazione->tesseramento()->tipo_scadenza_default) === 'annuale')>Annuale (365 giorni da iscrizione)</option>
                                    <option value="sociale" @selected(old('tipo_scadenza_default', $associazione->tesseramento()->tipo_scadenza_default) === 'sociale')>Anno sociale (con la data di inizio scelta qui sotto)</option>
                                    {{-- Stagione sportiva: solo in modalità ASD/SSD (issue #83) --}}
                                    @if ($associazione->stagioneSceglibile())
                                        <option value="stagione" @selected(old('tipo_scadenza_default', $associazione->tesseramento()->tipo_scadenza_default) === 'stagione')>Stagione sportiva (dal 1° {{ \App\Settings\AsdSettings::MESI[$asdTesseramento->mese_inizio_stagione] }}){{ $asdTesseramento->attiva ? '' : ' — vale con la modalità ASD/SSD attiva' }}</option>
                                    @endif
                                </select>
                                @if ($asdTesseramento->attiva)
                                    <div class="form-text">
                                        Con la stagione sportiva tessere e quote valgono per la stagione (es. {{ $annoSocialeCfg->stagionale() && ! $annoSocialeCfg->sociale() ? $annoSocialeCfg->etichetta($annoSocialeCfg->corrente()) : (\App\Support\OraItaliana::oggi()->year).'/'.substr((string) (\App\Support\OraItaliana::oggi()->year + 1), -2) }})
                                        e scadono l'ultimo giorno prima della stagione successiva. Il mese di inizio si cambia nella sezione Modalità ASD/SSD.
                                    </div>
                                @elseif ($associazione->tesseramento()->tipo_scadenza_default === 'stagione')
                                    <div class="form-text text-warning">La stagione sportiva vale solo con la modalità ASD/SSD attiva: finché è spenta le nuove tessere scadono il 31 dicembre.</div>
                                @endif
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="cfg_giorni">Giorni di preavviso notifiche scadenza</label>
                                <input type="number" class="form-control" id="cfg_giorni" name="giorni_notifica_scadenza" min="1" max="365"
                                       value="{{ old('giorni_notifica_scadenza', $associazione->tesseramento()->giorni_notifica_scadenza) }}">
                            </div>
                            <fieldset class="col-12" aria-describedby="cfg_inizio_aiuto">
                                <legend class="form-label fs-6 mb-2">L'anno sociale comincia il</legend>
                                <div class="row g-2">
                                    <div class="col-4 col-md-2">
                                        <label class="form-label small" for="cfg_inizio_giorno">Giorno</label>
                                        <input type="number" class="form-control @error('anno_sociale_giorno') is-invalid @enderror" id="cfg_inizio_giorno" name="anno_sociale_giorno" min="1" max="31"
                                               value="{{ old('anno_sociale_giorno', $associazione->tesseramento()->anno_sociale_giorno) }}" @error('anno_sociale_giorno') aria-describedby="cfg_inizio_errore" @enderror>
                                    </div>
                                    <div class="col-8 col-md-4">
                                        <label class="form-label small" for="cfg_inizio_mese">Mese</label>
                                        <select class="form-select @error('anno_sociale_mese') is-invalid @enderror" id="cfg_inizio_mese" name="anno_sociale_mese">
                                            @foreach (\App\Settings\AsdSettings::MESI as $numero => $mese)
                                                <option value="{{ $numero }}" @selected((int) old('anno_sociale_mese', $associazione->tesseramento()->anno_sociale_mese) === $numero)>{{ $mese }}</option>
                                            @endforeach
                                        </select>
                                        @error('anno_sociale_mese')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                                @error('anno_sociale_giorno')<div class="text-danger small mt-1" id="cfg_inizio_errore">{{ $message }}</div>@enderror
                                <div class="form-text" id="cfg_inizio_aiuto">
                                    Conta solo con «Anno sociale». Tessere e quote valgono dal giorno scelto al giorno prima dell'anno dopo, e l'anno si scrive per esteso: con il 15 ottobre, «2026/2027» va dal 15/10/2026 al 14/10/2027.
                                    Le ricevute si numerano con l'anno del pagamento. L'esercizio contabile non cambia.
                                    Se ci sono già quote o tessere, conviene cambiare tra il giorno di inizio e il 31 dicembre: in quei mesi l'anno solare e l'anno sociale hanno lo stesso numero.
                                </div>
                            </fieldset>
                            {{-- Termini di pagamento dello statuto (#286) --}}
                            <fieldset class="col-12" aria-describedby="cfg_termini_aiuto">
                                <legend class="form-label fs-6 mb-2">Entro quando si paga la quota associativa</legend>
                                <div class="row g-2">
                                    <div class="col-12 col-md-6">
                                        <label class="form-label small" for="cfg_quota_ammissione">Nuovi soci: giorni dalla delibera (0 = fine dell'anno)</label>
                                        <input type="number" class="form-control @error('quota_giorni_ammissione') is-invalid @enderror" id="cfg_quota_ammissione" name="quota_giorni_ammissione" min="0" max="365" required
                                               value="{{ old('quota_giorni_ammissione', $associazione->tesseramento()->quota_giorni_ammissione) }}">
                                        @error('quota_giorni_ammissione')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                    </div>
                                    <div class="col-4 col-md-2">
                                        <label class="form-label small" for="cfg_quota_giorno">Rinnovi: giorno</label>
                                        <input type="number" class="form-control @error('quota_rinnovo_giorno') is-invalid @enderror" id="cfg_quota_giorno" name="quota_rinnovo_giorno" min="1" max="31"
                                               value="{{ old('quota_rinnovo_giorno', $associazione->tesseramento()->quota_rinnovo_giorno) }}">
                                        @error('quota_rinnovo_giorno')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                    </div>
                                    <div class="col-8 col-md-4">
                                        <label class="form-label small" for="cfg_quota_mese">Rinnovi: mese</label>
                                        <select class="form-select @error('quota_rinnovo_mese') is-invalid @enderror" id="cfg_quota_mese" name="quota_rinnovo_mese">
                                            <option value="">Fine dell'anno</option>
                                            @foreach (\App\Settings\AsdSettings::MESI as $numero => $mese)
                                                <option value="{{ $numero }}" @selected((int) old('quota_rinnovo_mese', $associazione->tesseramento()->quota_rinnovo_mese) === $numero)>{{ $mese }}</option>
                                            @endforeach
                                        </select>
                                        @error('quota_rinnovo_mese')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                                <div class="form-text" id="cfg_termini_aiuto">
                                    Vale per le quote create da adesso in poi: solleciti, scadenzario e morosità partono da questa data. Se cade in un giorno di chiusura slitta al primo giorno aperto.
                                    Chi rinnova dopo il giorno scelto ha gli stessi giorni di un nuovo socio. All'ammissione e in «Apertura anno» puoi sempre scrivere un'altra data.
                                </div>
                            </fieldset>
                        </div>
                        @if ($cambioAnno = session('cambio_anno'))
                            {{-- Prima di salvare un altro inizio dell'anno: che cosa vorranno dire quote e tessere già registrate (issue #220) --}}
                            <div class="alert alert-warning mt-3 mb-0" role="alert" data-cambio-anno>
                                <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Non è ancora salvato: controlla che cosa cambia</div>
                                @if ($cambioAnno['numero_diverso'])
                                    <p class="mb-2">Oggi, con la nuova data, l'anno in corso cambia numero: molte quote e tessere già registrate varrebbero per un periodo diverso da quello per cui sono state fatte. Conviene aspettare il giorno di inizio e cambiare entro il 31 dicembre.</p>
                                @endif
                                @include('struttura.configurazioni._anni-riepilogo', ['anni' => $cambioAnno['anni']])
                                @if (array_sum(array_column($cambioAnno['anni'], 'emesse_prima')) > 0)
                                    <p class="mb-2"><strong>Dopo il salvataggio dovrai scegliere per che anno valgono le tessere emesse prima dell'inizio.</strong> Finché non scegli, questi soci non si possono rinnovare, e dopo la scadenza restano senza una tessera valida.</p>
                                @endif
                                <p class="mb-0">Quote e tessere non si modificano da sole. Dopo il salvataggio potrai prolungare le tessere che finiscono prima dell'anno.</p>
                            </div>
                            <input type="hidden" name="conferma_inizio" value="{{ $cambioAnno['conferma'] }}">
                        @endif
                        <button class="btn btn-primary mt-3" type="submit">{{ $cambioAnno ? 'Ho controllato, salva' : 'Salva tesseramento' }}</button>
                        @if ($cambioAnno)
                            <a class="btn btn-outline-secondary mt-3" href="{{ route('configurazioni.index', ['section' => 'tesseramento']) }}">Annulla</a>
                        @endif
                    </form>
                    @if ($annoSocialeCfg->sociale() && ! $cambioAnno)
                        @php
                            $anniSociali = app(\App\Services\Asd\ProlungaTessereStagione::class)->riepilogo($associazione, $annoSocialeCfg);
                        @endphp
                        <div class="mt-4" data-anni-sociali>
                            <h3 class="h6">Quote e tessere registrate</h3>
                            @include('struttura.configurazioni._anni-riepilogo', ['anni' => $anniSociali])
                            @include('struttura.configurazioni._emesse-prima', ['anni' => $anniSociali, 'annoSociale' => $annoSocialeCfg])
                        </div>
                    @endif
                    @includeWhen(! $cambioAnno, 'struttura.configurazioni._avviso-stagione')
                </div>
            </div>
        @endif

        {{-- ============ TEMPLATE EMAIL SCADENZA ============ --}}
        @if ($section === 'template-email')
            <div class="card">
                <div class="card-header"><i class="bi bi-envelope me-2"></i>Template email scadenza</div>
                <div class="card-body">
                    <form method="POST" action="{{ route('configurazioni.template-email') }}">
                        @csrf
                        <div class="mb-2">
                            <textarea class="form-control" name="template_email_scadenza" rows="6"
                                      placeholder="Ciao {NOME_SOCIO}, ti ricordiamo che la tua quota scade il {DATA_SCADENZA}.">{{ old('template_email_scadenza', $associazione->tesseramento()->template_email_scadenza) }}</textarea>
                        </div>
                        <p class="text-muted small">
                            Placeholder disponibili: <code>{NOME_SOCIO}</code>, <code>{COGNOME_SOCIO}</code>, <code>{DATA_SCADENZA}</code>, <code>{IMPORTO_QUOTA}</code>
                        </p>
                        <button class="btn btn-primary" type="submit">Salva template</button>
                    </form>
                </div>
            </div>
        @endif

        {{-- ============ PRIVACY POLICY ============ --}}
        @if ($section === 'privacy')
            <div class="card">
                <div class="card-header"><i class="bi bi-shield-check me-2"></i>Privacy Policy</div>
                <div class="card-body">
                    <p class="text-muted small">
                        Il testo viene mostrato sulla pagina pubblica
                        <a href="{{ route('privacy-policy.show', ['associazione' => $associazione->id]) }}" target="_blank" rel="noopener">privacy policy</a>
                        e linkato dai moduli di pre-iscrizione e iscrizione. L'HTML viene sanitizzato al salvataggio
                        (consentiti: titoli, grassetti, liste, link, tabelle).
                    </p>
                    @if (blank($associazione->privacy_policy_html))
                        <div class="alert alert-info small">
                            <i class="bi bi-info-circle me-1"></i>Finché non scrivi un testo, la pagina pubblica mostra un'<strong>informativa predefinita</strong> compilata con i dati dell'associazione e i consensi dei moduli. Puoi inserirla qui sotto come base e adattarla.
                        </div>
                    @endif
                    <form method="POST" action="{{ route('configurazioni.privacy-policy') }}">
                        @csrf
                        <textarea class="form-control" name="privacy_policy_html" id="privacy_policy_html" rows="14">{{ old('privacy_policy_html', $associazione->privacy_policy_html) }}</textarea>
                        <template id="informativaPredefinita">@include('privacy.informativa-predefinita', ['associazione' => $associazione])</template>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <button class="btn btn-primary" type="submit">Salva privacy policy</button>
                            <button class="btn btn-outline-secondary" type="button" id="btnInformativaPredefinita">
                                <i class="bi bi-file-earmark-text me-1"></i>Inserisci il modello predefinito
                            </button>
                        </div>
                    </form>
                    <script @cspNonce>
                        document.getElementById('btnInformativaPredefinita')?.addEventListener('click', function () {
                            var area = document.getElementById('privacy_policy_html');
                            if (area.value.trim() !== '' && ! confirm('Sostituire il testo attuale con il modello predefinito?')) return;
                            area.value = document.getElementById('informativaPredefinita').innerHTML.trim();
                        });
                    </script>
                </div>
            </div>
        @endif

        {{-- ============ CAMPI OBBLIGATORI ============ --}}
        @if ($section === 'campi-obbligatori')
            <div class="card">
                <div class="card-header"><i class="bi bi-ui-checks me-2"></i>Campi obbligatori</div>
                <div class="card-body">
                    <form method="POST" action="{{ route('configurazioni.campi-obbligatori') }}">
                        @csrf
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                    <tr>
                                        <th>Campo</th>
                                        <th class="text-center">Backend</th>
                                        <th class="text-center">Pre-iscrizione</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach (['nome' => 'Nome', 'cognome' => 'Cognome', 'email' => 'Email'] as $campo => $label)
                                        <tr class="table-light">
                                            <td>{{ $label }}</td>
                                            <td class="text-center"><span class="badge bg-secondary">Sempre</span></td>
                                            <td class="text-center"><span class="badge bg-secondary">Sempre</span></td>
                                        </tr>
                                    @endforeach
                                    @foreach ($backendFields as $campo)
                                        <tr>
                                            <td>{{ $labels[$campo] ?? $campo }}</td>
                                            <td class="text-center">
                                                <input class="form-check-input" type="checkbox" name="required_backend[{{ $campo }}]" value="1"
                                                       @checked($requiredConfig['backend'][$campo] ?? false)>
                                            </td>
                                            <td class="text-center">
                                                @if (! in_array($campo, $preiscrizioneFields, true))
                                                    <span class="badge bg-light text-muted border">N/A</span>
                                                @elseif ($campo === 'privacy_consenso')
                                                    <span class="badge bg-success">GDPR</span>
                                                    <input type="hidden" name="required_preiscrizione[privacy_consenso]" value="1">
                                                @else
                                                    <input class="form-check-input" type="checkbox" name="required_preiscrizione[{{ $campo }}]" value="1"
                                                           @checked($requiredConfig['preiscrizione'][$campo] ?? false)>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                    @if ($campiPersonalizzati->isNotEmpty())
                                        <tr class="table-light"><td colspan="3"><strong>Campi personalizzati</strong></td></tr>
                                        @foreach ($campiPersonalizzati as $campo)
                                            <tr>
                                                <td>{{ $campo->nome_campo }} <small class="text-muted">({{ $campo->tipo_campo }})</small></td>
                                                <td class="text-center">
                                                    <input class="form-check-input" type="checkbox" name="required_custom_backend[]" value="{{ $campo->id }}"
                                                           @checked($campo->obbligatorio)>
                                                </td>
                                                <td class="text-center">
                                                    <input class="form-check-input" type="checkbox" name="required_custom_preiscrizione[]" value="{{ $campo->id }}"
                                                           @checked($campo->obbligatorio_preiscrizione)>
                                                </td>
                                            </tr>
                                        @endforeach
                                    @endif
                                </tbody>
                            </table>
                        </div>
                        <button class="btn btn-primary" type="submit">Salva configurazione</button>
                    </form>
                </div>
            </div>
        @endif

        {{-- ============ TEMPLATE TESSERA ============ --}}
        @if ($section === 'tessera-template')
            <div class="card">
                <div class="card-header"><i class="bi bi-postcard me-2"></i>Template tessera per tipo socio</div>
                <div class="card-body">
                    <form method="GET" action="{{ route('configurazioni.index') }}" class="mb-3">
                        <input type="hidden" name="section" value="tessera-template">
                        <label class="form-label" for="tipo_id_sel">Tipo socio</label>
                        <select class="form-select" id="tipo_id_sel" name="tipo_id" data-invio-automatico>
                            <option value="">Template default (tutti i tipi)</option>
                            @foreach ($tipiSocio as $tipo)
                                <option value="{{ $tipo->id }}" @selected($tipoSelezionato === $tipo->id)>{{ $tipo->nome }}</option>
                            @endforeach
                        </select>
                    </form>
                    <form method="POST" action="{{ route('configurazioni.tessera-template') }}">
                        @csrf
                        <input type="hidden" name="tipo_id" value="{{ $tipoSelezionato }}">
                        <textarea class="form-control" name="contenuto" rows="6" required
                                  placeholder="Il/La sottoscritto/a {NOME_COMPLETO}, tessera n. {NUMERO_TESSERA}, è iscritto/a all'associazione {ASSOCIAZIONE_NOME} per l'anno {ANNO_VALIDITA}.">{{ old('contenuto', $tesseraTemplate?->contenuto) }}</textarea>
                        <p class="text-muted small mt-2">
                            Placeholder: <code>{ASSOCIAZIONE_NOME}</code> <code>{ASSOCIAZIONE_CODICE_FISCALE}</code> <code>{ASSOCIAZIONE_INDIRIZZO}</code>
                            <code>{NOME}</code> <code>{COGNOME}</code> <code>{NOME_COMPLETO}</code> <code>{NUMERO_SOCIO}</code> <code>{TIPO_SOCIO}</code>
                            <code>{CATEGORIA_SOCIO}</code> <code>{NUMERO_TESSERA}</code> <code>{ANNO_VALIDITA}</code> <code>{DATA_EMISSIONE}</code> <code>{DATA_SCADENZA}</code>
                        </p>
                        <button class="btn btn-primary" type="submit">Salva template</button>
                    </form>
                </div>
            </div>
        @endif

        {{-- ============ PAGAMENTI ONLINE ============ --}}
        @if ($section === 'pagamenti')
            <div class="card">
                <div class="card-header"><i class="bi bi-credit-card me-2"></i>Pagamenti online (Stripe / PayPal)</div>
                <div class="card-body">
                    <form method="POST" action="{{ route('configurazioni.pagamenti') }}">
                        @csrf
                        <h6 class="text-uppercase text-muted small">Stripe</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="stripe_enabled" name="stripe_enabled" value="1"
                                           @checked(old('stripe_enabled', $paymentSettings?->stripe_enabled))>
                                    <label class="form-check-label" for="stripe_enabled">Abilita Stripe</label>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="stripe_pk">Publishable key</label>
                                <input type="text" class="form-control" id="stripe_pk" name="stripe_publishable_key"
                                       value="{{ old('stripe_publishable_key', $paymentSettings?->stripe_publishable_key) }}">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="stripe_sk">Secret key</label>
                                <input type="password" class="form-control" id="stripe_sk" name="stripe_secret_key" autocomplete="off"
                                       placeholder="{{ $paymentSettings?->stripe_secret_key_encrypted ? '••••••••' : '' }}">
                                <div class="form-text">Vuoto = invariata.</div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="stripe_whs">Webhook secret</label>
                                <input type="password" class="form-control" id="stripe_whs" name="stripe_webhook_secret" autocomplete="off"
                                       placeholder="{{ $paymentSettings?->stripe_webhook_secret_encrypted ? '••••••••' : '' }}">
                                <div class="form-text">Vuoto = invariato.</div>
                            </div>
                        </div>

                        <h6 class="text-uppercase text-muted small">PayPal</h6>
                        <div class="row g-3 mb-4">
                            <div class="col-12">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="paypal_enabled" name="paypal_enabled" value="1"
                                           @checked(old('paypal_enabled', $paymentSettings?->paypal_enabled))>
                                    <label class="form-check-label" for="paypal_enabled">Abilita PayPal</label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="paypal_cid">Client ID</label>
                                <input type="text" class="form-control" id="paypal_cid" name="paypal_client_id"
                                       value="{{ old('paypal_client_id', $paymentSettings?->paypal_client_id) }}">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="paypal_cs">Client secret</label>
                                <input type="password" class="form-control" id="paypal_cs" name="paypal_client_secret" autocomplete="off"
                                       placeholder="{{ $paymentSettings?->paypal_client_secret_encrypted ? '••••••••' : '' }}">
                                <div class="form-text">Vuoto = invariato.</div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="paypal_mode">Modalità</label>
                                <select class="form-select" id="paypal_mode" name="paypal_mode">
                                    <option value="sandbox" @selected(old('paypal_mode', $paymentSettings?->paypal_mode ?? 'sandbox') === 'sandbox')>Sandbox</option>
                                    <option value="live" @selected(old('paypal_mode', $paymentSettings?->paypal_mode) === 'live')>Live</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="paypal_whid">Webhook ID <span class="text-danger" title="Obbligatorio se PayPal è abilitato">*</span></label>
                                <input type="text" class="form-control @error('paypal_webhook_id') is-invalid @enderror" id="paypal_whid" name="paypal_webhook_id"
                                       value="{{ old('paypal_webhook_id', $paymentSettings?->paypal_webhook_id) }}">
                                @error('paypal_webhook_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-text">Obbligatorio se PayPal è abilitato: serve a verificare la firma dei webhook.</div>
                            </div>
                        </div>

                        <h6 class="text-uppercase text-muted small">Generali</h6>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <div class="form-check form-switch mt-2">
                                    <input class="form-check-input" type="checkbox" id="auto_attivazione" name="auto_attivazione_pagamento" value="1"
                                           @checked(old('auto_attivazione_pagamento', $paymentSettings?->auto_attivazione_pagamento ?? true))>
                                    <label class="form-check-label" for="auto_attivazione">Attiva automaticamente il socio dopo il pagamento online</label>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="valuta">Valuta</label>
                                <input type="text" class="form-control" id="valuta" name="valuta" maxlength="3"
                                       value="{{ old('valuta', $paymentSettings?->valuta ?? 'EUR') }}">
                            </div>
                        </div>
                        <button class="btn btn-primary" type="submit">Salva impostazioni pagamento</button>
                    </form>
                </div>
            </div>
        @endif

        {{-- ============ INVITA AL MINI-SITO (f.22) ============ --}}
        @if ($section === 'moduli')
            @include('struttura.configurazioni._moduli')
            @include('struttura.configurazioni._incorpora')
        @endif

        @if ($section === 'google-calendar')
            @include('struttura.configurazioni._google-calendar')
        @endif

        @if ($section === 'wallet')
            @include('struttura.configurazioni._wallet')
        @endif

        @if ($section === 'sms')
            @include('struttura.configurazioni._sms')
        @endif

        @if ($section === 'telegram')
            @include('struttura.configurazioni._telegram')
        @endif

        @if ($section === 'corsi')
            @include('struttura.configurazioni._corsi')
        @endif

        @if ($section === 'volontariato')
            @include('struttura.configurazioni._volontariato')
        @endif

        @if ($section === 'beneficiari')
            @include('struttura.configurazioni._beneficiari')
        @endif

        @if ($section === 'dettatura')
            @include('struttura.configurazioni._dettatura')
        @endif

        @if ($section === 'asd')
            @include('struttura.configurazioni._asd')
        @endif

        @if ($section === 'invito')
            @php
                $linkIscrizione = \Illuminate\Support\Facades\Route::has('pubblico.iscriviti')
                    ? route('pubblico.iscriviti', $associazione)
                    : url('/a/'.$associazione->slug.'/iscriviti');
                $qrUrl = \Illuminate\Support\Facades\Route::has('configurazioni.invito-qr')
                    ? route('configurazioni.invito-qr')
                    : null;
            @endphp
            <div class="card">
                <div class="card-header"><i class="bi bi-qr-code me-2"></i>Invita al tuo mini-sito</div>
                <div class="card-body">
                    @unless ($associazione->frontend_pubblico_attivo)
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            Il mini-sito pubblico non è attivo: il link e il QR funzioneranno solo dopo l'attivazione.
                        </div>
                    @endunless

                    <p class="text-muted">Condividi questo link (o il QR code) per portare le persone direttamente
                        al modulo di iscrizione del tuo mini-sito <code>/a/{{ $associazione->slug }}</code>.</p>

                    <label class="form-label" for="link_invito">Link di iscrizione</label>
                    <div class="input-group mb-3">
                        <input type="text" class="form-control" id="link_invito" readonly value="{{ $linkIscrizione }}">
                        <button class="btn btn-outline-primary" type="button" id="btnCopiaInvito"
                                data-copia-da="link_invito" data-copia-icona="bi bi-check-lg me-1" data-copia-feedback="Copiato!" data-copia-ripristina="2000">
                            <i class="bi bi-clipboard me-1"></i>Copia link
                        </button>
                    </div>

                    @if ($qrUrl)
                        <div class="row align-items-center">
                            <div class="col-auto">
                                <img src="{{ $qrUrl }}" alt="QR code iscrizione {{ $associazione->nome }}"
                                     class="border rounded p-2 bg-white" style="width: 180px; height: 180px;">
                            </div>
                            <div class="col">
                                <p class="mb-2 text-muted">Il QR punta a <code>{{ $linkIscrizione }}</code>: stampalo su volantini e locandine.</p>
                                <a href="{{ $qrUrl }}?download=1" class="btn btn-primary">
                                    <i class="bi bi-download me-1"></i>Scarica QR (PNG)
                                </a>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        @endif

        {{-- ============ COMUNICAZIONE (f.9 piano Gestione 2 — modulo comunicazione) ============ --}}
        @if ($section === 'comunicazione')
            @includeIf('comunicazione.configurazioni._comunicazione', ['associazione' => $associazione])
        @endif
    </div>
</div>
@endsection

@push('scripts')
<script @cspNonce>
document.addEventListener('DOMContentLoaded', function () {
    // Modale sede: precompila in modifica, pulisce in creazione
    var modalSede = document.getElementById('modalSede');
    if (modalSede) {
        modalSede.addEventListener('show.bs.modal', function (event) {
            var btn = event.relatedTarget;
            var campi = ['id', 'nome', 'indirizzo', 'citta', 'provincia', 'cap', 'responsabile'];
            var sede = (btn && btn.dataset.sede) ? JSON.parse(btn.dataset.sede) : null;
            document.getElementById('modalSedeTitolo').textContent = sede ? 'Modifica sede' : 'Nuova sede';
            campi.forEach(function (campo) {
                var input = document.getElementById('sede_' + (campo === 'id' ? 'id' : campo)) || document.getElementById('sede_' + campo);
                if (input) input.value = sede ? (sede[campo] || '') : '';
            });
        });
        @if ($errors->any() && $section === 'sedi')
            new bootstrap.Modal(modalSede).show();
        @endif
    }
});
</script>
@endpush

@push('scripts')
<script src="{{ asset('assets/js/indirizzo-comuni.js') }}" defer></script>
@endpush
