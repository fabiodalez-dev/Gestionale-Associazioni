<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Movimento;
use App\Settings\EnteSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Esercizi dell'associazione: l'anno solare, oppure dodici mesi da un altro
 * mese (es. settembre-agosto).
 *
 * L'anno di un esercizio è quello in cui finisce: 2026/27 è il 2027. Ogni
 * esercizio comincia il giorno dopo la fine del precedente, quindi quando
 * cambia il mese il primo esercizio nuovo fa da ponte (da 1 a 23 mesi) e
 * nessun giorno resta fuori o conta due volte.
 */
final class CalendarioEsercizi
{
    /** @param list<array{anno: int, mese: int}> $cambi in ordine di anno */
    private function __construct(private readonly array $cambi) {}

    public static function per(?Associazione $associazione): self
    {
        return new self($associazione?->impostazioni(EnteSettings::class)->esercizio_cambi ?? []);
    }

    /** Associazione del pannello, la stessa dello scope dei modelli; anno solare senza tenant. */
    public static function delTenant(): self
    {
        $id = Movimento::currentAssociazioneId();

        return self::per($id === null ? null : Associazione::query()->find($id));
    }

    /** Calendario con un nuovo mese di inizio dall'esercizio che finisce nell'anno (0 = da sempre). */
    public function conCambio(int $anno, int $mese): self
    {
        $prima = array_values(array_filter($this->cambi, fn (array $c) => $c['anno'] < $anno));

        return new self($mese === (end($prima)['mese'] ?? 1) ? $prima : [...$prima, ['anno' => $anno, 'mese' => $mese]]);
    }

    /** @return list<array{anno: int, mese: int}> */
    public function cambi(): array
    {
        return $this->cambi;
    }

    /** Nessun esercizio diverso dall'anno solare. */
    public function solare(): bool
    {
        return $this->cambi === [];
    }

    /** Mese (1-12) in cui comincia l'esercizio dopo quello indicato. */
    public function meseInizio(int $anno): int
    {
        $mese = 1;
        foreach ($this->cambi as $cambio) {
            $mese = $cambio['anno'] <= $anno ? $cambio['mese'] : $mese;
        }

        return $mese;
    }

    public function al(int $anno): Carbon
    {
        $mese = $this->meseInizio($anno);

        return Carbon::create($mese === 1 ? $anno + 1 : $anno, $mese, 1)->startOfDay()->subDay();
    }

    public function dal(int $anno): Carbon
    {
        return $this->al($anno - 1)->addDay();
    }

    /**
     * Primo e ultimo giorno, per i filtri con whereDate.
     *
     * @return array{0: string, 1: string}
     */
    public function giorni(int $anno): array
    {
        return [$this->dal($anno)->toDateString(), $this->al($anno)->toDateString()];
    }

    /** Esercizio che comprende il giorno (oggi in Italia). */
    public function corrente(?CarbonInterface $giorno = null): int
    {
        $giorno ??= now('Europe/Rome');

        return $giorno->toDateString() > $this->al($giorno->year)->toDateString() ? $giorno->year + 1 : $giorno->year;
    }

    public function finito(int $anno): bool
    {
        return $this->al($anno)->toDateString() < now('Europe/Rome')->toDateString();
    }

    /** "2026", o "2026/27" se è a cavallo di due anni. */
    public function etichetta(int $anno): string
    {
        return self::nome($this->dal($anno), $this->al($anno));
    }

    public static function nome(CarbonInterface $dal, CarbonInterface $al): string
    {
        return $dal->year === $al->year ? (string) $al->year : $dal->year.'/'.$al->format('y');
    }

    /** "dal 01/09/2026 al 31/08/2027". */
    public function periodo(int $anno): string
    {
        return 'dal '.$this->dal($anno)->format('d/m/Y').' al '.$this->al($anno)->format('d/m/Y');
    }
}
