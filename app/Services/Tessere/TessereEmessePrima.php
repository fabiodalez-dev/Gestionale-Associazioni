<?php

namespace App\Services\Tessere;

use App\Models\Associazione;
use App\Models\PromemoriaInviato;
use App\Models\Quota;
use App\Models\SedutaAmmissione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Asd\ProlungaTessereStagione;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Quote\CalcoloQuota;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Passaggio all'anno sociale ad anno iniziato (issue #220): una tessera
 * "2026" di febbraio, dopo il cambio al 15 ottobre, conta per il 2026/2027
 * ma scade a dicembre. Il socio non può rinnovare, perché la tessera
 * dell'anno c'è, e da gennaio non ne ha una valida.
 *
 * Decide chi gestisce le configurazioni: o queste tessere valgono anche per
 * l'anno nuovo (valgonoAncora), o con le quote passano all'anno prima e i
 * soci possono rinnovare (passaAllAnnoPrima). Se l'anno prima è già
 * occupato, scala anche quello, e così via fino al primo anno libero. Un
 * socio si sposta tutto intero o resta com'è: con la sola tessera spostata
 * pagherebbe di nuovo la quota rimasta aperta.
 *
 * Numero, scadenza, importi, pagamenti, ricevute e prima nota non cambiano.
 */
class TessereEmessePrima
{
    public function __construct(private readonly ProlungaTessereStagione $prolunga) {}

    /**
     * Tessere dell'anno emesse prima che cominci e che finiscono prima della
     * sua fine. Una tessera rinnovata in anticipo scade a fine anno e non c'è.
     *
     * @return Builder<Tessera>
     */
    public static function query(Associazione $associazione, AnnoSociale $annoSociale, int $anno): Builder
    {
        return Tessera::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->where('anno_validita', $anno)
            ->where('stato', '<>', Tessera::STATO_ANNULLATA)
            ->whereDate('data_emissione', '<', $annoSociale->inizio($anno)->toDateString())
            ->whereDate('data_scadenza', '<', $annoSociale->fine($anno)->toDateString());
    }

    /**
     * Che cosa succede scegliendo l'anno prima: quante quote seguono le
     * tessere, per quanti soci scalano anche gli anni precedenti e fino a
     * quale anno, e quali soci restano come sono, con il motivo.
     *
     * @api usato in configurazioni/_emesse-prima.blade.php
     *
     * @return array{soci: int, quote: int, spostabili: int, soci_anni_precedenti: int, primo_anno: int, bloccati: list<array{socio_id: string, nome: string, motivo: string}>}
     */
    public function esame(Associazione $associazione, AnnoSociale $annoSociale, int $anno): array
    {
        $soci = self::query($associazione, $annoSociale, $anno)->distinct()->orderBy('socio_id')->pluck('socio_id');
        $quoteTotali = $conPrecedenti = 0;
        $primoAnno = $anno - 1;
        $bloccati = [];

        foreach ($soci->chunk(500) as $blocco) {
            $tessere = $this->tessere($associazione, $anno, $blocco->all())->get()->groupBy('socio_id');
            $quote = $this->quote($associazione, $anno, $blocco->all())->get()->groupBy('socio_id');
            $nomi = Socio::query()->withoutGlobalScopes()->whereIn('id', $blocco)->get(['id', 'nome', 'cognome'])->keyBy('id');

            foreach ($blocco as $id) {
                $quoteSocio = $quote->get($id, new Collection);
                $quoteTotali += $this->registratePrima($quoteSocio, $annoSociale, $anno)->count();
                $anni = $this->anni($tessere->get($id, new Collection), $quoteSocio, $anno);
                $motivo = $this->motivo($tessere->get($id, new Collection), $quoteSocio, $annoSociale, $anni);
                if ($motivo === null) {
                    $conPrecedenti += count($anni) > 1 ? 1 : 0;
                    $primoAnno = min($primoAnno, $anni[0] - 1);
                } else {
                    $socio = $nomi->get($id);
                    $bloccati[] = ['socio_id' => (string) $id, 'nome' => trim($socio?->cognome.' '.$socio?->nome), 'motivo' => $motivo];
                }
            }
        }
        usort($bloccati, fn (array $a, array $b): int => strcasecmp($a['nome'], $b['nome']));

        return [
            'soci' => $soci->count(), 'quote' => $quoteTotali, 'spostabili' => $soci->count() - count($bloccati),
            'soci_anni_precedenti' => $conPrecedenti, 'primo_anno' => $primoAnno, 'bloccati' => $bloccati,
        ];
    }

    /**
     * "Valgono anche per l'anno nuovo": le porta alla fine dell'anno sociale,
     * comprese quelle a scadenza annuale.
     *
     * @return int tessere prolungate
     */
    public function valgonoAncora(Associazione $associazione, AnnoSociale $annoSociale, int $anno): int
    {
        $fine = $annoSociale->fine($anno)->toDateString();

        return self::query($associazione, $annoSociale, $anno)->pluck('id')
            ->filter(fn (string $id): bool => $this->prolunga->prolungaTessera($id, $fine, Tessera::TIPO_SCADENZA_SOCIALE, Tessera::TIPI_SCADENZA))
            ->count();
    }

