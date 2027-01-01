<?php

namespace App\Services\Sepa;

use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\DistintaSepa;
use App\Models\MandatoSepa;
use App\Models\Movimento;
use App\Models\Quota;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Quote\PreavvisoAddebitoNotification;
use App\Services\Economia\PrimaNotaService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Pagamenti\QuotaGiaPagataException;
use App\Services\Quote\AttivitaPagate;
use App\Services\RegistroAttivita\Annota;
use App\Services\Verifica\DocumentoVerificaService;
use App\Support\OraItaliana;
use App\Support\ScorporoIva;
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
    public function __construct(
        private readonly PaymentService $pagamenti,
        private readonly PrimaNotaService $primaNota,
        private readonly DocumentoVerificaService $verifiche,
    ) {}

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
                'totale' => $scelte->sum(fn (array $v) => ScorporoIva::inCentesimi($v['quota']->importo)) / 100,
            ]);
            foreach ($scelte as ['quota' => $quota, 'mandato' => $mandato]) {
                $distinta->addebiti()->create([
                    'associazione_id' => $associazione->id,
                    'mandato_id' => $mandato->id,
                    'quota_id' => $quota->id,
                    'importo' => $quota->importo,
                    'descrizione' => mb_substr(($quota->tipo ?: 'Quota').' '.$quota->annoScritto().' '.$quota->socio?->nome_completo, 0, 140),
                ]);
            }

            return $distinta;
        });

        if ($avvisa) {
            $avvisati = 0;
            foreach ($distinta->addebiti()->with('mandato.socio')->get() as $addebito) {
                $email = $addebito->mandato?->socio?->email;
                if (filled($email)) {
                    Notification::route('mail', $email)->notify(new PreavvisoAddebitoNotification($addebito));
                    $avvisati++;
                }
            }
            Annota::invio($distinta, 'Preavviso di addebito', $avvisati);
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
        foreach ($distinta->addebiti()->where('esito', AddebitoSepa::ESITO_IN_CORSO)->pluck('id') as $id) {
            // Esito e incasso insieme: se qualcosa fallisce l'addebito resta in
            // corso e si riprende da lì ripetendo l'operazione
            $avviso = DB::transaction(fn (): ?string => $this->registraEsitoAddebito($distinta, (string) $id, in_array($id, $insoluti, true), $utente), 3);
            if ($avviso !== null) {
                $avvisi[] = $avviso;
            }
        }
        $distinta->update(['esito_il' => OraItaliana::oggi()->toDateString()]);

        return $avvisi;
    }

    /** @return string|null avviso da mostrare */
    private function registraEsitoAddebito(DistintaSepa $distinta, string $id, bool $insoluto, Utente $utente): ?string
    {
        // Riletto e bloccato: un doppio clic non paga due volte
        $addebito = AddebitoSepa::query()->whereKey($id)->where('esito', AddebitoSepa::ESITO_IN_CORSO)->lockForUpdate()->first();
        if ($addebito === null) {
            return null;
        }
        $addebito->update(['esito' => $insoluto ? AddebitoSepa::ESITO_INSOLUTO : AddebitoSepa::ESITO_INCASSATO]);
        if ($insoluto) {
            return null;
        }

        $data = $distinta->addebito_il->toDateString();
        $addebito->mandato?->update(['usato_il' => $data]);
        $quota = $addebito->quota;
        if ($quota === null) {
            return $addebito->descrizione.': la quota non esiste più, il denaro incassato va rimborsato o registrato a mano.';
        }
        // Conta quanto ha incassato la banca, non una modifica successiva
        $avviso = ! $quota->isPagata() && (float) $quota->importo !== (float) $addebito->importo
            ? $addebito->descrizione.': dopo la distinta l\'importo era cambiato in € '.number_format((float) $quota->importo, 2, ',', '.').'. La quota risulta pagata per l\'importo addebitato, l\'eventuale differenza va gestita a parte.'
            : null;
        $quota->importo = $addebito->importo;
        try {
            $this->pagamenti->registerOfflinePayment($quota, 'sepa', $data, $utente);
        } catch (QuotaGiaPagataException) {
            $this->pagamenti->registraPagamentoDoppioManuale($quota, 'sepa', $data, $utente, 'Addebito SEPA su una quota già pagata.');

            return $addebito->descrizione.': era già pagata, il secondo incasso è fra i pagamenti da verificare.';
        }

        return $avviso;
    }

    /**
     * Toglie gli addebiti di quote già pagate o con il mandato revocato, prima
     * di mandare il file. Senza più addebiti la distinta si elimina.
     *
     * @return bool falso se la distinta è rimasta vuota ed è stata eliminata
     */
    public function togliSuperati(DistintaSepa $distinta): bool
    {
        return DB::transaction(function () use ($distinta): bool {
            $addebiti = $distinta->addebiti()->with(['quota', 'mandato'])->lockForUpdate()->get();
            [$superati, $validi] = $addebiti->partition(fn (AddebitoSepa $a) => $a->daTogliere() !== null);
            $superati->each->delete();
            if ($validi->isEmpty()) {
                $distinta->delete();

                return false;
            }
            $distinta->update(['totale' => $validi->sum(fn (AddebitoSepa $a) => ScorporoIva::inCentesimi($a->importo)) / 100]);

            return true;
        });
    }

    /**
     * Rimborso chiesto dal socio alla sua banca dopo l'esito: l'incasso resta
     * in prima nota con la restituzione accanto, e la quota torna da pagare.
     *
     * @return string|null cosa resta valido finché la segreteria non decide
     */
    public function contesta(AddebitoSepa $addebito, string $data, Utente $utente): ?string
    {
        return DB::transaction(function () use ($addebito, $data, $utente): ?string {
            $bloccato = AddebitoSepa::query()->with(['quota', 'distinta'])->lockForUpdate()->findOrFail($addebito->id);
            if (! $bloccato->isContestabile()) {
                throw ValidationException::withMessages(['data' => 'Questo addebito non risulta incassato, o è troppo vecchio.']);
            }
            $bloccato->update(['esito' => AddebitoSepa::ESITO_RESTITUITO]);
            $quota = $bloccato->quota;
            // Quota eliminata o pagata in altro modo: in prima nota non c'è questo incasso
            if ($quota === null || $quota->metodo_pagamento !== 'sepa' || $quota->data_pagamento?->isSameDay($bloccato->distinta?->addebito_il) !== true) {
                return null;
            }
            $attivita = AttivitaPagate::origine($quota);

            // L'incasso passa dalla quota all'addebito, così un nuovo pagamento della quota si registra
            $incasso = Movimento::query()->where('origine_type', $quota->getMorphClass())->where('origine_id', $quota->id)->first();
            $incasso?->update(['origine_type' => $bloccato->getMorphClass(), 'origine_id' => $bloccato->id]);
            $uscita = Movimento::create([
                'associazione_id' => $bloccato->associazione_id,
                'tipo' => Movimento::TIPO_USCITA,
                'importo' => $bloccato->importo,
                'data' => $data,
                'categoria_id' => $this->primaNota->categoria($bloccato->associazione_id, PrimaNotaService::CATEGORIA_SEPA_RESTITUITI, Movimento::TIPO_USCITA)?->id,
                'descrizione' => 'Addebito SEPA restituito — '.$bloccato->descrizione,
                'metodo' => 'sepa',
                'natura' => $incasso?->naturaEffettiva(),
                'registrato_da' => $utente->id,
            ]);
            // Quota commerciale: l'uscita storna la stessa IVA dell'incasso
            if ($incasso?->haIva()) {
                $uscita->forceFill($incasso->only(['aliquota_iva', 'natura_iva', 'imponibile', 'imposta']) + ['imposta_detraibile' => $incasso->imposta])->saveQuietly();
            }

            // La ricevuta non vale più: la verifica pubblica risponde "annullata"
            $this->verifiche->annullaPerQuota($quota);
            $quota->ricevuta()->get()->each->delete();
            $quota->update(['data_pagamento' => null, 'metodo_pagamento' => null]);
            StoricoAttivitaSocio::create([
                'associazione_id' => $quota->associazione_id, 'socio_id' => $quota->socio_id, 'utente_id' => $utente->id, 'data_attivita' => now(),
                'tipo_attivita' => StoricoAttivitaSocio::PREFISSO_PAGAMENTI.' restituito',
                'descrizione' => 'Addebito SEPA restituito dalla banca: '.$bloccato->descrizione.' è di nuovo da pagare.',
            ]);

            // Niente si toglie da solo: potrebbe già aver frequentato, o pagare domani
            return match (true) {
                $attivita !== null => $attivita->nomeAttivita(),
                $quota->isAssociativa() && Tessera::query()->where('socio_id', $quota->socio_id)->where('anno_validita', $quota->anno)->where('stato', '!=', Tessera::STATO_ANNULLATA)->exists() => 'la tessera '.$quota->annoScritto(),
                default => null,
            };
        });
    }
}
