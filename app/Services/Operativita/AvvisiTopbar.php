<?php

namespace App\Services\Operativita;

use App\Models\Appuntamento;
use App\Models\CandidaturaVolontario;
use App\Models\Cessazione;
use App\Models\PrenotazioneSpazio;
use App\Models\PrestitoAttrezzatura;
use App\Models\Quota;
use App\Models\RichiestaConsultazione;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaModificaDati;
use App\Models\RichiestaPrestito;
use App\Models\RichiestaRecesso;
use App\Models\RichiestaRegistrazione;
use App\Models\RichiestaSegreteria;
use App\Models\RimborsoPrenotazione;
use App\Models\RimborsoSpese;
use App\Models\Utente;
use App\Models\VerbaleFirmatario;
use App\Services\Rinnovi\TessereInScadenza;
use App\Support\OraItaliana;
use App\Support\PerimetroSedi;
use Illuminate\Support\Collection;

/**
 * Le cose «Da gestire» della campanella: ogni voce la vede solo chi può
 * agire, e il numero è quello dell'elenco che si apre. Le sedi le tagliano
 * gli scope dei modelli; dove lo scope non c'è, la policy esclude chi segue
 * solo alcune sedi.
 */
class AvvisiTopbar
{
    /** @var Collection<int, array{n: int, testo: string, icona: string, tono: string, url: string}> */
    private Collection $voci;

    /**
     * @param  bool  $conAssociazione  c'è un'associazione attiva e la persona può usarla
     * @return Collection<int, array{n: int, testo: string, icona: string, tono: string, url: string}>
     */
    public function per(Utente $utente, bool $conAssociazione): Collection
    {
        $this->voci = collect();

        if ($utente->isSuperAdmin()) {
            $this->voce(RichiestaRegistrazione::query()->daEsaminare()->count(), 'associazione chiede di iscriversi', 'associazioni chiedono di iscriversi', 'bi-buildings', 'tone-0', route('richieste-registrazione.index'));
        }
        if ($conAssociazione) {
            $this->dalSitoEDaiSoci($utente);
            $this->tessereEQuote($utente);
            $this->segreteria($utente);
            $this->rimborsi($utente);
            $this->spaziEVolontari($utente);
            $this->firme($utente);
        }

        return $this->voci;
    }

    private function dalSitoEDaiSoci(Utente $utente): void
    {
        if ($this->ha($utente, 'iscrizioni.view')) {
            $this->voce(RichiestaIscrizione::query()->inAttesa()->count(), 'richiesta di iscrizione da approvare', 'richieste di iscrizione da approvare', 'bi-person-plus', 'tone-2', route('richieste-iscrizione.index'));
        }
        if ($this->ha($utente, 'soci.view')) {
            $this->voce(RichiestaModificaDati::query()->inAttesa()->count(), 'modifica dati da verificare', 'modifiche dati da verificare', 'bi-person-lines-fill', 'tone-1', route('richieste-modifica-dati.index'));
        }
        if ($utente->can('create', Cessazione::class)) {
            $this->voce(RichiestaRecesso::query()->aperte()->whereHas('socio')->count(), 'recesso da registrare', 'recessi da registrare', 'bi-box-arrow-right', 'tone-danger', route('cessazioni.index'));
        }
        if ($utente->can('viewAny', RichiestaConsultazione::class) && $this->ha($utente, 'verbali.update')) {
            $this->voce(RichiestaConsultazione::query()->whereNull('chiusa_il')->count(), 'richiesta di vedere i libri sociali', 'richieste di vedere i libri sociali', 'bi-book', 'tone-3', route('consultazioni.index'));
        }
    }

    private function tessereEQuote(Utente $utente): void
    {
        if ($this->ha($utente, 'tessere.view')) {
            $associazione = TessereInScadenza::associazioneCorrente();
            $giorni = TessereInScadenza::giorni($associazione);
            $entro = ' in scadenza entro '.($giorni === 1 ? 'un giorno' : $giorni.' giorni');
            $this->voce(TessereInScadenza::soci($associazione), 'tessera'.$entro, 'tessere'.$entro, 'bi-hourglass-split', 'tone-3', $this->ha($utente, 'soci.view') ? TessereInScadenza::elenco() : route('campagna-rinnovi.index'));
        }
        if ($this->ha($utente, 'quote.view')) {
            $this->voce(Quota::query()->senzaCestinati()->whereNull('data_pagamento')->whereDate('data_scadenza', '<', OraItaliana::oggi())->count(), 'quota scaduta non pagata', 'quote scadute non pagate', 'bi-exclamation-triangle', 'tone-danger', route('quote.index', ['status' => Quota::STATO_SCADUTA]));
        }
    }