    /**
     * "Valevano per l'anno prima": un socio per transazione, così un errore a
     * metà non lascia nessuno diviso fra due anni e si può ripetere.
     * soci_anni_precedenti: per quanti sono scalati anche quelli; anni: quanti
     * anni in tutto, per il socio che ne ha di più.
     *
     * @return array{soci: int, tessere: int, quote: int, soci_anni_precedenti: int, anni: int}
     */
    public function passaAllAnnoPrima(Associazione $associazione, AnnoSociale $annoSociale, int $anno): array
    {
        $fatto = ['soci' => 0, 'tessere' => 0, 'quote' => 0, 'soci_anni_precedenti' => 0, 'anni' => 0];

        foreach (self::query($associazione, $annoSociale, $anno)->distinct()->orderBy('socio_id')->pluck('socio_id') as $id) {
            $spostate = DB::transaction(fn (): ?array => $this->spostaSocio($associazione, $annoSociale, $anno, (string) $id), 3);
            if ($spostate !== null) {
                $fatto['soci']++;
                $fatto['tessere'] += $spostate['tessere'];
                $fatto['quote'] += $spostate['quote'];
                $fatto['soci_anni_precedenti'] += $spostate['anni'] > 1 ? 1 : 0;
                $fatto['anni'] = max($fatto['anni'], $spostate['anni']);
            }
        }
        $this->spostaSedute($associazione, $annoSociale, $anno, $fatto['anni']);

        return $fatto;
    }

