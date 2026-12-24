<?php

namespace App\Services\Quote;

use App\Models\Quota;
use App\Models\RiduzioneQuota;
use App\Models\Socio;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Unico punto che applica le riduzioni a una quota: ammissione, apertura
 * dell'anno, rinnovo, corsi e codici sconto passano tutti da qui.
 *
 * Vale la riduzione più conveniente fra ognuna di quelle non cumulabili e la
 * somma di quelle cumulabili, sempre sull'importo pieno. Una quota non arriva
 * mai a zero: per non far pagare c'è il tipo di socio con costo zero.
 *
 * @phpstan-type Attributi array{importo: float, importo_pieno: float|null, riduzione_id: string|null, riduzione_motivo: string|null, riduzioni_automatiche: bool}
 */
class CalcoloQuota
{
    /** @var array<string, Collection<int, RiduzioneQuota>> */
    private array $regole = [];

    /** @var array<string, array<string, int>> */
    private array $posti = [];

    /** @var array<string, AnnoSociale> */
    private array $anni = [];

    /**
     * Attributi della quota per un importo pieno. Con $automatiche falso conta
     * solo il codice.
     *
     * @return Attributi
     */
    public function attributi(Socio $socio, float $pieno, int $anno, string $categoria = Quota::CATEGORIA_ASSOCIATIVA, ?RiduzioneQuota $codice = null, bool $automatiche = true): array
    {
        $centesimi = (int) round($pieno * 100);
        $valide = ($automatiche ? $this->regole((string) $socio->associazione_id) : collect())
            ->filter(fn (RiduzioneQuota $r) => $r->valePer($categoria) && $this->spetta($r, $socio, $anno))
            ->when($codice !== null && $codice->valePer($categoria), fn (Collection $c) => $c->push($codice));

        /** @var Collection<int, Collection<int, RiduzioneQuota>> $combinazioni */
        $combinazioni = $valide->map(fn (RiduzioneQuota $r) => collect([$r]))->values()
            ->push($valide->filter(fn (RiduzioneQuota $r) => $r->cumulabile)->values());
        $sconto = fn (Collection $c): int => (int) $c->sum(fn (RiduzioneQuota $r) => $r->centesimi($centesimi));
        $migliore = $combinazioni->filter(fn (Collection $c) => $c->isNotEmpty() && $sconto($c) > 0 && $sconto($c) < $centesimi)->sortByDesc($sconto)->first();

        if ($migliore === null) {
            return ['importo' => round($centesimi / 100, 2), 'importo_pieno' => null, 'riduzione_id' => null, 'riduzione_motivo' => null, 'riduzioni_automatiche' => $automatiche];
        }

        return [
            'importo' => round(($centesimi - $sconto($migliore)) / 100, 2),
            'importo_pieno' => round($centesimi / 100, 2),
            // Con un codice è il codice: da qui si contano gli usi
            'riduzione_id' => ($codice !== null && $migliore->contains('id', $codice->id) ? $codice : $migliore->first())->id,
            'riduzione_motivo' => mb_substr($migliore->pluck('nome')->implode(', '), 0, 255),
            'riduzioni_automatiche' => $automatiche,
        ];
    }

    /**
     * Applica un codice sconto a una quota da pagare. I messaggi non dicono
     * se un codice esiste ma è scaduto, esaurito o di un altro tipo di quota.
     */
    public function applicaCodice(Quota $quota, string $testo): void
    {
        DB::transaction(function () use ($quota, $testo): void {
            /** @var RiduzioneQuota|null $codice */
            $codice = RiduzioneQuota::query()->withoutGlobalScopes()->where('associazione_id', $quota->associazione_id)
                ->where('tipo', RiduzioneQuota::CODICE)->where('codice', self::normalizza($testo))->lockForUpdate()->first();
            $bloccata = Quota::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($quota->id);
            $rifiuta = fn (string $motivo) => throw ValidationException::withMessages(['codice' => $motivo]);
            if ($bloccata->isPagata() || Cache::has(self::chiaveCheckout($bloccata))) {
                // Il gateway confronta l'importo: cambiarlo adesso perderebbe il pagamento in corso
                $rifiuta('Per questa quota è già iniziato un pagamento online: per usare il codice chiedi all\'associazione.');
            }
            if ($codice === null || ! $codice->valeOggi() || ! $codice->valePer($bloccata->categoria)
                || ($codice->usi_massimi !== null && Quota::query()->withoutGlobalScopes()->where('riduzione_id', $codice->id)->whereKeyNot($bloccata->id)->count() >= $codice->usi_massimi)) {
                $rifiuta('Codice non valido.');
            }
            $socio = Socio::query()->withoutGlobalScopes()->findOrFail($bloccata->socio_id);
            if ($bloccata->riduzione_id === $codice->id) {
                $rifiuta('Il codice è già applicato.');
            }
            $attributi = $this->attributi($socio, (float) ($bloccata->importo_pieno ?? $bloccata->importo), $bloccata->anno, $bloccata->categoria, $codice, automatiche: $bloccata->riduzioni_automatiche);
            if ($attributi['riduzione_id'] !== $codice->id || $attributi['importo'] >= (float) $bloccata->importo) {
                $rifiuta('La quota ha già una riduzione uguale o migliore.');
            }
            $bloccata->update($attributi);
            $quota->refresh();
        });
    }

