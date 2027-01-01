<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\CompensoIstruttore;
use App\Models\Donazione;
use App\Models\Esercizio;
use App\Models\IncassoOnline;
use App\Models\InterventoAttrezzatura;
use App\Models\Movimento;
use App\Models\MovimentoRicorrente;
use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Services\Fatture\FattureService;
use App\Settings\AsdFiscoSettings;
use App\Support\OraItaliana;
use App\Support\RilanciaConflitti;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Prima nota (f.13 del piano "Gestione 2"): categorie di movimento
 * seedate per tenant al primo accesso e movimenti automatici generati
 * dai pagamenti (quota pagata, prenotazione incassata, donazione).
 *
 * I metodi *BestEffort sono pensati per essere agganciati ai flussi di
 * pagamento esistenti (PaymentService::onPaymentCompleted,
 * PrenotazioneService::onPagamentoCompletato) SENZA romperli: non
 * sollevano eccezioni (tranne un deadlock dentro la transazione di chi
 * chiama, vedi RilanciaConflitti) e sono idempotenti — l'unique a DB su
 * (origine_type, origine_id) garantisce al massimo un movimento per
 * origine anche su webhook replay o race.
 */
class PrimaNotaService
{
    use RilanciaConflitti;

    /** Categorie seedate per tenant al primo accesso (f.13). */
    public const CATEGORIE_DEFAULT = [
        ['nome' => 'Quote associative', 'tipo' => CategoriaMovimento::TIPO_ENTRATA],
        ['nome' => 'Eventi', 'tipo' => CategoriaMovimento::TIPO_ENTRATA],
        ['nome' => 'Donazioni', 'tipo' => CategoriaMovimento::TIPO_ENTRATA],
        ['nome' => self::CATEGORIA_ALTRE_ENTRATE, 'tipo' => CategoriaMovimento::TIPO_ENTRATA],
        ['nome' => 'Spese eventi', 'tipo' => CategoriaMovimento::TIPO_USCITA],
        ['nome' => 'Utenze e affitti', 'tipo' => CategoriaMovimento::TIPO_USCITA],
        ['nome' => 'Materiali e forniture', 'tipo' => CategoriaMovimento::TIPO_USCITA],
        ['nome' => 'Altre uscite', 'tipo' => CategoriaMovimento::TIPO_USCITA],
    ];

    public const CATEGORIA_QUOTE = 'Quote associative';

    public const CATEGORIA_ALTRE_ENTRATE = 'Altre entrate';

    /**
     * Quote di corsi, carnet e centri estivi (modalità ASD/SSD, issue #83).
     * Non è tra le categorie seedate: nasce al primo incasso di una di
     * queste quote, così chi non usa la modalità non la vede.
     */
    public const CATEGORIA_CORSI = 'Corsi e attività sportive';

    /** Spazi prenotati dai soci: come i corsi, nasce al primo incasso. */
    public const CATEGORIA_SPAZI = 'Uso degli spazi';

    /**
     * Compensi pagati agli istruttori (modalità ASD/SSD, fase 4). Come la
     * categoria dei corsi, nasce al primo pagamento.
     */
    public const CATEGORIA_COMPENSI = 'Compensi istruttori';

    public const CATEGORIA_EVENTI = 'Eventi';

    public const CATEGORIA_DONAZIONI = 'Donazioni';

    public const CATEGORIA_SEPA_RESTITUITI = 'Addebiti SEPA restituiti';

    public const CATEGORIA_RIMBORSI_DONAZIONI = 'Rimborsi donazioni';

    public const CATEGORIA_RIMBORSI_VOLONTARI = 'Rimborsi ai volontari';

    public const CATEGORIA_RIMBORSI_EVENTI = 'Rimborsi degli eventi';

    public const CATEGORIA_COMMISSIONI = 'Commissioni sui pagamenti online';

    /** Controlli e interventi: nasce alla prima uscita registrata. */
    public const CATEGORIA_ATTREZZATURE = 'Mezzi e attrezzature';