    /**
     * L'anno scelto con la delibera (#268) segue quote e tessere dei suoi
     * soci: serve anche agli esiti che si riprovano dopo il cambio.
     */
    private function spostaSedute(Associazione $associazione, AnnoSociale $annoSociale, int $anno, int $anni): void
    {
        SedutaAmmissione::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)
            ->where('anno_tesseramento', '>', $anno - $anni)->where('anno_tesseramento', '<=', $anno)->get()
            ->filter(fn (SedutaAmmissione $seduta): bool => $seduta->registrata_at?->lt(OraItaliana::istante($annoSociale->inizio((int) $seduta->anno_tesseramento))) === true)
            ->each(fn (SedutaAmmissione $seduta) => $seduta->update(['anno_tesseramento' => $seduta->anno_tesseramento - 1]));
    }

    /**
     * Rilegge tutto sotto lock, nell'ordine dei pagamenti (quota, poi socio):
     * un incasso o un'altra esecuzione arrivati nel frattempo contano.
     *
     * @return array{tessere: int, quote: int, anni: int}|null null se il socio resta com'è
     */
    private function spostaSocio(Associazione $associazione, AnnoSociale $annoSociale, int $anno, string $socioId): ?array
    {
        $quote = $this->quote($associazione, $anno, [$socioId])->lockForUpdate()->get();
        Socio::query()->withoutGlobalScopes()->whereKey($socioId)->lockForUpdate()->first(['id']);
        $tessere = $this->tessere($associazione, $anno, [$socioId])->lockForUpdate()->get();
        $anni = $this->anni($tessere, $quote, $anno);

        if (! self::query($associazione, $annoSociale, $anno)->where('socio_id', $socioId)->lockForUpdate()->exists()
            || $this->motivo($tessere, $quote, $annoSociale, $anni) !== null) {
            return null;
        }

        $annullate = $this->quote($associazione, $anno, [$socioId])->conAnnullate()->whereNotNull('annullata_at')->lockForUpdate()->get();

        // Che cosa si sposta si decide prima di toccare gli anni. Anche le
        // tessere annullate: una sola rimasta nell'anno impedirebbe il rinnovo
        $daSpostare = [];
        foreach ($anni as $a) {
            $daSpostare[$a] = [$tessere->where('anno_validita', $a), $this->registratePrima($quote, $annoSociale, $a), $quote->where('anno', $a)->count(),
                // Rimasta nell'anno, una quota annullata farebbe saltare il socio quando lo si apre
                $this->registratePrima($annullate, $annoSociale, $a)];
        }

        // Dal più vecchio: una sola tessera valida per socio e anno (vincolo unique)
        $fatto = ['tessere' => 0, 'quote' => 0, 'anni' => count($anni)];
        foreach ($daSpostare as $a => [$tessereAnno, $quoteAnno, $quoteTotali, $annullateAnno]) {
            $tessereAnno->each(fn (Tessera $tessera) => $tessera->update(['anno_validita' => $a - 1]));
            $quoteAnno->concat($annullateAnno)->each(fn (Quota $quota) => $quota->update(['anno' => $a - 1]));
            $fatto['tessere'] += $tessereAnno->count();
            $fatto['quote'] += $quoteAnno->count();

            // I solleciti si ritrovano per socio e anno: seguono la quota,
            // così quella nuova non risulta già sollecitata
            if ($quoteAnno->isNotEmpty() && $quoteAnno->count() === $quoteTotali) {
                PromemoriaInviato::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)->where('socio_id', $socioId)
                    ->where('tipo', SollecitoQuoteService::TIPO_SOLLECITO_QUOTA)->where('step', $a)->update(['step' => $a - 1]);
            }
        }

        return $fatto;
    }

    /**
     * Anni da scalare, dal più vecchio: quello scelto e i precedenti finché
     * sono occupati da una tessera valida o da una quota.
     *
     * @param  Collection<int, Tessera>  $tessere
     * @param  Collection<int, Quota>  $quote
     * @return non-empty-list<int>
     */
    private function anni(Collection $tessere, Collection $quote, int $anno): array
    {
        $occupati = $tessere->where('stato', '<>', Tessera::STATO_ANNULLATA)->pluck('anno_validita')->merge($quote->pluck('anno'))->all();
        $primo = $anno;
        while (in_array($primo - 1, $occupati, true)) {
            $primo--;
        }

        return range($primo, $anno);
    }

    /**
     * Perché il socio non si può spostare, null se si può. Negli anni
     * precedenti tutto deve essere nato prima dell'inizio del proprio anno:
     * ciò che è nato dopo è già al posto giusto e tiene fermo il socio.
     *
     * @param  Collection<int, Tessera>  $tessere
     * @param  Collection<int, Quota>  $quote  associative
     * @param  non-empty-list<int>  $anni  da anni()
     */
    private function motivo(Collection $tessere, Collection $quote, AnnoSociale $annoSociale, array $anni): ?string
    {
        $ultimo = end($anni);

        foreach (array_reverse($anni) as $anno) {
            $scritto = $annoSociale->etichetta($anno);
            $valide = $tessere->where('stato', '<>', Tessera::STATO_ANNULLATA)->where('anno_validita', $anno);
            $prima = $this->registratePrima($quote, $annoSociale, $anno);

            if ($valide->count() > 1) {
                return "ha più tessere {$scritto}: annulla quelle doppie";
            }
            // Stesso criterio di query()
            $giusta = $anno === $ultimo ? null : $valide->first(fn (Tessera $tessera): bool => ! $tessera->data_emissione->lt($annoSociale->inizio($anno))
                || ! $tessera->data_scadenza->lt($annoSociale->fine($anno)));
            if ($giusta !== null) {
                return "la tessera {$scritto} vale davvero per quell'anno: emessa il {$giusta->data_emissione->format('d/m/Y')}, scade il {$giusta->data_scadenza->format('d/m/Y')}";
            }
            if ($anno !== $ultimo && $prima->count() < $quote->where('anno', $anno)->count()) {
                return "la quota {$scritto} è stata registrata ad anno già iniziato";
            }

            foreach ($prima->whereNull('data_pagamento') as $quota) {
                $motivo = match (true) {
                    CalcoloQuota::addebitoInCorso($quota) => "la quota {$scritto} è in un addebito SEPA di cui manca l'esito",
                    CalcoloQuota::checkoutInCorso($quota) => "per la quota {$scritto} è aperto un pagamento online: riprova fra un giorno",
                    $quota->preavviso_decadenza_il !== null => "per la quota {$scritto} è partito il preavviso di decadenza",
                    default => null,
                };
                if ($motivo !== null) {
                    return $motivo;
                }
            }
        }

        return null;
    }

    /**
     * Quote dell'anno nate o pagate prima che cominciasse. Quelle fatte dopo
     * sono già dell'anno nuovo.
     *
     * @param  Collection<int, Quota>  $quote
     * @return Collection<int, Quota>
     */
    private function registratePrima(Collection $quote, AnnoSociale $annoSociale, int $anno): Collection
    {
        $inizio = $annoSociale->inizio($anno);
        // created_at è un istante UTC, l'anno comincia a mezzanotte in Italia
        $istante = Carbon::instance(OraItaliana::istante($inizio));

        return $quote->where('anno', $anno)->filter(fn (Quota $quota): bool => $quota->created_at === null
            || $quota->created_at->lt($istante)
            || $quota->data_pagamento?->lt($inizio) === true);
    }

    /**
     * Dell'anno e di tutti i precedenti, come quote().
     *
     * @param  array<int, string>  $soci
     * @return Builder<Tessera>
     */
    private function tessere(Associazione $associazione, int $anno, array $soci): Builder
    {
        return Tessera::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)
            ->whereIn('socio_id', $soci)->where('anno_validita', '<=', $anno)->orderBy('id');
    }

    /**
     * @param  array<int, string>  $soci
     * @return Builder<Quota>
     */
    private function quote(Associazione $associazione, int $anno, array $soci): Builder
    {
        return Quota::ovunque()->associative()->where('associazione_id', $associazione->id)
            ->whereIn('socio_id', $soci)->where('anno', '<=', $anno)->orderBy('id');
    }
}
