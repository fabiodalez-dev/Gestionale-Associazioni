<?php

namespace App\Services\Quote;

use App\Models\Associazione;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Tessere\AnnoSociale;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Entro quando va pagata una quota associativa, se lo statuto prevede un
 * termine diverso dalla fine dell'anno (#286). Null dove l'associazione non ha
 * scelto niente: chi crea la quota usa la scadenza di sempre.
 *
 * La data calcolata slitta se la sede è chiusa; quella scritta a mano no.
 */
class TermineQuota
{
    public function __construct(private readonly CalendarioAperture $calendario) {}

    /** Prima quota di un nuovo socio: giorni dalla delibera, o da oggi se manca o se il termine è già passato. */
    public function ammissione(Associazione $associazione, ?string $sedeId = null, ?string $delibera = null): ?string
    {
        $giorni = $associazione->tesseramento()->quota_giorni_ammissione;
        if ($giorni === 0) {
            return null;
        }
        $oggi = $this->oggi();
        $data = filled($delibera) ? Carbon::parse($delibera)->startOfDay()->addDays($giorni) : $oggi->copy()->addDays($giorni);

        return $this->slitta($data->lt($oggi) ? $oggi->copy()->addDays($giorni) : $data, $associazione, $sedeId);
    }

    /**
     * Quota di rinnovo: il giorno e mese scelti, dentro l'anno sociale della
     * quota. Chi rinnova dopo ha i giorni di un nuovo socio.
     */
    public function rinnovo(Associazione $associazione, int $anno, ?string $sedeId = null): ?string
    {
        $data = $this->giornoRinnovo($associazione, $anno);
        if ($data === null) {
            return null;
        }

        return $data->lt($this->oggi()) ? $this->ammissione($associazione, $sedeId) : $this->slitta($data, $associazione, $sedeId);
    }

    /**
     * Per chi scrive la data a mano: che cosa succede se la lascia vuota.
     *
     * @api usato dalla vista iscrizioni._anno-delibera
     */
    public function regolaAmmissione(Associazione $associazione): string
    {
        $giorni = $associazione->tesseramento()->quota_giorni_ammissione;

        return match (true) {
            $giorni > 0 => ($giorni === 1 ? 'un giorno' : $giorni.' giorni').' dalla delibera, o da oggi se il termine è già passato',
            $associazione->tesseramento()->scadenzaAnnuale() => 'un anno da oggi',
            default => 'la fine dell\'anno della quota',
        };
    }

    public function regolaRinnovo(Associazione $associazione, int $anno): string
    {
        $data = $this->rinnovo($associazione, $anno) ?? $this->slitta(AnnoSociale::per($associazione)->fine($anno), $associazione, null);

        return Carbon::parse($data)->format('d/m/Y');
    }

    private function giornoRinnovo(Associazione $associazione, int $anno): ?CarbonInterface
    {
        $scelte = $associazione->tesseramento();
        if ($scelte->quota_rinnovo_giorno === null || $scelte->quota_rinnovo_mese === null) {
            return null;
        }
        // Con l'anno che comincia il 15 ottobre il 31 marzo cade nell'anno solare dopo
        $data = Carbon::create($anno, $scelte->quota_rinnovo_mese, $scelte->quota_rinnovo_giorno)->startOfDay();

        return $data->lt(AnnoSociale::per($associazione)->inizio($anno)) ? $data->addYear() : $data;
    }

    private function slitta(CarbonInterface $data, Associazione $associazione, ?string $sedeId): string
    {
        return $this->calendario->slittaSeChiuso($data, $sedeId, $associazione->id)->toDateString();
    }

    private function oggi(): Carbon
    {
        return Carbon::parse(now('Europe/Rome')->toDateString());
    }
}