    /**
     * Categorie usate dai movimenti automatici, per tipo: non si rinominano
     * né si eliminano dalla gestione delle categorie (modalità ASD/SSD).
     *
     * @var array<string, list<string>>
     */
    public const CATEGORIE_AUTOMATICHE = [
        CategoriaMovimento::TIPO_ENTRATA => [self::CATEGORIA_QUOTE, self::CATEGORIA_CORSI, self::CATEGORIA_SPAZI, self::CATEGORIA_EVENTI, self::CATEGORIA_DONAZIONI, FattureService::CATEGORIA_ENTRATE, self::CATEGORIA_ALTRE_ENTRATE],
        CategoriaMovimento::TIPO_USCITA => [self::CATEGORIA_COMPENSI, FattureService::CATEGORIA_ENTRATE, self::CATEGORIA_SEPA_RESTITUITI, self::CATEGORIA_RIMBORSI_DONAZIONI, self::CATEGORIA_RIMBORSI_VOLONTARI, self::CATEGORIA_RIMBORSI_EVENTI, self::CATEGORIA_COMMISSIONI, self::CATEGORIA_ATTREZZATURE],
    ];

    /**
     * Natura e aliquota di una quota «Altro» creata a mano: quelle scelte per
     * «Altre entrate», così ricevuta e prima nota dicono la stessa cosa. Con la
     * modalità ASD/SSD spenta la quota non ne ha, e segue la categoria.
     *
     * @return array{natura: string|null, aliquota_iva: float|null}
     */
    public static function fiscoQuotaAMano(string $associazioneId, string $categoria): array
    {
        $altre = $categoria !== Quota::CATEGORIA_ALTRO || Associazione::query()->find($associazioneId)?->asd()->attiva !== true ? null
            : CategoriaMovimento::allTenants()->where('associazione_id', $associazioneId)->where('tipo', CategoriaMovimento::TIPO_ENTRATA)->where('nome', self::CATEGORIA_ALTRE_ENTRATE)->first();

        return match (true) {
            $altre === null || ! $altre->isCommerciale() => ['natura' => null, 'aliquota_iva' => null],
            // Esente o fuori campo: in ricevuta niente IVA
            filled($altre->natura_iva) => ['natura' => $altre->natura, 'aliquota_iva' => 0.0],
            default => ['natura' => $altre->natura, 'aliquota_iva' => $altre->aliquota_iva === null ? null : (float) $altre->aliquota_iva],
        };
    }

    /**
     * Seeding idempotente delle categorie del tenant: al primo accesso
     * (nessuna categoria presente) crea il set di default. Race-safe:
     * l'unique (associazione, nome, tipo) + catch assorbe i duplicati.
     */
    public function seedCategorie(string $associazioneId): void
    {
        $esistenti = CategoriaMovimento::allTenants()
            ->where('associazione_id', $associazioneId)
            ->exists();

        if ($esistenti) {
            return;
        }

        foreach (self::CATEGORIE_DEFAULT as $categoria) {
            try {
                CategoriaMovimento::allTenants()->firstOrCreate([
                    'associazione_id' => $associazioneId,
                    'nome' => $categoria['nome'],
                    'tipo' => $categoria['tipo'],
                ]);
            } catch (QueryException $e) {
                $this->rilanciaConflitto($e);
                // Già creata in concorrenza: ok
            }
        }
    }

    /**
     * Categoria del tenant per nome/tipo, creandola se assente
     * (i movimenti automatici non devono mai fallire per categoria mancante).
     */
    public function categoria(string $associazioneId, string $nome, string $tipo): ?CategoriaMovimento
    {
        try {
            $this->seedCategorie($associazioneId);

            return CategoriaMovimento::allTenants()->firstOrCreate([
                'associazione_id' => $associazioneId,
                'nome' => $nome,
                'tipo' => $tipo,
            ]);
        } catch (QueryException $e) {
            $this->rilanciaConflitto($e);

            return CategoriaMovimento::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('nome', $nome)
                ->where('tipo', $tipo)
                ->first();
        }
    }

    // ------------------------------------------------------------------
    // Hook automatici (idempotenti, best-effort)
    // ------------------------------------------------------------------

