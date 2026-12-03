<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Chiusura dell'associazione o di una sede (#34): un giorno o un periodo,
 * una volta sola o ogni anno (annuale), sospendibile senza cancellarla.
 * Le festività nazionali non sono chiusure: le calcola FestivitaItaliane.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string|null $sede_id
 * @property string $descrizione
 * @property Carbon $dal
 * @property Carbon $al
 * @property bool $annuale
 * @property bool $sospesa
 * @property-read Sede|null $sede
 */
class Chiusura extends Model
{
    use NelPerimetroSede;

    /** Sede vuota = chiusura di tutta l'associazione, visibile anche agli utenti limitati a una sede. */
    public const SEDE_FACOLTATIVA = true;

    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'chiusure';

    protected $fillable = [
        'associazione_id',
        'sede_id',
        'descrizione',
        'dal',
        'al',
        'annuale',
        'sospesa',
    ];

    protected function casts(): array
    {
        return [
            'dal' => 'date',
            'al' => 'date',
            'annuale' => 'boolean',
            'sospesa' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Sede, $this>
     */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    /** Vale per questa sede? Senza sede vale per tutte. */
    public function valePerSede(?string $sedeId): bool
    {
        return $this->sede_id === null || $this->sede_id === $sedeId;
    }

    /**
     * Il giorno (Y-m-d) cade in questa chiusura? Le chiusure annuali si
     * confrontano su mese e giorno a partire dall'anno di inizio, anche a
     * cavallo d'anno (24/12 → 06/01). Negli anni non bisestili un estremo
     * sul 29 febbraio diventa il 28.
     */
    public function comprende(string $giorno): bool
    {
        if ($this->sospesa) {
            return false;
        }

        $dal = $this->dal->toDateString();
        $al = $this->al->toDateString();

        if (! $this->annuale) {
            return $giorno >= $dal && $giorno <= $al;
        }

        if ($giorno < $dal) {
            return false;
        }

        $bisestile = Carbon::parse($giorno)->isLeapYear();
        $md = substr($giorno, 5);
        $da = self::meseGiorno($dal, $bisestile);
        $a = self::meseGiorno($al, $bisestile);

        return $da <= $a
            ? ($md >= $da && $md <= $a)
            : ($md >= $da || $md <= $a);
    }

    private static function meseGiorno(string $data, bool $bisestile): string
    {
        $md = substr($data, 5);

        return ($md === '02-29' && ! $bisestile) ? '02-28' : $md;
    }
}
