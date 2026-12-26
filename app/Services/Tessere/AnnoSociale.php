<?php

namespace App\Services\Tessere;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Anno sociale dell'associazione (issue #83, fase 2): l'anno solare per
 * tutte, la stagione sportiva per le associazioni in modalità ASD/SSD con
 * tesseramento "a stagione" (es. dal 1° settembre al 31 agosto).
 *
 * L'anno di una stagione è quello in cui comincia: la stagione 2026/27 è
 * l'anno 2026, quindi anno_validita delle tessere, quote.anno, numerazione
 * {anno}{NNNN} e vincolo "una tessera per socio e anno" restano come sono.
 *
 * Con il tipo di scadenza "sociale" (issue #220) ogni associazione sceglie
 * giorno e mese di inizio: stessa convenzione, ma l'anno si scrive per
 * esteso ("2026/2027") e si chiama anno sociale.
 *
 * In tutti gli altri casi (stagione con la modalità ASD spenta, inizio il 1°
 * gennaio, nessuna associazione) l'anno sociale è l'anno solare: corrente()
 * vale now()->year e fine() il 31 dicembre.
 */
final class AnnoSociale
{
    private function __construct(
        private readonly int $meseInizio,
        private readonly int $giornoInizio = 1,
        private readonly bool $sociale = false,
    ) {}

    public static function per(?Associazione $associazione): self
    {
        if ($associazione === null) {
            return new self(1);
        }

        $scelte = $associazione->tesseramento();

        return self::con($associazione, $scelte->tipo_scadenza_default, $scelte->anno_sociale_giorno, $scelte->anno_sociale_mese);
    }

    /** Anno che l'associazione avrebbe con queste scelte: serve a mostrarlo prima di salvarle. */
    public static function con(Associazione $associazione, string $tipoScadenza, int $giorno, int $mese): self
    {
        $asd = $associazione->asd();

        return match (true) {
            // Dal 1° gennaio è l'anno solare, anche nel nome
            $tipoScadenza === Tessera::TIPO_SCADENZA_SOCIALE => new self($mese, $giorno, [$giorno, $mese] !== [1, 1]),
            $tipoScadenza === Tessera::TIPO_SCADENZA_STAGIONE && $asd->attiva => new self($asd->mese_inizio_stagione),
            default => new self(1),
        };
    }

    public static function delSocio(Socio $socio): self
    {
        return self::per(Associazione::query()->find($socio->associazione_id));
    }

    /**
     * Associazione del pannello admin: la stessa dello scope dei modelli
     * (sessione o associazione dell'utente). Anno solare senza tenant: nella
     * vista globale del super admin le query non sono filtrate, quindi non
     * vale la stagione dell'associazione a cui il suo utente è collegato.
     */
    public static function delTenant(): self
    {
        $id = Socio::currentAssociazioneId();

        return self::per(filled($id) ? Associazione::query()->find($id) : null);
    }

    /** L'anno non è quello solare: stagione sportiva o anno sociale. */
    public function stagionale(): bool
    {
        return $this->meseInizio !== 1 || $this->giornoInizio !== 1;
    }

    /** Anno sociale con giorno e mese scelti dall'associazione (issue #220). */
    public function sociale(): bool
    {
        return $this->sociale;
    }

    /** Mese (1-12) in cui comincia l'anno sociale. */
    public function meseInizio(): int
    {
        return $this->meseInizio;
    }

    /** Anno sociale in corso alla data (default oggi). */
    public function corrente(?CarbonInterface $data = null): int
    {
        // L'app è in UTC: l'anno sociale comincia a mezzanotte in Italia
        $data ??= $this->sociale ? OraItaliana::adesso() : now();

        return [$data->month, $data->day] >= [$this->meseInizio, $this->giornoInizio] ? $data->year : $data->year - 1;
    }

    /** Anno in corso secondo la data di oggi in Italia: per confrontarlo con una data scritta a mano. */
    public function inCorso(): int
    {
        return $this->corrente(OraItaliana::adesso());
    }

    /** Anno di una delibera (Y-m-d); quello in corso se la data manca, non è valida o è futura. */
    public function dellaDelibera(mixed $data): int
    {
        return is_string($data) && Carbon::hasFormat($data, 'Y-m-d')
            ? min($this->inCorso(), $this->corrente(Carbon::parse($data)))
            : $this->inCorso();
    }

    public function inizio(int $anno): Carbon
    {
        return Carbon::create($anno, $this->meseInizio, $this->giornoInizio)->startOfDay();
    }

    /** Ultimo giorno dell'anno sociale (31/12, o il giorno prima dell'inizio della stagione successiva). */
    public function fine(int $anno): Carbon
    {
        return $this->inizio($anno + 1)->subDay();
    }

    /** "2026" per l'anno solare, "2026/27" per la stagione sportiva, "2026/2027" per l'anno sociale. */
    public function etichetta(int $anno): string
    {
        return match (true) {
            $this->sociale => $anno.'/'.($anno + 1),
            $this->stagionale() => $anno.'/'.str_pad((string) (($anno + 1) % 100), 2, '0', STR_PAD_LEFT),
            default => (string) $anno,
        };
    }

    /**
     * Dove con la stagione si è sempre scritto il solo anno di inizio
     * (tessere, stampe, elenchi) resta così: per esteso va l'anno sociale.
     */
    public function scritto(int $anno): string
    {
        return $this->sociale ? $this->etichetta($anno) : (string) $anno;
    }

    /** "anno", "stagione" o "anno sociale". */
    public function nome(): string
    {
        return match (true) {
            $this->sociale => 'anno sociale',
            $this->stagionale() => 'stagione',
            default => 'anno',
        };
    }

    /** "l'anno", "la stagione" o "l'anno sociale". */
    public function nomeConArticolo(): string
    {
        return ($this->nome() === 'stagione' ? 'la ' : "l'").$this->nome();
    }

    /** "l'anno 2026", "la stagione 2026/27" o "l'anno sociale 2026/2027" (es. "per l'anno 2026"). */
    public function conArticolo(int $anno): string
    {
        return $this->nomeConArticolo().' '.$this->etichetta($anno);
    }

    /** "dal 15/10/2026 al 14/10/2027". */
    public function periodo(int $anno): string
    {
        return 'dal '.$this->inizio($anno)->format('d/m/Y').' al '.$this->fine($anno)->format('d/m/Y');
    }
}