    /**
     * Quota pagata → movimento di entrata in prima nota (f.13).
     * Best-effort e idempotente: mai eccezioni, al massimo un movimento
     * per quota (unique su origine). No-op se la quota non risulta pagata.
     */
    public function registraIncassoQuotaBestEffort(string $quotaId): ?Movimento
    {
        try {
            /** @var Quota|null $quota */
            $quota = Quota::allTenants()->find($quotaId);

            if ($quota === null || $quota->data_pagamento === null) {
                return null;
            }

            $socio = $quota->socio()->withTrashed()->first();
            $nomeSocio = $socio !== null ? trim($socio->cognome.' '.$socio->nome) : null;

            return $this->creaMovimentoPerOrigine($quota, [
                'associazione_id' => $quota->associazione_id,
                'tipo' => Movimento::TIPO_ENTRATA,
                'importo' => (float) $quota->importo,
                'data' => $quota->data_pagamento->toDateString(),
                'pagamento_tardivo' => true,
                'categoria_id' => $this->categoria(
                    $quota->associazione_id,
                    match (true) {
                        $quota->isAssociativa() => self::CATEGORIA_QUOTE,
                        $quota->categoria === Quota::CATEGORIA_SPAZIO => self::CATEGORIA_SPAZI,
                        $quota->categoria === Quota::CATEGORIA_ALTRO => self::CATEGORIA_ALTRE_ENTRATE,
                        default => self::CATEGORIA_CORSI,
                    },
                    CategoriaMovimento::TIPO_ENTRATA,
                )?->id,
                'descrizione' => ($quota->isAssociativa() ? 'Quota '.$quota->annoScritto() : $quota->tipo)
                    .($nomeSocio !== null && $nomeSocio !== '' ? ' — '.$nomeSocio : ''),
                'metodo' => $quota->metodo_pagamento ?: $quota->gateway,
                // Natura fiscale della quota (corsi e piani, modalità ASD/SSD).
                // Con la modalità attiva una quota senza natura è istituzionale,
                // come sulla ricevuta: il report non deve seguire una categoria
                // commerciale che la ricevuta non applica. Spenta: segue la categoria
                'natura' => $quota->natura ?? (Associazione::query()->find($quota->associazione_id)?->asd()->attiva
                    ? AsdFiscoSettings::NATURA_ISTITUZIONALE
                    : null),
            ]);
        } catch (\Throwable $e) {
            $this->rilanciaConflitto($e);
            Log::warning('PrimaNotaService::registraIncassoQuotaBestEffort', [
                'quota_id' => $quotaId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Prenotazione incassata → movimento di entrata in prima nota (f.13).
     * Best-effort e idempotente come per le quote. No-op se non pagata
     * o a importo zero (eventi gratuiti).
     */
    public function registraIncassoPrenotazioneBestEffort(Prenotazione $prenotazione): ?Movimento
    {
        try {
            if ($prenotazione->pagata_at === null || (float) $prenotazione->importo_totale <= 0) {
                return null;
            }
            // Con acconto e saldo ogni versamento ha già il suo movimento
            if ($prenotazione->pagamenti()->withoutGlobalScopes()->exists()) {
                return null;
            }

            $evento = $prenotazione->evento()->withoutGlobalScope('associazione')->first();

            return $this->creaMovimentoPerOrigine($prenotazione, [
                'associazione_id' => $prenotazione->associazione_id,
                'tipo' => Movimento::TIPO_ENTRATA,
                'importo' => (float) $prenotazione->importo_totale,
                'data' => OraItaliana::di($prenotazione->pagata_at)->toDateString(),
                'pagamento_tardivo' => true,
                'categoria_id' => $this->categoria($prenotazione->associazione_id, self::CATEGORIA_EVENTI, CategoriaMovimento::TIPO_ENTRATA)?->id,
                'descrizione' => 'Prenotazione '.$prenotazione->codice.($evento !== null ? ' — '.$evento->titolo : ''),
                'metodo' => $prenotazione->gateway,
            ]);
        } catch (\Throwable $e) {
            $this->rilanciaConflitto($e);
            Log::warning('PrimaNotaService::registraIncassoPrenotazioneBestEffort', [
                'prenotazione_id' => $prenotazione->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /** Acconto o saldo versato → movimento di entrata, con la data in cui è stato pagato. */
    public function registraPagamentoPrenotazioneBestEffort(PagamentoPrenotazione $pagamento): ?Movimento
    {
        try {
            $prenotazione = $pagamento->prenotazione()->withoutGlobalScopes()->first();
            if ($pagamento->pagato_at === null || $prenotazione === null) {
                return null;
            }
            $evento = $prenotazione->evento()->withoutGlobalScopes()->first();

            return $this->creaMovimentoPerOrigine($pagamento, [
                'associazione_id' => $pagamento->associazione_id,
                'tipo' => Movimento::TIPO_ENTRATA,
                'importo' => (float) $pagamento->importo,
                'data' => OraItaliana::di($pagamento->pagato_at)->toDateString(),
                'pagamento_tardivo' => true,
                'categoria_id' => $this->categoria($pagamento->associazione_id, self::CATEGORIA_EVENTI, CategoriaMovimento::TIPO_ENTRATA)?->id,
                'descrizione' => ucfirst($pagamento->tipo).' prenotazione '.$prenotazione->codice.($evento !== null ? ' — '.$evento->titolo : ''),
                'metodo' => $pagamento->gateway,
            ]);
        } catch (\Throwable $e) {
            $this->rilanciaConflitto($e);
            Log::warning('PrimaNotaService::registraPagamentoPrenotazioneBestEffort', ['pagamento_id' => $pagamento->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Donazione pagata → movimento di entrata in prima nota (f.15).
     */
    public function registraDonazioneBestEffort(Donazione $donazione): ?Movimento
    {
        try {
            if (! $donazione->isPagata()) {
                return null;
            }

            return $this->creaMovimentoPerOrigine($donazione, [
                'associazione_id' => $donazione->associazione_id,
                'tipo' => Movimento::TIPO_ENTRATA,
                'importo' => (float) $donazione->importo,
                'data' => OraItaliana::di($donazione->pagata_at ?? now())->toDateString(),
                'pagamento_tardivo' => true,
                'categoria_id' => $this->categoria($donazione->associazione_id, self::CATEGORIA_DONAZIONI, CategoriaMovimento::TIPO_ENTRATA)?->id,
                'descrizione' => 'Donazione — '.$donazione->nomePubblico(),
                'metodo' => $donazione->gateway,
                'raccolta_id' => $donazione->raccolta_id,
            ]);
        } catch (\Throwable $e) {
            $this->rilanciaConflitto($e);
            Log::warning('PrimaNotaService::registraDonazioneBestEffort', [
                'donazione_id' => $donazione->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Compenso di un istruttore pagato → movimento di uscita in prima nota
     * (modalità ASD/SSD, fase 4). Non è best-effort: gira nella transazione
     * del pagamento (CompensiService), così pagamento e uscita nascono o
     * falliscono insieme. Idempotente come gli altri: al massimo un
     * movimento per compenso. No-op se il compenso non è pagato o è a zero.
     */
    public function registraPagamentoCompenso(CompensoIstruttore $compenso, ?string $registratoDa = null): ?Movimento
    {
        if ($compenso->data_pagamento === null || (float) $compenso->importo_totale <= 0) {
            return null;
        }

        $istruttore = $compenso->istruttore()->withoutGlobalScopes()->withTrashed()->first();
        $categoria = $this->categoria($compenso->associazione_id, self::CATEGORIA_COMPENSI, CategoriaMovimento::TIPO_USCITA);

        $movimento = $this->creaMovimentoPerOrigine($compenso, [
            'associazione_id' => $compenso->associazione_id,
            'tipo' => Movimento::TIPO_USCITA,
            'importo' => (float) $compenso->importo_totale,
            'data' => $compenso->data_pagamento->toDateString(),
            'categoria_id' => $categoria?->id,
            // Natura fiscale (fase 6): quella della categoria al momento del pagamento
            'natura' => $categoria !== null ? $categoria->natura : AsdFiscoSettings::NATURA_ISTITUZIONALE,
            'descrizione' => 'Compenso '.$compenso->periodo_dal->format('d/m/Y').' – '.$compenso->periodo_al->format('d/m/Y')
                .($istruttore !== null ? ' — '.$istruttore->nome_completo : ''),
            'metodo' => $compenso->metodo,
            'registrato_da' => $registratoDa,
        ]);

        // creaMovimentoPerOrigine assorbe gli errori dell'INSERT (pensata per
        // i webhook): qui null va bene solo se l'uscita esiste già. Altrimenti
        // l'errore risale e la transazione del pagamento annulla tutto.
        if ($movimento === null && ! Movimento::allTenants()
            ->where('origine_type', $compenso->getMorphClass())
            ->where('origine_id', $compenso->getKey())
            ->exists()) {
            throw new UscitaNonRegistrata('Uscita del compenso '.$compenso->getKey().' non registrata in prima nota.');
        }

        return $movimento;
    }

    /**
     * Movimento di un documento (fattura, rimborso…) pagato o incassato, da
     * chiamare nella stessa transazione che segna il documento. A differenza
     * degli incassi dei gateway non è best-effort: se il movimento non nasce
     * l'errore risale e il documento resta da pagare.
     *
     * @param  array{associazione_id: string, tipo: string, importo: float, data: string, categoria_id: string|null, descrizione: string, metodo: string|null, registrato_da?: string|null, natura?: string|null, pagamento_tardivo?: bool, conto_id?: string|null}  $attributi
     */
    public function registraDocumento(Model $origine, array $attributi): Movimento
    {
        return $this->creaMovimentoPerOrigine($origine, $attributi)
            ?? throw new UscitaNonRegistrata('Movimento di '.$origine->getMorphClass().' '.$origine->getKey().' non registrato in prima nota.');
    }

    /**
     * Movimento di una data ricorrente. Nasce come uno scritto a mano, quindi
     * poi si modifica e si elimina: conto, IVA ed esercizio chiuso li decide
     * il salvataggio.
     */
    public function registraRicorrente(MovimentoRicorrente $ricorrente, string $data, string $importo, ?string $metodo, ?string $registratoDa): Movimento
    {
        return Movimento::create([
            'associazione_id' => $ricorrente->associazione_id,
            'sede_id' => $ricorrente->sede_id,
            'tipo' => $ricorrente->tipo,
            'importo' => $importo,
            'data' => $data,
            'categoria_id' => $ricorrente->categoria_id,
            'natura' => $ricorrente->natura,
            'progetto_id' => $ricorrente->progetto_id,
            'descrizione' => $ricorrente->descrizione,
            'metodo' => $metodo,
            'conto_id' => $ricorrente->conto_id,
            'registrato_da' => $registratoDa,
        ]);
    }

    /** Toglie il movimento di un documento di cui si annulla il pagamento. */
    public function annullaDocumento(Model $origine): void
    {
        Movimento::allTenants()
            ->where('origine_type', $origine->getMorphClass())
            ->where('origine_id', $origine->getKey())
            ->get()->each->delete();
    }

    /**
     * Crea il movimento collegato all'origine se non esiste già.
     * Idempotenza a doppio livello: exists-check + unique DB
     * (origine_type, origine_id) con catch della violazione.
     *
     * @param  array{associazione_id: string, tipo: string, importo: float, data: string, categoria_id: string|null, descrizione: string, metodo: string|null, registrato_da?: string|null, natura?: string|null, pagamento_tardivo?: bool, conto_id?: string|null}  $attributi
     */
    protected function creaMovimentoPerOrigine(Model $origine, array $attributi): ?Movimento
    {
        $esiste = Movimento::allTenants()
            ->where('origine_type', $origine->getMorphClass())
            ->where('origine_id', $origine->getKey())
            ->exists();

        if ($esiste) {
            return null;
        }

        $tardivo = $attributi['pagamento_tardivo'] ?? false;
        unset($attributi['pagamento_tardivo']);
        $attributi = [...$attributi, 'sede_id' => $this->sedeDellOrigine($origine), 'origine_type' => $origine->getMorphClass(), 'origine_id' => $origine->getKey()];

        try {
            try {
                return Movimento::create($attributi);
            } catch (ValidationException $e) {
                // Esercizio chiuso, anche un attimo fa: solo il blocco del
                // movimento lo sa con certezza. Il denaro c'è, quindi si
                // registra oggi e la descrizione dice quando è avvenuto
                if (! $tardivo) {
                    throw $e;
                }

                return Movimento::create([
                    ...$attributi,
                    'descrizione' => Str::limit($attributi['descrizione'], 440, '…').' (pagamento del '.Carbon::parse($attributi['data'])->format('d/m/Y').', esercizio chiuso)',
                    'data' => now('Europe/Rome')->toDateString(),
                ]);
            }
        } catch (QueryException $e) {
            $this->rilanciaConflitto($e);

            // Race sul webhook replay: il movimento esiste già
            return null;
        }
    }

    /**
     * Sede del movimento automatico: quella del socio (quote), dell'evento
     * (prenotazioni) o dello spazio dell'attrezzatura, letta senza scope perché il pagamento può arrivare da
     * webhook o coda.
     */
    protected function sedeDellOrigine(Model $origine): ?string
    {
        if ($origine instanceof IncassoOnline) {
            return $origine->movimento()->withoutGlobalScopes()->value('sede_id');
        }
        if ($origine instanceof InterventoAttrezzatura) {
            return $origine->attrezzatura()->withoutGlobalScopes()->first()?->sedeId();
        }
        if ($origine instanceof PagamentoPrenotazione) {
            $origine = $origine->prenotazione()->withoutGlobalScopes()->first() ?? $origine;
        }
        foreach (['socio', 'evento'] as $relazione) {
            if (method_exists($origine, $relazione)) {
                $sede = $origine->{$relazione}()->withoutGlobalScopes()->value('sede_id');
                if ($sede !== null) {
                    return (string) $sede;
                }
            }
        }

        return null;
    }
}
