<?php

namespace App\Services\Tessere;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Anno sociale dell'associazione (issue #83, fase 2): l'anno solare per
 * tutte, la stagione sportiva per le associazioni in modalità ASD/SSD con
 * tesseramento "a stagione" (es. dal 1° settembre al 31 agosto).
 *
 * L'anno di una stagione è quello in cui comincia: la stagione 2026/27 è
 * l'anno 2026, quindi anno_validita delle tessere, quote.anno, numerazione
 * {anno}{NNNN} e vincolo "una tessera per socio e anno" restano come sono.
 *
 * Con la modalità ASD spenta, senza associazione o con un altro tipo di
 * scadenza l'anno sociale è l'anno solare: corrente() vale now()->year e
 * fine() il 31 dicembre, come prima.
 */
final class AnnoSociale
{
    private function __construct(private readonly int $meseInizio) {}

    public static function per(?Associazione $associazione): self
    {
        if ($associazione === null) {
            return new self(1);
        }

        $asd = $associazione->asd();
        $stagione = $asd->attiva
            && $associazione->tesseramento()->tipo_scadenza_default === Tessera::TIPO_SCADENZA_STAGIONE;

        return new self($stagione ? $asd->mese_inizio_stagione : 1);
    }

    public static function delSocio(Socio $socio): self
    {
        return self::per(Associazione::query()->find($socio->associazione_id));
    }

    /**
     * Associazione del pannello admin: quella in sessione o, se la sessione
     * non è ancora popolata, quella dell'utente (come la sidebar). Anno
     * solare senza tenant (vista globale del super admin).
     */
    public static function delTenant(): self
    {
        $utente = Auth::guard('web')->user();
        $id = session('associazione_id') ?: ($utente instanceof Utente ? $utente->associazione_id : null);

        return self::per(filled($id) ? Associazione::query()->find($id) : null);
    }

    /** Tesseramento a stagione sportiva attivo (modalità ASD accesa e tipo scadenza "stagione"). */
    public function stagionale(): bool
    {
        return $this->meseInizio !== 1;
    }

    /** Mese (1-12) in cui comincia l'anno sociale. */
    public function meseInizio(): int
    {
        return $this->meseInizio;
    }

    /** Anno sociale in corso alla data (default oggi). */
    public function corrente(?CarbonInterface $data = null): int
    {
        $data ??= now();

        return $data->month >= $this->meseInizio ? $data->year : $data->year - 1;
    }

    public function inizio(int $anno): Carbon
    {
        return Carbon::create($anno, $this->meseInizio, 1)->startOfDay();
    }

    /** Ultimo giorno dell'anno sociale (31/12, o il giorno prima dell'inizio della stagione successiva). */
    public function fine(int $anno): Carbon
    {
        return $this->inizio($anno + 1)->subDay();
    }

    /** "2026" per l'anno solare, "2026/27" per la stagione sportiva. */
    public function etichetta(int $anno): string
    {
        return $this->stagionale()
            ? $anno.'/'.str_pad((string) (($anno + 1) % 100), 2, '0', STR_PAD_LEFT)
            : (string) $anno;
    }

    /** "anno 2026" o "stagione 2026/27", per le frasi. */
    public function descrizione(int $anno): string
    {
        return ($this->stagionale() ? 'stagione ' : 'anno ').$this->etichetta($anno);
    }

    /** "l'anno 2026" o "la stagione 2026/27" (es. "per l'anno 2026"). */
    public function conArticolo(int $anno): string
    {
        return ($this->stagionale() ? 'la ' : "l'").$this->descrizione($anno);
    }
}
