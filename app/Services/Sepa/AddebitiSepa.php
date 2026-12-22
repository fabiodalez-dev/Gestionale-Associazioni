<?php

namespace App\Services\Sepa;

use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\DistintaSepa;
use App\Models\MandatoSepa;
use App\Models\Quota;
use App\Models\Utente;
use App\Notifications\Quote\PreavvisoAddebitoNotification;
use App\Services\Pagamenti\PaymentService;
use App\Services\Pagamenti\QuotaGiaPagataException;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Addebito SEPA delle quote: scelta delle quote con un mandato valido,
 * distinta per la banca, esito dopo la data di addebito.
 */
class AddebitiSepa
{
    public function __construct(private readonly PaymentService $pagamenti) {}

    /**
     * Quote non pagate di soci con un mandato valido alla data, non già in
     * una distinta in corso.
     *
     * @return Collection<int, array{quota: Quota, mandato: MandatoSepa}>
     */
    public function addebitabili(CarbonInterface $data): Collection
    {
        $mandati = MandatoSepa::query()->whereNull('revocato_il')->orderBy('firmato_il')->get()
            ->filter(fn (MandatoSepa $m) => $m->isValido($data))->keyBy('socio_id');
        $inCorso = AddebitoSepa::query()->where('esito', AddebitoSepa::ESITO_IN_CORSO)->whereNotNull('quota_id')->select('quota_id');

        return Quota::query()->with('socio')->whereNull('data_pagamento')->where('importo', '>', 0)
            ->whereIn('socio_id', $mandati->keys())->whereNotIn('id', $inCorso)
            ->orderBy('data_scadenza')->get()
            ->filter(fn (Quota $q) => $q->socio !== null)
            ->map(fn (Quota $q) => ['quota' => $q, 'mandato' => $mandati[$q->socio_id]])->values();
    }

    /**
     * @param  list<string>  $quoteIds
     */
    public function crea(Associazione $associazione, CarbonInterface $data, array $quoteIds, bool $avvisa): DistintaSepa
    {
        if ($associazione->sepa()->creditore === '' || $associazione->fatturazione()->iban === '') {
            throw ValidationException::withMessages(['quote' => 'Prima salva l\'identificativo del creditore e l\'IBAN dell\'associazione.']);
        }

        $distinta = DB::transaction(function () use ($associazione, $data, $quoteIds): DistintaSepa {
            // Blocco sull'associazione: due distinte insieme non prendono la stessa quota
            Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first();
            $scelte = $this->addebitabili($data)->filter(fn (array $v) => in_array($v['quota']->id, $quoteIds, true));
            if ($scelte->count() !== count(array_unique($quoteIds))) {
                throw ValidationException::withMessages(['quote' => 'Alcune quote non sono più addebitabili: ricarica la pagina e scegli di nuovo.']);
            }

            $distinta = DistintaSepa::create([
                'associazione_id' => $associazione->id,
                'addebito_il' => $data->toDateString(),
                'messaggio' => 'GA'.now()->format('YmdHis').strtoupper(bin2hex(random_bytes(3))),
                'totale' => $scelte->sum(fn (array $v) => (float) $v['quota']->importo),
            ]);
            foreach ($scelte as ['quota' => $quota, 'mandato' => $mandato]) {
                $distinta->addebiti()->create([
                    'associazione_id' => $associazione->id,
                    'mandato_id' => $mandato->id,
                    'quota_id' => $quota->id,
                    'importo' => $quota->importo,
                    'descrizione' => mb_substr(($quota->tipo ?: 'Quota').' '.$quota->anno.' '.$quota->socio?->nome_completo, 0, 140),
                ]);
            }

            return $distinta;
        });

        if ($avvisa) {
            foreach ($distinta->addebiti()->with('mandato.socio')->get() as $addebito) {
                $email = $addebito->mandato?->socio?->email;
                if (filled($email)) {
                    Notification::route('mail', $email)->notify(new PreavvisoAddebitoNotification($addebito));
                }
            }
        }

        return $distinta;
    }

    /**
     * Registra l'esito: gli insoluti restano da pagare, le altre quote
     * risultano pagate alla data di addebito.
     *
     * @param  list<string>  $insoluti  id degli addebiti non andati a buon fine
     * @return list<string> avvisi da mostrare
     */
    public function registraEsito(DistintaSepa $distinta, array $insoluti, Utente $utente): array
    {
        $avvisi = [];
        foreach ($distinta->addebiti()->with(['quota', 'mandato'])->where('esito', AddebitoSepa::ESITO_IN_CORSO)->get() as $addebito) {
            if (in_array($addebito->id, $insoluti, true)) {
                $addebito->update(['esito' => AddebitoSepa::ESITO_INSOLUTO]);

                continue;
            }
            // Prima l'esito, poi l'incasso: un doppio clic non paga due volte
            $preso = AddebitoSepa::query()->whereKey($addebito->id)->where('esito', AddebitoSepa::ESITO_IN_CORSO)->update(['esito' => AddebitoSepa::ESITO_INCASSATO]);
            if ($preso !== 1) {
                continue;
            }
            $addebito->mandato?->update(['usato_il' => $distinta->addebito_il->toDateString()]);
            if ($addebito->quota === null) {
                $avvisi[] = $addebito->descrizione.': la quota non esiste più, il denaro incassato va rimborsato o registrato a mano.';

                continue;
            }
            try {
                $this->pagamenti->registerOfflinePayment($addebito->quota, 'sepa', $distinta->addebito_il->toDateString(), $utente);
            } catch (QuotaGiaPagataException) {
                $this->pagamenti->registraPagamentoDoppioManuale($addebito->quota, 'sepa', $distinta->addebito_il->toDateString(), $utente, 'Addebito SEPA su una quota già pagata.');
                $avvisi[] = $addebito->descrizione.': era già pagata, il secondo incasso è fra i pagamenti da verificare.';
            }
        }
        $distinta->update(['esito_il' => now()->toDateString()]);

        return $avvisi;
    }
}