    private function segreteria(Utente $utente): void
    {
        if ($utente->can('viewAny', RichiestaSegreteria::class)) {
            $this->voce(RichiestaSegreteria::query()->where('da_rispondere', true)->count(), 'richiesta di un socio a cui rispondere', 'richieste dei soci a cui rispondere', 'bi-chat-left-text', 'tone-4', route('segreteria.index', ['filtro' => 'da_rispondere']));
            $this->voce(Appuntamento::query()->diOggi()->count(), 'appuntamento di oggi ancora da fare', 'appuntamenti di oggi ancora da fare', 'bi-calendar-check', 'tone-5', route('appuntamenti.index'));
        }
    }

    private function rimborsi(Utente $utente): void
    {
        if ($utente->can('viewAny', RimborsoSpese::class) && $this->ha($utente, 'economia.update')) {
            $this->voce(RimborsoSpese::query()->where('stato', RimborsoSpese::STATO_RICHIESTO)->count(), 'rimborso da approvare', 'rimborsi da approvare', 'bi-receipt', 'tone-2', route('rimborsi.index', ['stato' => RimborsoSpese::STATO_RICHIESTO]));
        }
        if ($utente->can('viewAny', RimborsoPrenotazione::class) && $this->ha($utente, 'economia.create')) {
            // Chi segue solo alcune sedi vede anche i rimborsi degli eventi di tutta l'associazione, ma non li può registrare
            $sedi = PerimetroSedi::sediDi($utente);
            $this->voce(RimborsoPrenotazione::query()->daFare()->when($sedi !== null, fn ($q) => $q->whereIn('sede_id', $sedi ?? []))->count(), 'prenotazione da rimborsare', 'prenotazioni da rimborsare', 'bi-arrow-counterclockwise', 'tone-3', route('rimborsi-eventi.index'));
        }
    }

    private function spaziEVolontari(Utente $utente): void
    {
        if ($utente->can('create', PrestitoAttrezzatura::class)) {
            // Come nella pagina: senza il bene, tolto dall'inventario, la richiesta non si vede
            $this->voce(RichiestaPrestito::query()->where('stato', RichiestaPrestito::ATTESA)->whereHas('attrezzatura')->count(), 'richiesta di prestito da valutare', 'richieste di prestito da valutare', 'bi-tools', 'tone-1', route('prestiti.richieste.index'));
        }
        if ($utente->can('viewAny', PrenotazioneSpazio::class) && $this->ha($utente, 'spazi.update')) {
            // Passata la data la pagina non la elenca più: resterebbe un avviso senza niente da aprire
            $this->voce(PrenotazioneSpazio::query()->where('stato', PrenotazioneSpazio::STATO_IN_APPROVAZIONE)->where('al', '>=', OraItaliana::adesso())->count(), 'prenotazione di uno spazio da approvare', 'prenotazioni di spazi da approvare', 'bi-door-open', 'tone-4', route('spazi.prenotazioni.index'));
        }
        if ($utente->can('viewAny', CandidaturaVolontario::class)) {
            $this->voce(CandidaturaVolontario::query()->where('stato', CandidaturaVolontario::NUOVA)->count(), 'nuova candidatura da volontario', 'nuove candidature da volontario', 'bi-heart', 'tone-5', route('volontari.candidature.index', ['stato' => CandidaturaVolontario::NUOVA]));
        }
    }

    /** I verbali che aspettano la firma di chi sta guardando: serve il link personale, non il permesso sui verbali. */
    private function firme(Utente $utente): void
    {
        $daFirmare = VerbaleFirmatario::query()->where('utente_id', $utente->id)->whereNull('firmato_at')
            ->where('invitato_il', '>', now()->subDays(VerbaleFirmatario::GIORNI_LINK))
            ->whereHas('verbale', fn ($q) => $q->withoutGlobalScopes()->whereNull('deleted_at'))
            ->orderBy('invitato_il')->orderBy('id')->get();

        $this->voce($daFirmare->count(), 'verbale da firmare', 'verbali da firmare', 'bi-pen', 'tone-0', $daFirmare->first()?->link() ?? '');
    }

    private function ha(Utente $utente, string $permesso): bool
    {
        return $utente->isSuperAdmin() || $utente->can($permesso);
    }

    private function voce(int $n, string $uno, string $tanti, string $icona, string $tono, string $url): void
    {
        if ($n > 0) {
            $this->voci->push(['n' => $n, 'testo' => $n === 1 ? $uno : $tanti, 'icona' => $icona, 'tono' => $tono, 'url' => $url]);
        }
    }
}
