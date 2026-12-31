<?php

namespace App\Services\Rinnovi;

use App\Models\Associazione;
use App\Models\EmailQueue;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Email\EmailService;
use App\Services\Iscrizioni\AnnoProssimo;
use App\Services\Tessere\AnnoSociale;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Traits\Localizable;

/**
 * Campagna rinnovi {anno} (f.2 del piano Vita sociale).
 *
 * Destinatari: soci Attivi del tenant senza tessera per l'anno della
 * campagna. Per ogni socio selezionato l'invio massivo crea (se mancante)
 * la quota dell'anno con link di pagamento personale e accoda l'email
 * nella coda per-tenant esistente (EmailService::queueEmail) con
 * template_codice "campagna_rinnovi_{anno}" — usato anche per la colonna
 * "inviata" e i contatori.
 */
class CampagnaRinnoviService
{
    use Localizable;

    public function __construct(
        private readonly RinnovoService $rinnovi,
        private readonly EmailService $email,
    ) {}

    public function templateCodice(int $anno): string
    {
        return 'campagna_rinnovi_'.$anno;
    }

    /**
     * Anni che la campagna può trattare: quello in corso e, negli ultimi mesi
     * o con le quote già aperte, il successivo (#336).
     *
     * @return list<int>
     */
    public function anni(Associazione $associazione): array
    {
        return array_values(array_filter([AnnoSociale::per($associazione)->inCorso(), AnnoProssimo::sceglibile($associazione)]));
    }

    /**
     * Anno da mostrare quando non è stato scelto. L'anno dopo si propone solo
     * se in quello in corso non resta nessuno e la sua fine è vicina, o le
     * quote nuove sono aperte: conta la fine dell'anno e non la scadenza delle
     * tessere, che dopo un cambio della data di inizio possono finire prima.
     */
    public function annoProposto(Associazione $associazione): int
    {
        $annoSociale = AnnoSociale::per($associazione);
        $inCorso = $annoSociale->inCorso();
        $prossimo = AnnoProssimo::sceglibile($associazione);
        if ($prossimo === null || $this->daRinnovare($associazione, $inCorso)->exists()) {
            return $inCorso;
        }
        $avviso = OraItaliana::adesso()->addDays(TessereInScadenza::giorni($associazione))->toDateString();

        return $avviso >= $annoSociale->fine($inCorso)->toDateString()
            || Quota::allTenants()->associative()->where('associazione_id', $associazione->id)->where('anno', $prossimo)->exists()
            ? $prossimo : $inCorso;
    }

    /** L'anno chiesto, se la campagna lo può trattare; altrimenti quello proposto. */
    public function annoScelto(Associazione $associazione, mixed $richiesto): int
    {
        return is_numeric($richiesto) && in_array((int) $richiesto, $this->anni($associazione), true)
            ? (int) $richiesto : $this->annoProposto($associazione);
    }

    /**
     * @return Builder<Socio>
     */
    private function daRinnovare(Associazione $associazione, int $anno): Builder
    {
        return AnnoProssimo::escludi(Socio::query(), $anno)
            ->forAssociazione($associazione->id)
            ->where('stato', Socio::STATO_ATTIVO)
            ->whereNotExists(function ($q) use ($associazione, $anno) {
                $q->selectRaw('1')
                    ->from('tessere')
                    ->whereColumn('tessere.socio_id', 'soci.id')
                    ->where('tessere.associazione_id', $associazione->id)
                    ->where('tessere.anno_validita', $anno);
            })
            // Quota dell'anno annullata, e nessun'altra: chi l'ha tolta non la vuole richiedere
            ->where(fn (Builder $q) => $q->whereNotExists($this->quoteAnno($associazione, $anno)->whereNotNull('quote.annullata_at'))
                ->orWhereExists($this->quoteAnno($associazione, $anno)->whereNull('quote.annullata_at')));
    }

    /** @return QueryBuilder quote associative dell'anno del socio, anche annullate */
    private function quoteAnno(Associazione $associazione, int $anno): QueryBuilder
    {
        return DB::table('quote')->selectRaw('1')->whereColumn('quote.socio_id', 'soci.id')
            ->where('quote.associazione_id', $associazione->id)->where('quote.anno', $anno)->where('quote.categoria', Quota::CATEGORIA_ASSOCIATIVA);
    }

    /**
     * Soci attivi del tenant senza tessera dell'anno, con stato campagna:
     * inviata (email accodata/inviata), pagata (quota anno pagata),
     * rinnovata (tessera anno emessa — di norma esce dalla lista). Chi è
     * entrato a fine anno direttamente per l'anno dopo non c'è (#286).
     *
     * @return Collection<int, Socio> ogni socio ha gli attributi extra
     *                                campagna_inviata, campagna_pagata, quota_anno
     */
    public function sociDaRinnovare(Associazione $associazione, int $anno): Collection
    {
        $soci = $this->daRinnovare($associazione, $anno)
            ->with('tipoSocio')
            ->orderBy('cognome')
            ->orderBy('nome')
            ->get();

        $inviate = $this->sociConEmailInviata($associazione, $anno);
        // Solo la quota sociale: corsi e carnet (modalità ASD) non sono rinnovi
        $quote = Quota::allTenants()
            ->associative()
            ->where('associazione_id', $associazione->id)
            ->where('anno', $anno)
            ->whereIn('socio_id', $soci->pluck('id'))
            ->get()
            ->groupBy('socio_id');

        return $soci->each(function (Socio $socio) use ($inviate, $quote) {
            /** @var Collection<int, Quota> $quoteSocio */
            $quoteSocio = $quote->get($socio->id, collect());

            $socio->setAttribute('campagna_inviata', $inviate->contains($socio->id));
            $socio->setAttribute('campagna_pagata', $quoteSocio->contains(fn (Quota $q) => $q->isPagata()));
            $socio->setAttribute('quota_anno', $quoteSocio->sortBy('data_scadenza')->first());
        });
    }

