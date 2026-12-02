<?php

namespace App\Services\SpaziRisorse;

use App\Models\PrenotazioneSpazio;
use App\Models\Spazio;
use App\Services\Calendario\CalendarioAperture;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Disponibilità di uno spazio (#36): i giorni in cui la sua sede è chiusa
 * (festività e calendario chiusure, CalendarioAperture) e il primo giorno
 * in cui la stessa fascia oraria è aperta e libera.
 */
class DisponibilitaSpazio
{
    /**
     * Durata massima di una prenotazione in giorni: oltre, la ricerca della
     * prima data libera non parte (cicli e letture proporzionali alla durata).
     */
    public const DURATA_MASSIMA_GIORNI = 90;

    public function __construct(private readonly CalendarioAperture $calendario) {}

    /**
     * Giorni chiusi tra dal e al (estremi inclusi): data (Y-m-d) => motivo.
     *
     * @return array<string, string>
     */
    public function giorniChiusi(Spazio $spazio, CarbonInterface $dal, CarbonInterface $al): array
    {
        return $this->calendario->giorniChiusi($dal, $al, $spazio->sede_id, $spazio->associazione_id);
    }

    /**
     * Primo intervallo con la stessa fascia oraria di dal→al, a partire da
     * dal, in cui tutti i giorni sono aperti e non ci sono altre
     * prenotazioni sullo spazio. Null se non c'è entro un anno, o se
     * l'intervallo supera DURATA_MASSIMA_GIORNI.
     */
    public function primaDataDisponibile(Spazio $spazio, CarbonInterface $dal, CarbonInterface $al, ?string $ignoraId = null): ?CarbonImmutable
    {
        $inizio = CarbonImmutable::instance($dal);
        $durata = CarbonImmutable::instance($dal)->diffInSeconds(CarbonImmutable::instance($al), true);
        $giorniDurata = (int) $inizio->startOfDay()->diffInDays(CarbonImmutable::instance($al)->startOfDay(), true);

        // Durata scelta dall'utente: senza limite giorniChiusi() e tocca()
        // girerebbero per migliaia di anni
        if ($giorniDurata > self::DURATA_MASSIMA_GIORNI) {
            return null;
        }

        // Una sola lettura delle chiusure per tutto l'anno esaminato
        $chiusi = $this->giorniChiusi($spazio, $inizio, $inizio->addDays(CalendarioAperture::LIMITE_GIORNI + $giorniDurata));

        for ($i = 0; $i < CalendarioAperture::LIMITE_GIORNI; $i++) {
            $candidatoDal = $inizio->addDays($i);
            $candidatoAl = $candidatoDal->addSeconds((int) $durata);

            if ($this->tocca($chiusi, $candidatoDal, $candidatoAl)) {
                continue;
            }

            $occupato = PrenotazioneSpazio::query()
                ->withoutGlobalScopes()
                ->inConflittoCon($spazio->id, $candidatoDal, $candidatoAl, $ignoraId)
                ->exists();

            if (! $occupato) {
                return $candidatoDal;
            }
        }

        return null;
    }

    /** @param  array<string, string>  $chiusi */
    private function tocca(array $chiusi, CarbonImmutable $dal, CarbonImmutable $al): bool
    {
        // Fine esclusa: una prenotazione che finisce a mezzanotte non tocca il giorno dopo
        for ($giorno = $dal->startOfDay(); $giorno->lt($al); $giorno = $giorno->addDay()) {
            if (isset($chiusi[$giorno->toDateString()])) {
                return true;
            }
        }

        return false;
    }
}
