<?php

namespace App\Services\EventiVita;

use App\Models\Associazione;
use App\Models\CarnetMovimento;
use App\Models\Convocato;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\MovimentoIngresso;
use App\Models\Prenotazione;
use App\Models\PrenotazioneSpazio;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\TurnoAssegnazione;
use App\Settings\VitaSocialeSettings;
use App\Support\OraItaliana;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Soci attivi che da qualche mese non partecipano a niente. Conta solo la
 * data dell'ultima volta: nessun punteggio, e nessun dettaglio su che cosa.
 *
 * Il periodo non supera l'anno: gli ingressi in sede più vecchi sono già
 * anonimi (AnonimizzaPresenzeService) e chi viene solo lì sembrerebbe sparito.
 */
class SociLontani
{
    public const MESI = [3, 6, 9, 12];

    public const MESI_BASE = 6;

    /** Voce dei destinatari di una comunicazione: il filtro è il numero di mesi. */
    public const DESTINATARI = 'lontani';

    public static function attivo(?Associazione $associazione): bool
    {
        return $associazione?->impostazioni(VitaSocialeSettings::class)->soci_lontani ?? false;
    }

    public static function mesi(mixed $scelti): ?int
    {
        return is_numeric($scelti) && in_array((int) $scelti, self::MESI, true) ? (int) $scelti : null;
    }

    public static function limite(int $mesi): CarbonImmutable
    {
        return OraItaliana::adesso()->startOfDay()->subMonthsNoOverflow($mesi);
    }

    /**
     * Restringe una ricerca di soci a chi non partecipa da allora ed era già
     * socio. L'ultima data esce come ultima_partecipazione.
     *
     * @param  Builder<Socio>  $soci
     * @return Builder<Socio>
     */
    public static function filtra(Builder $soci, string $associazioneId, int $mesi): Builder
    {
        $limite = self::limite($mesi)->toDateString();
        $ultime = DB::query()->fromSub(self::partecipazioni($associazioneId), 'volte')->whereNotNull('socio_id')->groupBy('socio_id')->selectRaw('socio_id, MAX(quando) as ultima');

        return $soci->leftJoinSub($ultime, 'viste', 'viste.socio_id', '=', 'soci.id')
            ->where('soci.stato', Socio::STATO_ATTIVO)
            ->where(fn (Builder $q) => $q->whereNull('viste.ultima')->orWhereRaw('viste.ultima < ?', [$limite]))
            // Chi è appena arrivato non è lontano
            ->where('soci.data_iscrizione', '<', $limite);
    }

    /**
     * Già contattati nel periodo scelto, o no.
     *
     * @param  Builder<Socio>  $soci
     * @return Builder<Socio>
     */
    public static function contattati(Builder $soci, int $mesi, bool $si): Builder
    {
        $limite = self::limite($mesi)->toDateString();

        return $si
            ? $soci->where('soci.contattato_il', '>=', $limite)
            : $soci->where(fn (Builder $q) => $q->whereNull('soci.contattato_il')->orWhere('soci.contattato_il', '<', $limite));
    }

    /**
     * La scelta da mostrare nel modulo delle comunicazioni, come per gli iscritti.
     *
     * @return array{tipo: string, id: string, nome: string, etichetta: string}|null
     */
    public static function destinatari(mixed $mesi, ?Associazione $associazione): ?array
    {
        $mesi = self::mesi($mesi);

        return $mesi !== null && self::attivo($associazione) && Gate::allows('viewAny', Socio::class)
            ? ['tipo' => self::DESTINATARI, 'id' => (string) $mesi, 'nome' => "da {$mesi} mesi, non ancora contattati", 'etichetta' => 'Soci che non si vedono']
            : null;
    }

    /** Ogni volta che un socio si è visto: socio_id e quando. Di chi guarda la sede non conta. */
    private static function partecipazioni(string $associazioneId): Query
    {
        $adesso = OraItaliana::adesso()->toDateTimeString();
        $oggi = OraItaliana::adesso()->toDateString();
        $da = fn (string $tabella): Query => DB::table($tabella)->where($tabella.'.associazione_id', $associazioneId);

        // Registrati dalla segreteria
        $volte = $da('eventi_partecipanti')->join('eventi', 'eventi.id', '=', 'eventi_partecipanti.evento_id')
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)->whereNull('eventi.annullato_at')->where('eventi.data_evento', '<=', $adesso)
            ->select('eventi_partecipanti.socio_id', 'eventi.data_evento as quando');

