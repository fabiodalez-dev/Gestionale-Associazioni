<?php

namespace App\Services\Iscrizioni;

use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Tessere\AnnoSociale;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;

/**
 * Chi è ammesso a fine anno può avere quota e tessera direttamente per
 * l'anno dopo (#286): quando si può scegliere, e chi per questo non va
 * trattato come socio da rinnovare nell'anno in cui è entrato.
 */
final class AnnoProssimo
{
    /** Mesi prima della fine dell'anno da cui la scelta compare da sola. */
    private const MESI = 3;

    /**
     * L'anno dopo quello in corso, se adesso si può scegliere: negli ultimi
     * mesi, o prima se le sue quote sono già aperte. Con la tessera che dura
     * 365 giorni l'anno non conta e la scelta non c'è.
     */
    public static function sceglibile(?Associazione $associazione): ?int
    {
        if ($associazione === null || $associazione->tesseramento()->scadenzaAnnuale()) {
            return null;
        }
        $annoSociale = AnnoSociale::per($associazione);
        $prossimo = $annoSociale->inCorso() + 1;
        $dal = $annoSociale->inizio($prossimo)->subMonthsNoOverflow(self::MESI)->toDateString();

        return OraItaliana::adesso()->toDateString() >= $dal
            || Quota::allTenants()->associative()->where('associazione_id', $associazione->id)->where('anno', $prossimo)->exists()
            ? $prossimo : null;
    }

    /**
     * Toglie chi è stato ammesso direttamente per un anno dopo quello indicato.
     *
     * @param  Builder<Socio>  $soci
     * @return Builder<Socio>
     */
    public static function escludi(Builder $soci, int $anno): Builder
    {
        return $soci->whereNot(fn (Builder $q) => self::soloDopo($q, $anno));
    }

    public static function riguarda(Socio $socio, int $anno): bool
    {
        return self::soloDopo(Socio::query()->withoutGlobalScopes()->whereKey($socio->id), $anno)->exists();
    }

    /**
     * Conta la scelta salvata con l'ammissione, non le quote: se si apre prima
     * l'anno dopo, un socio di quest'anno senza quota avrebbe solo quella. Con
     * una quota o una tessera dell'anno, date a mano, torna un socio come gli altri.
     *
     * @param  Builder<Socio>  $soci
     * @return Builder<Socio>
     */
    public static function soloDopo(Builder $soci, int $anno): Builder
    {
        return $soci
            // Senza, NOT su un confronto con NULL toglierebbe tutti gli altri soci
            ->whereNotNull('soci.ammesso_per_anno')
            ->where('soci.ammesso_per_anno', '>', $anno)
            ->whereNotExists(fn (Query $q) => $q->selectRaw('1')->from('quote')
                ->whereColumn('quote.socio_id', 'soci.id')->where('quote.categoria', Quota::CATEGORIA_ASSOCIATIVA)->where('quote.anno', $anno)->whereNull('quote.annullata_at'))
            ->whereNotExists(fn (Query $q) => $q->selectRaw('1')->from('tessere')
                ->whereColumn('tessere.socio_id', 'soci.id')->where('tessere.anno_validita', $anno));
    }
}
