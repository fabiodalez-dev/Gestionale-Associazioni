<?php

namespace App\Services\Pagamenti;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\RicevutaCounter;
use App\Models\RimborsoPrenotazione;
use App\Models\Socio;
use App\Services\Asd\NotaFiscaleRicevuta;
use App\Services\Economia\EstrattoContoService;
use App\Services\Tessere\AnnoSociale;
use App\Services\Verifica\DocumentoVerificaService;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ricevute di pagamento quota (f.21 PIANO-VITA-SOCIALE): una sola
 * ricevuta per quota (unique a DB), numero progressivo per tenant e
 * anno (es. "12/2026") dalla riga contatore bloccata (ricevuta_counters,
 * una serie per quote e prenotazioni), PDF dompdf con il layout
 * della ricevuta legacy + numerazione. All'emissione si salva l'istantanea
 * dell'intestatario e del pagamento, che il PDF stampa al posto dei dati
 * correnti (issue #20). Ogni ricevuta ha un codice di verifica pubblica
 * stampato con il QR sul PDF (issue #77).
 *
 * Con il tesseramento a stagione sportiva (modalità ASD/SSD, fase 9) la
 * serie è quella dell'anno solare del pagamento, come per le prenotazioni:
 * la stagione della quota ("2026/27") resta nell'anno di riferimento.
 */
class RicevutaService
{
    /**
     * Tentativi della transazione di emissione: un deadlock (1213) o, su
     * MariaDB con innodb_snapshot_isolation, una riga cambiata dopo lo
     * snapshot (1020) annullano l'intera transazione, che si può ripetere da
     * capo senza effetti collaterali (Laravel ritenta solo la transazione
     * più esterna).
     */
    private const TENTATIVI = 3;

    public function __construct(
        private readonly DocumentoVerificaService $verifiche,
        private readonly NotaFiscaleRicevuta $fisco,
    ) {}

    /**
     * Emette (idempotente) la ricevuta per una quota pagata.
     * Ritorna null se la quota non risulta pagata; se la ricevuta esiste
     * già la restituisce senza duplicarla (anche in caso di race sul
     * vincolo unique).
     *
     * Con la modalità ASD/SSD attiva l'istantanea comprende anche i dati
     * fiscali (NotaFiscaleRicevuta) e chi ha pagato: $pagante è quello
     * indicato da chi registra l'incasso, altrimenti il tutore del socio
     * minorenne.
     *
     * @param  array{nome?: string|null, codice_fiscale?: string|null}|null  $pagante
     */
    public function emettiPerQuota(Quota $quota, ?array $pagante = null): ?Ricevuta
    {
        if (! $quota->isPagata()) {
            return null;
        }

        $esistente = Ricevuta::allTenants()->where('quota_id', $quota->id)->first();

        if ($esistente !== null) {
            return $esistente;
        }

        // Impostazioni lette una volta sola, prima della transazione (dentro,
        // prima del lock del contatore, sono ammesse solo letture bloccanti):
        // serie e dati fiscali decidono sulla stessa modalità ASD/SSD anche se
        // qualcuno la cambia mentre la ricevuta si emette
        $associazione = Associazione::query()->withoutGlobalScopes()->find($quota->associazione_id);
        $associazione?->asd();
        $associazione?->asdFisco();
        $annoSociale = AnnoSociale::per($associazione);

        try {
            return DB::transaction(function () use ($quota, $pagante, $annoSociale, $associazione): ?Ricevuta {
                // Quota riletta e bloccata: una riassegnazione o correzione
                // arrivata dopo il caricamento non lascia nella ricevuta un
                // intestatario o dei dati diversi da quelli della quota
                // Eliminata nel frattempo o non più pagata: nessuna ricevuta
                $quota = Quota::allTenants()->whereKey($quota->getKey())->lockForUpdate()->first();
                if ($quota === null || ! $quota->isPagata()) {
                    return null;
                }

                [$anno, $annoRiferimento] = $this->annoDellaSerie($quota, $annoSociale);

                // Pagante salvato con il pagamento, se chi emette non lo passa
                if ($pagante === null && filled($quota->pagante_nome)) {
                    $pagante = ['nome' => (string) $quota->pagante_nome, 'codice_fiscale' => $quota->pagante_codice_fiscale];
                }

                // Numero dal contatore bloccato subito dopo la quota, prima di
                // ogni lettura non bloccante della transazione
                $numero = $this->prossimoNumero($quota->associazione_id, $anno);

                // Istantanea dell'intestatario e del pagamento al momento
                // dell'emissione (issue #20): una correzione successiva del
                // socio o della quota non cambia la ricevuta già emessa
                $socio = $this->socio($quota);

                $ricevuta = Ricevuta::create([
                    'associazione_id' => $quota->associazione_id,
                    'quota_id' => $quota->id,
                    'numero' => $numero,
                    'anno' => $anno,
                    'anno_riferimento' => $annoRiferimento,
                    'importo' => $quota->importo,
                    'emessa_at' => now(),
                    // Socio dell'emissione (modalità ASD/SSD): la nota per la
                    // detrazione si completa con i suoi dati anche se poi la
                    // quota passa a un altro socio
                    'socio_id' => $associazione?->asd()->attiva ? $socio?->id : null,
                    'intestatario_nome' => $socio !== null ? (string) $socio->nome : null,
                    'intestatario_cognome' => $socio !== null ? (string) $socio->cognome : null,
                    'intestatario_codice_fiscale' => $socio?->codice_fiscale,
                    'numero_socio' => $socio?->numero_socio !== null ? (string) $socio->numero_socio : null,
                    'tipo_quota' => $quota->tipo,
                    'metodo_pagamento' => $quota->metodo_pagamento,
                    'data_pagamento' => $quota->data_pagamento?->toDateString(),
                    'riferimento_transazione' => $quota->gateway_transaction_id,
                    // Dati fiscali (modalità ASD/SSD, fase 6): vuoti con la modalità spenta
                    ...$this->fisco->perQuota($quota, $socio, $pagante, $associazione),
                ]);

                // Codice di verifica (#77) nella stessa transazione della ricevuta
                $this->verifiche->perRicevuta($ricevuta, $socio);

                return $ricevuta;
            }, self::TENTATIVI);
        } catch (UniqueConstraintViolationException) {
            // Race su quota_id unique: la ricevuta è stata emessa da
            // un processo concorrente, riusala
            return Ricevuta::allTenants()->where('quota_id', $quota->id)->first();
        }
    }

    /**
     * Emette (idempotente) la ricevuta per una prenotazione pagata di un
     * evento (issue #61): stessa numerazione delle quote, anno del
     * pagamento, intestatario il socio collegato all'account o, se manca,
     * l'account stesso. Null se la prenotazione non risulta pagata.
     *
     * Con acconto e saldo la ricevuta è di un singolo versamento: quello
     * indicato, altrimenti l'ultimo. Un versamento già rimborsato non ne
     * ottiene una nuova; quella già emessa resta, annullata.
     */
    public function emettiPerPrenotazione(Prenotazione $prenotazione, ?string $pagamentoId = null): ?Ricevuta
    {
        $parziali = $prenotazione->pagamenti()->withoutGlobalScopes()->get();
        $parziale = $pagamentoId !== null ? $parziali->find($pagamentoId) : $parziali->whereNotNull('pagato_at')->last();
        if ($parziali->isNotEmpty() || $pagamentoId !== null) {
            if ($parziale?->pagato_at === null) {
                return null;
            }
        } elseif ($prenotazione->pagata_at === null || (float) $prenotazione->importo_totale <= 0) {
            return null;
        }

        $origine = $parziale === null ? ['prenotazione_id' => $prenotazione->id] : ['pagamento_prenotazione_id' => $parziale->id];
        $esistente = Ricevuta::allTenants()->where($origine)->first();

        if ($esistente !== null) {
            return $esistente;
        }

        try {
            return DB::transaction(function () use ($prenotazione, $parziale, $origine): ?Ricevuta {
                $prenotazione = Prenotazione::query()->withoutGlobalScopes()->whereKey($prenotazione->getKey())->lockForUpdate()->first();
                if (RimborsoPrenotazione::fatto((string) array_values($origine)[0])) {
                    return null;
                }
                $pagataIl = OraItaliana::di($parziale->pagato_at ?? $prenotazione?->pagata_at);
                if ($prenotazione === null || $pagataIl === null || (float) $prenotazione->importo_totale <= 0) {
                    return null;
                }

                $anno = (int) $pagataIl->year;
                $numero = $this->prossimoNumero($prenotazione->associazione_id, $anno);

                $socioId = app(EstrattoContoService::class)->socioDellaPrenotazione($prenotazione);
                $socio = $socioId !== null ? Socio::query()->withoutGlobalScopes()->withTrashed()->find($socioId) : null;
                $account = Account::query()->withoutGlobalScopes()->find($prenotazione->account_id);
                $evento = Evento::query()->withoutGlobalScopes()->withTrashed()->find($prenotazione->evento_id);
                $posti = (int) $prenotazione->posti;

                $ricevuta = Ricevuta::create([
                    'associazione_id' => $prenotazione->associazione_id,
                    ...$origine,
                    'socio_id' => $socio?->id,
                    'numero' => $numero,
                    'anno' => $anno,
                    'importo' => $parziale->importo ?? $prenotazione->importo_totale,
                    'emessa_at' => now(),
                    'intestatario_nome' => $socio !== null ? (string) $socio->nome : ($account?->nome !== null ? (string) $account->nome : null),
                    'intestatario_cognome' => $socio !== null ? (string) $socio->cognome : ($account?->cognome !== null ? (string) $account->cognome : null),
                    'intestatario_codice_fiscale' => $socio?->codice_fiscale,
                    'numero_socio' => $socio?->numero_socio !== null ? (string) $socio->numero_socio : null,
                    'tipo_quota' => mb_substr(($parziale !== null ? ucfirst($parziale->tipo).' ' : '').'Evento '.($evento !== null ? '«'.$evento->titolo.'» del '.$evento->data_evento->format('d/m/Y') : '')
                        ." — prenotazione {$prenotazione->codice}, {$posti} ".($posti === 1 ? 'posto' : 'posti'), 0, 100),
                    'metodo_pagamento' => ($parziale ?? $prenotazione)->gateway,
                    'data_pagamento' => $pagataIl->toDateString(),
                    'riferimento_transazione' => ($parziale ?? $prenotazione)->gateway_transaction_id,
                ]);

                // Codice di verifica (#77) nella stessa transazione, come per le quote
                $this->verifiche->perRicevuta($ricevuta, $socio);

                return $ricevuta;
            }, self::TENTATIVI);
        } catch (UniqueConstraintViolationException) {
            return Ricevuta::allTenants()->where($origine)->first();
        }
    }

    /**
     * Emette (idempotente) la ricevuta di una donazione (#379): stessa
     * numerazione, anno del pagamento. Null se non è pagata, se è stata
     * restituita o se non si sa a chi intestarla. Una donazione anonima lo è
     * per il pubblico: la ricevuta ha il nome di chi l'ha fatta.
     */
    public function emettiPerDonazione(Donazione $donazione): ?Ricevuta
    {
        $esistente = Ricevuta::allTenants()->where('donazione_id', $donazione->id)->first();
        if ($esistente !== null) {
            return $esistente;
        }
        $testo = Associazione::query()->find($donazione->associazione_id)?->datiDonazioni()->testo_attestazione ?? '';

        try {
            return DB::transaction(function () use ($donazione, $testo): ?Ricevuta {
                $donazione = Donazione::allTenants()->lockForUpdate()->find($donazione->id);
                if ($donazione === null || ! $donazione->isPagata() || $donazione->pagata_at === null || $donazione->rimborsata_il !== null || blank($donazione->donatore_nome)) {
                    return null;
                }
                $pagataIl = OraItaliana::di($donazione->pagata_at);
                $anno = (int) $pagataIl->year;
                $numero = $this->prossimoNumero($donazione->associazione_id, $anno);
                $raccolta = $donazione->raccolta()->withoutGlobalScopes()->value('nome');

                $ricevuta = Ricevuta::create([
                    'associazione_id' => $donazione->associazione_id,
                    'donazione_id' => $donazione->id,
                    'numero' => $numero,
                    'anno' => $anno,
                    'importo' => $donazione->importo,
                    'emessa_at' => now(),
                    'intestatario_nome' => $donazione->donatore_nome,
                    'intestatario_codice_fiscale' => $donazione->donatore_codice_fiscale,
                    'tipo_quota' => mb_substr('Donazione'.($raccolta !== null ? ' per «'.$raccolta.'»' : ''), 0, 100),
                    'metodo_pagamento' => $donazione->gateway,
                    'data_pagamento' => $pagataIl->toDateString(),
                    'riferimento_transazione' => $donazione->transaction_id,
                    'nota_fiscale' => $donazione->isTracciabile() ? ($testo !== '' ? $testo : null) : 'Donazione in contanti, senza diritto a detrazione o deduzione.',
                    // Non quello delle quote, che la dice non valida ai fini fiscali
                    'piede' => $donazione->isTracciabile() ? 'Da conservare con la prova del pagamento (estratto conto, ricevuta della carta o del bonifico).' : '',
                ]);
                $this->verifiche->perRicevuta($ricevuta);

                return $ricevuta;
            }, self::TENTATIVI);
        } catch (UniqueConstraintViolationException) {
            return Ricevuta::allTenants()->where('donazione_id', $donazione->id)->first();
        }
    }

    /** Il codice fiscale che la segreteria ha completato dopo: solo se sulla ricevuta manca. */
    private function completaDonatore(Ricevuta $ricevuta): void
    {
        if ($ricevuta->donazione_id !== null && $ricevuta->intestatario_codice_fiscale === null) {
            $codice = Donazione::allTenants()->whereKey($ricevuta->donazione_id)->value('donatore_codice_fiscale');
            if ($codice !== null) {
                $ricevuta->update(['intestatario_codice_fiscale' => $codice]);
                $this->verifiche->aggiornaDonatore($ricevuta);
            }
        }
    }

    /**
     * Anno della serie di numerazione e anno di riferimento da stampare.
     * Senza stagione sportiva: l'anno della quota, come sempre (nessun
     * anno di riferimento a parte). Con la stagione: l'anno solare del
     * pagamento (o di oggi, se manca la data) e la stagione della quota.
     *
     * Usa solo la quota già bloccata e l'anno sociale letto prima della
     * transazione: nessuna query tra il lock della quota e il contatore.
     *
     * @return array{0: int, 1: ?string}
     */
    private function annoDellaSerie(Quota $quota, AnnoSociale $annoSociale): array
    {
        if (! $annoSociale->stagionale()) {
            return [(int) $quota->anno, null];
        }

        return [
            (int) ($quota->data_pagamento ?? OraItaliana::oggi())->year,
            $annoSociale->etichetta((int) $quota->anno),
        ];
    }

    /**
     * Prossimo numero della serie (associazione, anno), da chiamare dentro
     * la transazione di emissione subito dopo il lock della quota o della
     * prenotazione.
     *
     * La riga del contatore nasce o viene toccata con un upsert sul vincolo
     * unique e poi bloccata per chiave: pagamenti concorrenti si mettono in
     * coda sulla stessa riga invece di prendere gap lock sull'intervallo
     * delle ricevute (che andavano in deadlock). Prima del lock ci sono solo
     * operazioni bloccanti: su MariaDB con innodb_snapshot_isolation una
     * lettura normale fisserebbe lo snapshot e il lock di una riga
     * aggiornata nel frattempo fallirebbe con 1020.
     *
     * Contatore a zero (riga appena creata, serie mai numerata con il
     * contatore): riparte dal numero più alto già emesso; i numeri già
     * presenti (es. ricevute inserite a mano) vengono saltati.
     */
    private function prossimoNumero(string $associazioneId, int $anno): int
    {
        RicevutaCounter::query()->withoutGlobalScope('associazione')->upsert([[
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazioneId,
            'anno' => $anno,
            'ultimo_numero' => 0,
        ]], ['associazione_id', 'anno'], ['anno']);

        /** @var RicevutaCounter $contatore */
        $contatore = RicevutaCounter::query()
            ->withoutGlobalScope('associazione')
            ->where('associazione_id', $associazioneId)
            ->where('anno', $anno)
            ->lockForUpdate()
            ->firstOrFail();

        $serie = fn () => Ricevuta::allTenants()
            ->where('associazione_id', $associazioneId)
            ->where('anno', $anno);

        if ($contatore->ultimo_numero === 0) {
            $contatore->ultimo_numero = (int) ($serie()->max('numero') ?? 0);
        }

        do {
            $contatore->ultimo_numero++;
        } while ($serie()->where('numero', $contatore->ultimo_numero)->exists());

        $contatore->save();

        return $contatore->ultimo_numero;
    }

    /**
     * Contenuto binario del PDF della ricevuta numerata.
     */
    public function pdfContent(Ricevuta $ricevuta): string
    {
        // Nota per la detrazione in attesa di un codice fiscale (modalità
        // ASD/SSD): si completa ora se il dato è arrivato, altrimenti la
        // ricevuta si stampa senza la nota, mai con un codice fiscale vuoto
        $this->fisco->completaDetrazione($ricevuta);
        $this->completaDonatore($ricevuta);

        $quota = $this->quota($ricevuta);
        $socio = $this->socio($quota);

        // Codice di verifica (#77): creato al primo PDF per le ricevute
        // storiche; nessuno per le anteprime su modelli non salvati
        $verifica = $ricevuta->exists ? $this->verifiche->perRicevuta($ricevuta, $socio) : null;

        $pdf = Pdf::loadView('email-conferme.ricevuta-pdf', [
            'ricevuta' => $ricevuta,
            'quota' => $quota,
            // Le ricevute delle prenotazioni non hanno una quota
            'associazione' => $quota->associazione ?? Associazione::query()->find($ricevuta->associazione_id),
            'socio' => $socio,
            // Istantanea dell'emissione, dati correnti per le ricevute storiche
            'dati' => $ricevuta->datiStampa($quota, $socio),
            'verifica' => $verifica,
            'verificaUrl' => $verifica !== null ? $this->verifiche->url($verifica) : null,
            'qr' => $verifica !== null ? $this->verifiche->qrPdf($verifica) : null,
        ]);

        return (string) $pdf->output();
    }

    /**
     * Nome file standard del PDF, es. ricevuta-12-2026.pdf.
     */
    public function nomeFile(Ricevuta $ricevuta): string
    {
        return 'ricevuta-'.$ricevuta->numero.'-'.$ricevuta->anno.'.pdf';
    }

    /**
     * Quota della ricevuta senza scope tenant (worker fuori contesto);
     * usa la relation se già caricata (anteprime su modelli in memoria).
     */
    protected function quota(Ricevuta $ricevuta): ?Quota
    {
        if ($ricevuta->relationLoaded('quota')) {
            /** @var Quota|null */
            return $ricevuta->getRelation('quota');
        }

        return Quota::allTenants()->find($ricevuta->quota_id);
    }

    protected function socio(?Quota $quota): ?Socio
    {
        if ($quota === null) {
            return null;
        }

        if ($quota->relationLoaded('socio')) {
            /** @var Socio|null */
            return $quota->getRelation('socio');
        }

        return Socio::allTenants()->withTrashed()->find($quota->socio_id);
    }
}