        // Prenotati dal sito ed entrati. Se a quell'evento nessuno ha fatto il check-in, basta la prenotazione
        $prenotati = $da('prenotazioni')->join('eventi', 'eventi.id', '=', 'prenotazioni.evento_id')->leftJoin('accounts', 'accounts.id', '=', 'prenotazioni.account_id')
            ->where('prenotazioni.stato', Prenotazione::STATO_CONFERMATA)->whereNull('eventi.annullato_at')->where('eventi.data_evento', '<=', $adesso)
            ->where(fn (Query $q) => $q->whereNotNull('prenotazioni.checkin_at')
                ->orWhereNotExists(fn (Query $n) => $n->selectRaw('1')->from('prenotazioni as entrate')->whereColumn('entrate.evento_id', 'prenotazioni.evento_id')->whereNotNull('entrate.checkin_at')))
            ->selectRaw('COALESCE(prenotazioni.socio_tutelato_id, accounts.socio_id) as socio_id, eventi.data_evento as quando');

        // Dei corsi non c'è l'appello: vale l'iscrizione, fino a oggi o alla sua fine
        $corsi = fn (): Query => $da('iscrizioni_corso')->join('corsi', 'corsi.id', '=', 'iscrizioni_corso.corso_id')->where('iscrizioni_corso.stato', IscrizioneCorso::STATO_ATTIVA)
            ->whereRaw('COALESCE(iscrizioni_corso.data_inizio, corsi.data_inizio, iscrizioni_corso.data_iscrizione) <= ?', [$adesso]);
        $fine = 'COALESCE(iscrizioni_corso.data_fine, corsi.data_fine)';

        return $volte->unionAll($prenotati)
            ->unionAll($corsi()->whereRaw("({$fine} IS NULL OR {$fine} >= ?)", [$oggi])->selectRaw('iscrizioni_corso.socio_id, ? as quando', [$oggi]))
            ->unionAll($corsi()->whereRaw("{$fine} < ?", [$oggi])->selectRaw("iscrizioni_corso.socio_id, {$fine} as quando"))
            ->unionAll($da('carnet_movimenti')->join('carnet', 'carnet.id', '=', 'carnet_movimenti.carnet_id')->where('carnet_movimenti.tipo', CarnetMovimento::TIPO_SCALO)
                ->whereNotExists(fn (Query $q) => $q->selectRaw('1')->from('carnet_movimenti as storni')->whereColumn('storni.storno_di_id', 'carnet_movimenti.id'))
                ->select('carnet.socio_id', 'carnet_movimenti.created_at as quando'))
            ->unionAll($da('turni_assegnazioni')->join('turni', 'turni.id', '=', 'turni_assegnazioni.turno_id')->where('turni_assegnazioni.stato', TurnoAssegnazione::STATO_CONFERMATO)
                ->where('turni.data', '<=', $adesso)->select('turni_assegnazioni.socio_id', 'turni.data as quando'))
            ->unionAll($da('presenze_sede')->whereNotNull('socio_id')->select('socio_id', 'entrata_at as quando'))
            ->unionAll($da('movimenti_ingresso')->where('tipo', MovimentoIngresso::ENTRATA)->select('socio_id', 'registrato_il as quando'))
            ->unionAll($da('riunioni_partecipanti')->join('riunioni', 'riunioni.id', '=', 'riunioni_partecipanti.riunione_id')->where('riunioni.stato', '!=', Riunione::STATO_ANNULLATA)
                ->where('riunioni.data_ora', '<=', $adesso)->where('riunioni_partecipanti.stato', RiunionePartecipante::STATO_CONFERMATO)
                ->select('riunioni_partecipanti.socio_id', 'riunioni.data_ora as quando'))
            ->unionAll($da('convocati')->join('convocazioni', 'convocazioni.id', '=', 'convocati.convocazione_id')->where('convocati.stato', Convocato::PRESENTE)
                ->where('convocazioni.annullata', false)->where('convocazioni.inizio', '<=', $adesso)->select('convocati.socio_id', 'convocazioni.inizio as quando'))
            ->unionAll($da('prenotazioni_spazi')->where('stato', PrenotazioneSpazio::STATO_CONFERMATA)->where('dal', '<=', $adesso)->select('socio_id', 'dal as quando'));
    }
}
