<?php

namespace App\Services\Quote;

use App\Contracts\AttivitaPagata;
use App\Models\Carnet;
use App\Models\IscrizioneCorso;
use App\Models\Quota;
use Illuminate\Database\Eloquent\Model;

/**
 * Il legame fra una quota e l'attività da cui nasce (#404). Il pagamento la fa
 * avanzare; se torna indietro (un addebito SEPA restituito) l'attività resta e
 * la quota è di nuovo da pagare: toglierla lo decide la segreteria.
 */
class AttivitaPagate
{
    /**
     * Blocca l'attività prima della quota, nello stesso ordine di chi libera i
     * posti non pagati: così le due cose non si aspettano a vicenda.
     */
    public static function blocca(?Quota $quota): void
    {
        self::origine($quota);
    }

    public static function pagata(Quota $quota): void
    {
        self::origine($quota)?->quotaPagata();
    }

    public static function origine(?Quota $quota): (AttivitaPagata&Model)|null
    {
        $classe = $quota?->riferimento_type;
        // Con un piano a ingressi la quota è del carnet, ma il posto lo tiene l'iscrizione
        if ($quota !== null && $classe === (new Carnet)->getMorphClass()) {
            return IscrizioneCorso::query()->withoutGlobalScopes()->where('quota_id', $quota->id)->lockForUpdate()->first();
        }
        if ($quota?->riferimento_id === null || ! is_string($classe) || ! is_subclass_of($classe, AttivitaPagata::class) || ! is_subclass_of($classe, Model::class)) {
            return null;
        }
        $origine = $classe::query()->withoutGlobalScopes()->whereKey($quota->riferimento_id)->lockForUpdate()->first();

        return $origine instanceof AttivitaPagata ? $origine : null;
    }
}