    public static function normalizza(string $codice): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/', '', $codice));
    }

    /**
     * Ferma l'importo prima di aprire un pagamento online, che il gateway può
     * incassare per un giorno. Stesso blocco di applicaCodice: o il codice è
     * già dentro l'importo riletto, o trova il pagamento aperto. Falso se nel
     * frattempo la quota è stata pagata.
     */
    public static function checkoutAperto(Quota $quota): bool
    {
        $aperto = DB::transaction(function () use ($quota): bool {
            $bloccata = Quota::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($quota->id);
            if ($bloccata->isPagata()) {
                return false;
            }
            Cache::put(self::chiaveCheckout($quota), true, now()->addDay());

            return true;
        });
        $quota->refresh();

        return $aperto;
    }

    private static function chiaveCheckout(Quota $quota): string
    {
        return 'quota-checkout:'.$quota->id;
    }

    /** @return Collection<int, RiduzioneQuota> */
    private function regole(string $associazioneId): Collection
    {
        // toBase: attributi() può aggiungere il codice senza toccare l'elenco
        return ($this->regole[$associazioneId] ??= RiduzioneQuota::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
            ->where('attiva', true)->where('tipo', '!=', RiduzioneQuota::CODICE)->orderBy('nome')->orderBy('id')->get()
            ->filter(fn (RiduzioneQuota $r) => $r->valeOggi())->values()->toBase())->collect();
    }

    private function spetta(RiduzioneQuota $regola, Socio $socio, int $anno): bool
    {
        $p = $regola->parametri;
        if ($regola->tipo === RiduzioneQuota::NUCLEO) {
            return $socio->nucleo_id !== null && $this->posto($socio) >= max(2, (int) ($p['dal_membro'] ?? 2));
        }
        $annoSociale = $this->anni[$socio->associazione_id] ??= AnnoSociale::delSocio($socio);
        if ($regola->tipo === RiduzioneQuota::ETA) {
            // Età all'inizio dell'anno della quota: uguale per chi rinnova prima o dopo
            $eta = $socio->data_nascita === null ? null : (int) $socio->data_nascita->copy()->startOfDay()->diffInYears($annoSociale->inizio($anno)->startOfDay());

            return $eta !== null && $eta >= 0 && $eta >= (int) ($p['eta_min'] ?? 0) && $eta <= (int) ($p['eta_max'] ?? 200);
        }

        // Ingresso ad anno iniziato: solo nell'anno in cui il socio entra
        $ingresso = Carbon::parse($socio->data_iscrizione ?? now('Europe/Rome')->toDateString())->toDateString();
        $daQui = $annoSociale->inizio($anno)->addMonthsNoOverflow(((int) ($p['dal_mese'] ?? 1) - $annoSociale->meseInizio() + 12) % 12);

        return $ingresso >= $daQui->toDateString() && $ingresso <= $annoSociale->fine($anno)->toDateString();
    }

    /** Posto nel nucleo: primo il capofamiglia, poi per data di iscrizione. I soci cessati non contano. */
    private function posto(Socio $socio): int
    {
        $this->posti[$socio->nucleo_id] ??= Socio::query()->withoutGlobalScopes()->whereNull('soci.deleted_at')
            ->where('soci.associazione_id', $socio->associazione_id)->where('soci.nucleo_id', $socio->nucleo_id)->whereNotIn('soci.stato', Socio::STATI_CESSATI)
            ->leftJoin('nuclei', 'nuclei.id', '=', 'soci.nucleo_id')
            ->orderByRaw('CASE WHEN nuclei.capofamiglia_id = soci.id THEN 0 ELSE 1 END')->orderBy('soci.data_iscrizione')->orderBy('soci.id')
            ->pluck('soci.id')->flip()->map(fn (int $indice) => $indice + 1)->all();

        return $this->posti[$socio->nucleo_id][$socio->id] ?? 1;
    }
}
