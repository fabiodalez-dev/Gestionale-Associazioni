<?php

namespace App\Services\Pagamenti;

use App\Models\Account;
use App\Models\AddebitoSepa;
use App\Models\PagamentoCumulativo;
use App\Models\PagamentoCumulativoRiga;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Services\Quote\CalcoloQuota;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Pagamento unico di più quote: chi può pagare cosa, importo fermato
 * all'avvio, checkout e bonifico. L'incasso online è in PaymentService.
 */
class PagamentiCumulativi
{
    /** Quote al massimo in un solo pagamento. */
    public const MASSIMO = 50;

    /** Un pagamento mai completato si toglie dopo questi giorni. */
    private const GIORNI_ABBANDONATO = 180;

    public function __construct(private readonly PaymentService $pagamenti) {}

    /**
     * Le stesse quote che questa persona può già pagare online una per una: le
     * sue e, dall'account, quelle dei minori con una tutela attiva oggi.
     *
     * @return Builder<Quota>
     */
    public function pagabili(Account|Socio $chi): Builder
    {
        $soci = $chi instanceof Socio ? [$chi->id] : Tutela::attivePer($chi)->pluck('socio_id')->push($chi->socio_id)->filter()->unique()->values()->all();

        return Quota::allTenants()->where('associazione_id', $chi->associazione_id)
            ->whereIn('socio_id', Socio::allTenants()->where('associazione_id', $chi->associazione_id)->whereIn('id', $soci)->select('id'))
            ->whereIn('categoria', PagamentoCumulativo::CATEGORIE)
            ->whereNull('data_pagamento')->where('importo', '>', 0)
            ->whereNotNull('payment_token')->where('payment_token_expires', '>', now())
            // In una distinta SEPA la banca può incassarle da un momento all'altro.
            // Senza whereNotNull un addebito di una quota eliminata nasconderebbe tutte le altre
            ->whereNotIn('id', AddebitoSepa::query()->withoutGlobalScopes()->where('associazione_id', $chi->associazione_id)->whereNotNull('quota_id')
                ->where('esito', AddebitoSepa::ESITO_IN_CORSO)->select('quota_id'));
    }

    /**
     * Allo sportello: le quote non pagate del socio e del suo nucleo che
     * l'operatore può vedere.
     *
     * @return Builder<Quota>
     */
    public static function daIncassare(Socio $socio): Builder
    {
        return Quota::query()->whereIn('categoria', PagamentoCumulativo::CATEGORIE)->whereNull('data_pagamento')->where('importo', '>', 0)
            ->whereIn('socio_id', Socio::query()->where(fn ($q) => $q->whereKey($socio->id)
                ->when($socio->nucleo_id !== null, fn ($n) => $n->orWhere('nucleo_id', $socio->nucleo_id)))->select('id'));
    }

    /**
     * Ferma scelta e importi. La stessa scelta fatta due volte riusa il
     * pagamento già pronto, così il codice del bonifico non cambia.
     *
     * @param  list<string>  $ids
     */
    public function prepara(Account|Socio $chi, array $ids): PagamentoCumulativo
    {
        $ids = array_values(array_unique($ids));

        return DB::transaction(function () use ($chi, $ids): PagamentoCumulativo {
            $quote = $this->pagabili($chi)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if (count($ids) < 2 || count($ids) > self::MASSIMO || $quote->count() !== count($ids)) {
                throw ValidationException::withMessages(['quote' => count($ids) < 2
                    ? __('Scegli almeno due quote. Per una sola usa «Paga ora».')
                    : __('Una delle quote scelte non si può più pagare qui. Controlla l\'elenco e riprova.')]);
            }
            $scelta = $quote->mapWithKeys(fn (Quota $q): array => [$q->id => (string) $q->importo])->all();
            $miei = $this->di($chi)->whereNull('incassato_il');
            foreach ((clone $miei)->with('righe')->latest()->limit(20)->get() as $pronto) {
                if ($pronto->righe->mapWithKeys(fn (PagamentoCumulativoRiga $r): array => [(string) $r->quota_id => (string) $r->importo])->all() == $scelta) {
                    return $pronto;
                }
            }
            $miei->where('created_at', '<', now()->subDays(self::GIORNI_ABBANDONATO))->delete();

            $pagamento = PagamentoCumulativo::allTenants()->create([
                'associazione_id' => $chi->associazione_id,
                'account_id' => $chi instanceof Account ? $chi->id : null,
                'socio_id' => $chi instanceof Socio ? $chi->id : null,
                'codice' => $this->codice($chi->associazione_id),
                'importo' => $quote->sum(fn (Quota $q): int => (int) round((float) $q->importo * 100)) / 100,
            ]);
            foreach ($quote as $posizione => $quota) {
                $pagamento->righe()->create([
                    'associazione_id' => $chi->associazione_id,
                    'quota_id' => $quota->id,
                    'socio_id' => $quota->socio_id,
                    'posizione' => $posizione + 1,
                    'descrizione' => mb_substr(($quota->tipo ?: 'Quota').' '.$quota->annoScritto(), 0, 150),
                    'importo' => $quota->importo,
                ]);
            }

            return $pagamento;
        });
    }

