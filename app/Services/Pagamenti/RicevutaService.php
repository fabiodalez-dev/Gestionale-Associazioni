<?php

namespace App\Services\Pagamenti;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Services\Economia\EstrattoContoService;
use App\Services\Verifica\DocumentoVerificaService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Ricevute di pagamento quota (f.21 PIANO-VITA-SOCIALE): una sola
 * ricevuta per quota (unique a DB), numero progressivo per tenant e
 * anno (es. "12/2026") generato sotto lock, PDF dompdf con il layout
 * della ricevuta legacy + numerazione. All'emissione si salva l'istantanea
 * dell'intestatario e del pagamento, che il PDF stampa al posto dei dati
 * correnti (issue #20). Ogni ricevuta ha un codice di verifica pubblica
 * stampato con il QR sul PDF (issue #77).
 */
class RicevutaService
{
    public function __construct(private readonly DocumentoVerificaService $verifiche) {}

    /**
     * Emette (idempotente) la ricevuta per una quota pagata.
     * Ritorna null se la quota non risulta pagata; se la ricevuta esiste
     * già la restituisce senza duplicarla (anche in caso di race sul
     * vincolo unique).
     */
    public function emettiPerQuota(Quota $quota): ?Ricevuta
    {
        if (! $quota->isPagata()) {
            return null;
        }

        $esistente = Ricevuta::allTenants()->where('quota_id', $quota->id)->first();

        if ($esistente !== null) {
            return $esistente;
        }

        try {
            return DB::transaction(function () use ($quota): ?Ricevuta {
                // Quota riletta e bloccata: una riassegnazione o correzione
                // arrivata dopo il caricamento non lascia nella ricevuta un
                // intestatario o dei dati diversi da quelli della quota
                // Eliminata nel frattempo o non più pagata: nessuna ricevuta
                $quota = Quota::allTenants()->whereKey($quota->getKey())->lockForUpdate()->first();
                if ($quota === null || ! $quota->isPagata()) {
                    return null;
                }

                // Istantanea dell'intestatario e del pagamento al momento
                // dell'emissione (issue #20): una correzione successiva del
                // socio o della quota non cambia la ricevuta già emessa
                $socio = $this->socio($quota);
                $anno = (int) $quota->anno;

                // Progressivo per (associazione, anno) sotto lock:
                // evita numeri duplicati con webhook concorrenti
                $maxNumero = (int) (Ricevuta::allTenants()
                    ->where('associazione_id', $quota->associazione_id)
                    ->where('anno', $anno)
                    ->lockForUpdate()
                    ->max('numero') ?? 0);

                $ricevuta = Ricevuta::create([
                    'associazione_id' => $quota->associazione_id,
                    'quota_id' => $quota->id,
                    'numero' => $maxNumero + 1,
                    'anno' => $anno,
                    'importo' => $quota->importo,
                    'emessa_at' => now(),
                    'intestatario_nome' => $socio !== null ? (string) $socio->nome : null,
                    'intestatario_cognome' => $socio !== null ? (string) $socio->cognome : null,
                    'intestatario_codice_fiscale' => $socio?->codice_fiscale,
                    'numero_socio' => $socio?->numero_socio !== null ? (string) $socio->numero_socio : null,
                    'tipo_quota' => $quota->tipo,
                    'metodo_pagamento' => $quota->metodo_pagamento,
                    'data_pagamento' => $quota->data_pagamento?->toDateString(),
                    'riferimento_transazione' => $quota->gateway_transaction_id,
                ]);

                // Codice di verifica (#77) nella stessa transazione della ricevuta
                $this->verifiche->perRicevuta($ricevuta, $socio);

                return $ricevuta;
            });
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
     */
    public function emettiPerPrenotazione(Prenotazione $prenotazione): ?Ricevuta
    {
        if ($prenotazione->pagata_at === null || (float) $prenotazione->importo_totale <= 0) {
            return null;
        }

        $esistente = Ricevuta::allTenants()->where('prenotazione_id', $prenotazione->id)->first();

        if ($esistente !== null) {
            return $esistente;
        }

        try {
            return DB::transaction(function () use ($prenotazione): ?Ricevuta {
                $prenotazione = Prenotazione::query()->withoutGlobalScopes()->whereKey($prenotazione->getKey())->lockForUpdate()->first();
                if ($prenotazione === null || $prenotazione->pagata_at === null || (float) $prenotazione->importo_totale <= 0) {
                    return null;
                }

                $anno = (int) $prenotazione->pagata_at->year;
                $socioId = app(EstrattoContoService::class)->socioDellaPrenotazione($prenotazione);
                $socio = $socioId !== null ? Socio::query()->withoutGlobalScopes()->withTrashed()->find($socioId) : null;
                $account = Account::query()->withoutGlobalScopes()->find($prenotazione->account_id);
                $evento = Evento::query()->withoutGlobalScopes()->withTrashed()->find($prenotazione->evento_id);
                $posti = (int) $prenotazione->posti;

                $maxNumero = (int) (Ricevuta::allTenants()
                    ->where('associazione_id', $prenotazione->associazione_id)
                    ->where('anno', $anno)
                    ->lockForUpdate()
                    ->max('numero') ?? 0);

                $ricevuta = Ricevuta::create([
                    'associazione_id' => $prenotazione->associazione_id,
                    'prenotazione_id' => $prenotazione->id,
                    'socio_id' => $socio?->id,
                    'numero' => $maxNumero + 1,
                    'anno' => $anno,
                    'importo' => $prenotazione->importo_totale,
                    'emessa_at' => now(),
                    'intestatario_nome' => $socio !== null ? (string) $socio->nome : ($account?->nome !== null ? (string) $account->nome : null),
                    'intestatario_cognome' => $socio !== null ? (string) $socio->cognome : ($account?->cognome !== null ? (string) $account->cognome : null),
                    'intestatario_codice_fiscale' => $socio?->codice_fiscale,
                    'numero_socio' => $socio?->numero_socio !== null ? (string) $socio->numero_socio : null,
                    'tipo_quota' => mb_substr('Evento '.($evento !== null ? '«'.$evento->titolo.'» del '.$evento->data_evento->format('d/m/Y') : '')
                        ." — prenotazione {$prenotazione->codice}, {$posti} ".($posti === 1 ? 'posto' : 'posti'), 0, 100),
                    'metodo_pagamento' => $prenotazione->gateway,
                    'data_pagamento' => $prenotazione->pagata_at->toDateString(),
                    'riferimento_transazione' => $prenotazione->gateway_transaction_id,
                ]);

                // Codice di verifica (#77) nella stessa transazione, come per le quote
                $this->verifiche->perRicevuta($ricevuta, $socio);

                return $ricevuta;
            });
        } catch (UniqueConstraintViolationException) {
            return Ricevuta::allTenants()->where('prenotazione_id', $prenotazione->id)->first();
        }
    }

    /**
     * Contenuto binario del PDF della ricevuta numerata.
     */
    public function pdfContent(Ricevuta $ricevuta): string
    {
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
            'qrSvg' => $verifica !== null ? $this->verifiche->qrSvg($verifica) : null,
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
