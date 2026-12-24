<?php

namespace App\Services\Asd;

use App\Models\Movimento;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Services\Quote\CalcoloQuota;
use App\Services\Tessere\AnnoSociale;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quote di corsi, carnet e centri estivi (modalità ASD/SSD, issue #83).
 * Mai associative: non emettono la tessera, non attivano il socio e non
 * contano per rinnovi, solleciti e assemblee (vedi Quota::CATEGORIA_*).
 * L'anno è quello sociale in corso (la stagione per le ASD a stagione).
 */
class QuoteAttivitaSportive
{
    /** Giorni concessi per il pagamento dalla creazione della quota. */
    public const GIORNI_PAGAMENTO = 30;

    public function crea(
        Socio $socio,
        string $categoria,
        float $importo,
        string $descrizione,
        Model $riferimento,
        ?int $anno = null,
        ?CarbonInterface $scadenza = null,
        ?string $natura = null,
        bool $riduzioni = true,
    ): Quota {
        if ($categoria === Quota::CATEGORIA_ASSOCIATIVA || ! array_key_exists($categoria, Quota::CATEGORIE)) {
            throw new \InvalidArgumentException("Categoria non valida per una quota di attività sportiva: {$categoria}");
        }

        $anno ??= AnnoSociale::delSocio($socio)->corrente();

        return Quota::query()->create([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'anno' => $anno,
            ...($riduzioni ? app(CalcoloQuota::class)->attributi($socio, round($importo, 2), $anno, $categoria) : ['importo' => round($importo, 2)]),
            'data_scadenza' => ($scadenza ?? today()->addDays(self::GIORNI_PAGAMENTO))->toDateString(),
            'stato' => Quota::STATO_DA_PAGARE,
            'tipo' => mb_substr($descrizione, 0, 100),
            'categoria' => $categoria,
            'riferimento_type' => $riferimento->getMorphClass(),
            'riferimento_id' => $riferimento->getKey(),
            // Natura fiscale del piano o del corso (fase 6), letta dalla ricevuta
            'natura' => $natura,
        ]);
    }

    /**
     * Toglie le quote non ancora pagate di $riferimento (iscrizione a un
     * corso, carnet) con la scadenza da oggi in poi: un ritiro o un annullo
     * non lascia da pagare quello che non si userà. Restano le quote pagate
     * (anche online, o con un movimento di prima nota o una ricevuta),
     * quelle già scadute, che il socio deve comunque, quelle con un
     * pagamento online forse in corso (pagamentoInCorso) e quelle per cui
     * $daTenere dice di sì (per un corso: il periodo è già cominciato). Le
     * quote non hanno uno stato "annullata" né la cancellazione logica: si
     * eliminano, come dall'elenco delle quote, rilette sotto lock (un
     * pagamento online concorrente blocca la stessa riga e non si perde).
     * Da chiamare dentro una transazione. Restituisce le quote eliminate.
     *
     * @param  (callable(Quota): bool)|null  $daTenere
     * @return Collection<int, Quota>
     */
    public function eliminaNonPagateFuture(Model $riferimento, ?callable $daTenere = null): Collection
    {
        return DB::transaction(function () use ($riferimento, $daTenere): Collection {
            $quote = Quota::query()->withoutGlobalScopes()
                ->where('riferimento_type', $riferimento->getMorphClass())
                ->where('riferimento_id', $riferimento->getKey())
                ->whereDate('data_scadenza', '>=', today()->toDateString())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->filter(fn (Quota $quota): bool => self::eliminabile($quota) && ($daTenere === null || ! $daTenere($quota)))
                ->sortBy(fn (Quota $quota): string => $quota->data_scadenza->toDateString().' '.$quota->id)
                ->values();

            foreach ($quote as $quota) {
                $quota->delete();
            }

            return $quote;
        });
    }

    /** Ore in cui un checkout aperto con il link può ancora concludersi dopo la scadenza del link. */
    public const ORE_CHECKOUT_DOPO_LINK = 24;

    /** Si può eliminare: non pagata e senza un pagamento online in corso. */
    public static function eliminabile(Quota $quota): bool
    {
        return self::nonPagata($quota) && ! self::pagamentoInCorso($quota);
    }

    /**
     * Il link di pagamento della quota è valido, o è scaduto da poco: il
     * checkout Stripe/PayPal si apre solo dal link e il gateway può
     * confermare il pagamento anche dopo (la sessione dura fino a un giorno).
     * Eliminare la quota adesso lascerebbe un incasso senza quota.
     */
    public static function pagamentoInCorso(Quota $quota): bool
    {
        if (blank($quota->payment_token)) {
            return false;
        }

        return $quota->payment_token_expires === null
            || $quota->payment_token_expires->gt(now()->subHours(self::ORE_CHECKOUT_DOPO_LINK));
    }

    /** Né pagata né toccata dalla contabilità (prima nota, ricevuta). */
    public static function nonPagata(Quota $quota): bool
    {
        if ($quota->data_pagamento !== null || $quota->stato === Quota::STATO_PAGATA || filled($quota->gateway_transaction_id)) {
            return false;
        }

        return ! Movimento::query()->withoutGlobalScopes()
            ->where('origine_type', $quota->getMorphClass())
            ->where('origine_id', $quota->getKey())
            ->exists()
            && ! Ricevuta::allTenants()->where('quota_id', $quota->getKey())->exists();
    }
}