    /**
     * Contatori della campagna: da rinnovare, inviate, pagate, rinnovate.
     *
     * @param  Collection<int, Socio>  $soci  risultato di sociDaRinnovare()
     * @return array{da_rinnovare: int, inviate: int, pagate: int, rinnovate: int}
     */
    public function contatori(Associazione $associazione, int $anno, Collection $soci): array
    {
        return [
            'da_rinnovare' => $soci->count(),
            'inviate' => $soci->filter(fn (Socio $s) => (bool) $s->getAttribute('campagna_inviata'))->count(),
            'pagate' => $soci->filter(fn (Socio $s) => (bool) $s->getAttribute('campagna_pagata'))->count(),
            'rinnovate' => Tessera::allTenants()
                ->where('associazione_id', $associazione->id)
                ->where('anno_validita', $anno)
                ->count(),
        ];
    }

    /**
     * Invio massivo: per ogni socio selezionato (attivo, con email,
     * senza opt-out, senza tessera dell'anno) crea/riusa la quota dell'anno
     * con payment_token valido e accoda l'email personale.
     *
     * @param  list<string>  $socioIds
     * @return array{accodate: int, saltati: int}
     */
    public function inviaMassivo(Associazione $associazione, int $anno, array $socioIds): array
    {
        $accodate = 0;
        $saltati = 0;

        // Gli stessi della lista: dal form può arrivare chi nel frattempo ne è uscito
        $soci = $this->daRinnovare($associazione, $anno)
            ->whereIn('id', $socioIds)
            ->with('tipoSocio')
            ->get();

        $saltati += count($socioIds) - $soci->count();

        foreach ($soci as $socio) {
            if (! $socio->riceveEmail() || $this->rinnovi->haTesseraAnno($socio, $anno)) {
                $saltati++;

                continue;
            }

            $quota = $this->rinnovi->quotaPerRinnovo($socio, $anno);

            if ($quota === null) {
                $saltati++;

                continue;
            }

            $link = route('pagamento.show', ['token' => $quota->payment_token]);
            [$oggetto, $corpo] = $this->withLocale($socio->preferredLocale(), fn (): array => [
                __('Rinnovo tesseramento :anno — :associazione', ['anno' => AnnoSociale::per($associazione)->etichetta($anno), 'associazione' => $associazione->nome]),
                $this->bodyEmail($associazione, $socio, $quota, $anno, $link),
            ]);

            $this->email->queueEmail(
                $associazione->id,
                (string) $socio->email,
                $socio->nome_completo,
                $oggetto,
                $corpo,
                $socio->id,
                null,
                $this->templateCodice($anno)
            );

            $accodate++;
        }

        return ['accodate' => $accodate, 'saltati' => $saltati];
    }

    /**
     * ID dei soci con email campagna già accodata/inviata per l'anno
     * (qualunque stato tranne 'cancelled').
     *
     * @return Collection<int, string>
     */
    private function sociConEmailInviata(Associazione $associazione, int $anno): Collection
    {
        return EmailQueue::allTenants()
            ->where('associazione_id', $associazione->id)
            ->where('template_codice', $this->templateCodice($anno))
            ->where('status', '!=', EmailQueue::STATUS_CANCELLED)
            ->whereNotNull('socio_id')
            ->pluck('socio_id')
            ->unique()
            ->values();
    }

    private function bodyEmail(Associazione $associazione, Socio $socio, Quota $quota, int $anno, string $link): string
    {
        $importo = number_format((float) $quota->importo, 2, ',', '.');
        $scadenza = $quota->data_scadenza->format('d/m/Y');
        $annoSociale = AnnoSociale::per($associazione);
        // "l'anno 2026" o, per le ASD a stagione, "la stagione 2026/27": nelle altre lingue solo l'anno
        $anni = app()->isLocale('it') ? $annoSociale->conArticolo($anno) : $annoSociale->etichetta($anno);

        return '<p>'.__('Ciao :nome,', ['nome' => e($socio->nome)]).'</p>'
            .'<p>'.__('è tempo di rinnovare il tuo tesseramento a :associazione per :anno.', ['associazione' => '<strong>'.e($associazione->nome).'</strong>', 'anno' => '<strong>'.e($anni).'</strong>']).'</p>'
            .'<p>'.__('Quota di rinnovo: :importo — da pagare entro il :data.', ['importo' => '<strong>&euro; '.$importo.'</strong>', 'data' => '<strong>'.$scadenza.'</strong>']).'</p>'
            .'<p><a href="'.e($link).'" style="display:inline-block;padding:10px 18px;background:#0D9488;color:#fff;border-radius:6px;text-decoration:none;">'.__('Rinnova ora online').'</a></p>'
            .'<p>'.__('Oppure copia questo link nel browser:').'<br>'.e($link).'</p>'
            .'<p>'.__('Al pagamento la tua tessera :anno sarà emessa automaticamente.', ['anno' => e($annoSociale->etichetta($anno))]).'</p>'
            .'<p>'.__('Grazie,').'<br>'.e($associazione->nome).'</p>';
    }
}