    /** @return Builder<PagamentoCumulativo> pagamenti avviati da questa persona */
    public function di(Account|Socio $chi): Builder
    {
        return PagamentoCumulativo::allTenants()->where('associazione_id', $chi->associazione_id)
            ->where($chi instanceof Socio ? 'socio_id' : 'account_id', $chi->id);
    }

    /** Vero se ogni quota si può ancora pagare, da questa persona e allo stesso importo. */
    public function valido(PagamentoCumulativo $pagamento, Account|Socio $chi): bool
    {
        $importi = $this->pagabili($chi)->whereIn('id', $pagamento->righe->pluck('quota_id')->filter())->pluck('importo', 'id');

        return $pagamento->incassato_il === null
            && $pagamento->righe->every(fn (PagamentoCumulativoRiga $r): bool => $r->quota_id !== null && (int) round((float) $importi->get($r->quota_id, 0) * 100) === $r->centesimi());
    }

    /**
     * Apre il pagamento sul gateway. Prima segna ogni quota come in corso di
     * pagamento: da lì un codice sconto non ne cambia più l'importo.
     */
    public function avvia(PagamentoCumulativo $pagamento, Account|Socio $chi, string $gateway, string $ritorno, string $annulla): ?string
    {
        $segni = [];
        $quote = Quota::allTenants()->whereIn('id', $pagamento->righe->pluck('quota_id')->filter())->orderBy('id')->get();
        foreach ($quote as $quota) {
            $segni[$quota->id] = CalcoloQuota::checkoutAperto($quota);
        }
        $url = ! in_array(null, $segni, true) && $this->valido($pagamento, $chi)
            ? $this->pagamenti->checkout($pagamento, $gateway, $ritorno, $annulla)
            : null;
        if ($url === null) {
            foreach ($quote as $quota) {
                if ($segni[$quota->id] !== null) {
                    CalcoloQuota::checkoutFallito($quota, $segni[$quota->id]);
                }
            }
        }

        return $url;
    }

    /**
     * Pagamento unico arrivato con un bonifico, da chiamare in una
     * transazione. Le quote nel frattempo pagate, annullate, eliminate o cambiate vanno
     * fra i pagamenti da verificare con la loro parte.
     *
     * @param  Utente|null  $utente  null con una chiave API, che ha già il suo permesso
     * @param  bool  $automatico  attiva anche chi aspettava solo di pagare
     */
    public function registraBonifico(PagamentoCumulativo $pagamento, string $data, ?Utente $utente, bool $automatico = false): void
    {
        $pagamento = PagamentoCumulativo::query()->lockForUpdate()->findOrFail($pagamento->id);
        if ($pagamento->incassato_il !== null) {
            throw ValidationException::withMessages(['riga' => 'Questo pagamento unico risulta già incassato.']);
        }
        // Le righe sono in ordine di quota: due incassi insieme si mettono in fila
        $quote = Quota::query()->conAnnullate()->whereIn('id', $pagamento->righe->pluck('quota_id')->filter())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($pagamento->righe->contains(fn (PagamentoCumulativoRiga $r): bool => $r->quota_id !== null && ! $quote->has($r->quota_id))) {
            throw ValidationException::withMessages(['riga' => 'Il pagamento unico comprende quote di sedi che non vedi: lo registra chi le vede tutte.']);
        }
        // Una quota annullata si vede, ma come una eliminata non si paga
        $quote = $quote->reject(fn (Quota $q): bool => $q->isAnnullata());
        Socio::query()->withoutGlobalScopes()->whereIn('id', $quote->pluck('socio_id'))->orderBy('id')->lockForUpdate()->get(['id']);
        $pagamento->update(['gateway' => 'bonifico', 'incassato_il' => now()]);
        foreach ($pagamento->righe as $riga) {
            $quota = $quote->get((string) $riga->quota_id);
            if ($utente !== null) {
                Gate::forUser($utente)->authorize('registraPagamento', $quota ?? new Quota);
            }
            $motivo = PaymentService::parteNonAccreditabile($quota, $riga);
            if ($motivo === null && $quota !== null) {
                $automatico ? $this->pagamenti->registraIncassoAutomatico($quota, 'bonifico', $data, $utente) : $this->pagamenti->registerOfflinePayment($quota, 'bonifico', $data, $utente);
                $riga->update(['esito' => PagamentoCumulativoRiga::PAGATA]);
            } else {
                $this->pagamenti->parteDaVerificare($riga, 'bonifico', null, (string) $motivo, $data, $utente?->id);
            }
        }
        $this->pagamenti->riepilogoPagamentoUnico($pagamento);
    }

    /** Come il codice delle quote, e mai uguale a uno di quelli. */
    private function codice(string $associazioneId): string
    {
        $alfabeto = Prenotazione::ALFABETO_CODICE;
        do {
            $codice = implode('', array_map(fn () => $alfabeto[random_int(0, strlen($alfabeto) - 1)], range(1, 8)));
        } while (PagamentoCumulativo::allTenants()->where('associazione_id', $associazioneId)->where('codice', $codice)->exists()
            || Quota::allTenants()->where('associazione_id', $associazioneId)->where('codice_pagamento', $codice)->exists());

        return $codice;
    }
}
