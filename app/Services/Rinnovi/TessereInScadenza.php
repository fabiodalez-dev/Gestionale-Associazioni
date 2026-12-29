<?php

namespace App\Services\Rinnovi;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Settings\TesseramentoSettings;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;

/**
 * Tessere in scadenza da rinnovare (#336): un solo criterio per la campanella,
 * la dashboard e il filtro «In scadenza» dei soci, così il numero e l'elenco
 * che si apre coincidono.
 */
final class TessereInScadenza
{
    /** Giorni di preavviso scelti dall'associazione; quelli predefiniti nella vista globale. */
    public static function giorni(?Associazione $associazione): int
    {
        return $associazione?->tesseramento()->giorni_notifica_scadenza ?? TesseramentoSettings::GIORNI_PREAVVISO_DEFAULT;
    }

    /** Associazione aperta nel pannello, null nella vista globale del super admin. */
    public static function associazioneCorrente(): ?Associazione
    {
        $id = Socio::currentAssociazioneId();

        return filled($id) ? Associazione::query()->find($id) : null;
    }

    /** Soci attivi con la tessera in scadenza: un socio conta una volta, come nell'elenco. */
    public static function soci(?Associazione $associazione): int
    {
        return self::filtra(Tessera::query(), self::giorni($associazione))
            ->whereHas('socio', fn (Builder $q) => $q->where('stato', Socio::STATO_ATTIVO))
            ->distinct()
            ->count('socio_id');
    }

    /**
     * L'elenco dei soci con gli stessi filtri del numero.
     *
     * @api usato dalle viste
     */
    public static function elenco(): string
    {
        return route('soci.index', ['status' => Socio::STATO_ATTIVO, 'tessera_stato' => 'all', 'tessera_scadenza' => 'in_scadenza']);
    }

    /**
     * Tessere attive che scadono entro i giorni indicati, senza quelle già rinnovate.
     *
     * @param  Builder<Tessera>  $tessere
     * @return Builder<Tessera>
     */
    public static function filtra(Builder $tessere, int $giorni): Builder
    {
        $oggi = OraItaliana::adesso()->startOfDay();

        return self::nonRinnovate($tessere)
            ->where('tessere.stato', Tessera::STATO_ATTIVA)
            ->where('tessere.data_scadenza', '>=', $oggi->toDateString())
            // Il giorno dopo, escluso: SQLite salva la data con l'ora
            ->where('tessere.data_scadenza', '<', $oggi->addDays($giorni + 1)->toDateString());
    }

    /**
     * Toglie le tessere di chi ne ha già una dopo, non annullata: dell'anno
     * seguente o, con la durata di 365 giorni, che scade più tardi.
     *
     * @param  Builder<Tessera>  $tessere
     * @return Builder<Tessera>
     */
    public static function nonRinnovate(Builder $tessere): Builder
    {
        return $tessere->whereNotExists(fn (Query $q) => $q->selectRaw('1')->from('tessere as dopo')
            ->whereColumn('dopo.socio_id', 'tessere.socio_id')
            ->where('dopo.stato', '<>', Tessera::STATO_ANNULLATA)
            ->where(fn (Query $d) => $d->whereColumn('dopo.anno_validita', '>', 'tessere.anno_validita')
                ->orWhereColumn('dopo.data_scadenza', '>', 'tessere.data_scadenza')));
    }
}
