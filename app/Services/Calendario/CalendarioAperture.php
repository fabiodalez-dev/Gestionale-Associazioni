<?php

namespace App\Services\Calendario;

use App\Models\Chiusura;
use App\Models\Sede;
use App\Support\FestivitaItaliane;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Quando l'associazione, o una sua sede, è aperta (#34): festività
 * nazionali calcolate da regole (FestivitaItaliane) più le chiusure
 * inserite dall'associazione, per tutte le sedi o per una.
 *
 * La sede si passa come modello o come id; senza sede vale il calendario
 * dell'associazione (solo festività e chiusure senza sede). L'associazione
 * è quella della sede, quella passata esplicitamente o quella corrente.
 *
 * Le chiusure si caricano una volta per chiamata, per tutto l'intervallo,
 * senza lo scope della sede: un utente limitato a una sede deve comunque
 * vedere che un'altra sede è chiusa quando ci prenota qualcosa.
 */
class CalendarioAperture
{
    /** Limite di giorni esaminati da primoGiornoAperto (un anno). */
    public const LIMITE_GIORNI = 366;

    public function aperto(CarbonInterface $data, Sede|string|null $sede = null, ?string $associazioneId = null): bool
    {
        return $this->motivoChiusura($data, $sede, $associazioneId) === null;
    }

    /** Perché quel giorno è chiuso, oppure null se è aperto. */
    public function motivoChiusura(CarbonInterface $data, Sede|string|null $sede = null, ?string $associazioneId = null): ?string
    {
        $giorno = CarbonImmutable::instance($data)->startOfDay();

        return $this->giorniChiusi($giorno, $giorno, $sede, $associazioneId)[$giorno->toDateString()] ?? null;
    }

    /**
     * Il giorno stesso se è aperto, altrimenti il primo aperto dopo, con la
     * stessa ora. Oltre LIMITE_GIORNI restituisce la data di partenza: meglio
     * una data chiusa che un ciclo infinito.
     */
    public function primoGiornoAperto(CarbonInterface $da, Sede|string|null $sede = null, ?string $associazioneId = null): CarbonImmutable
    {
        $partenza = CarbonImmutable::instance($da);
        $chiusi = $this->giorniChiusi($partenza, $partenza->addDays(self::LIMITE_GIORNI - 1), $sede, $associazioneId);

        $giorno = $partenza;
        for ($i = 0; $i < self::LIMITE_GIORNI; $i++) {
            if (! isset($chiusi[$giorno->toDateString()])) {
                return $giorno;
            }
            $giorno = $giorno->addDay();
        }

        return $partenza;
    }

    /**
     * Primo giorno della chiusura appena finita (#35): risalendo da ieri,
     * il primo dei giorni chiusi consecutivi prima di $oggi. $oggi stesso
     * (a mezzanotte) se ieri era aperto. Serve ai promemoria per recuperare
     * le scadenze cadute mentre l'associazione era chiusa. Al massimo
     * LIMITE_GIORNI indietro.
     */
    public function inizioChiusuraPrecedente(CarbonInterface $oggi, Sede|string|null $sede = null, ?string $associazioneId = null): CarbonImmutable
    {
        $giorno = CarbonImmutable::instance($oggi)->startOfDay();
        $chiusi = $this->giorniChiusi($giorno->subDays(self::LIMITE_GIORNI), $giorno->subDay(), $sede, $associazioneId);

        for ($i = 0; $i < self::LIMITE_GIORNI && isset($chiusi[$giorno->subDay()->toDateString()]); $i++) {
            $giorno = $giorno->subDay();
        }

        return $giorno;
    }

    /**
     * Scadenza calcolata che non cade in un giorno chiuso (#35): il primo
     * giorno aperto, con l'ora originale. Le date inserite a mano non si
     * spostano: per quelle c'è solo l'avviso (motivoChiusura).
     */
    public function slittaSeChiuso(CarbonInterface $scadenza, Sede|string|null $sede = null, ?string $associazioneId = null): Carbon
    {
        return Carbon::instance($this->primoGiornoAperto($scadenza, $sede, $associazioneId));
    }

    /**
     * Giorni chiusi dell'intervallo (estremi inclusi): data (Y-m-d) => motivo.
     *
     * @return array<string, string>
     */
    public function giorniChiusi(CarbonInterface $da, CarbonInterface $a, Sede|string|null $sede = null, ?string $associazioneId = null): array
    {
        $inizio = CarbonImmutable::instance($da)->startOfDay();
        $fine = CarbonImmutable::instance($a)->startOfDay();
        if ($fine->lt($inizio)) {
            return [];
        }

        [$sedeId, $associazioneId] = $this->risolvi($sede, $associazioneId);
        $chiusure = $this->chiusure($associazioneId, $inizio, $fine)
            ->filter(fn (Chiusura $c) => $c->valePerSede($sedeId));

        $festivita = [];
        $chiusi = [];
        for ($giorno = $inizio; $giorno->lte($fine); $giorno = $giorno->addDay()) {
            $data = $giorno->toDateString();
            $anno = $giorno->year;
            $festivita[$anno] ??= FestivitaItaliane::del($anno);

            $motivo = $festivita[$anno][$data]
                ?? $chiusure->first(fn (Chiusura $c) => $c->comprende($data))?->descrizione;

            if ($motivo !== null) {
                $chiusi[$data] = $motivo;
            }
        }

        return $chiusi;
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function risolvi(Sede|string|null $sede, ?string $associazioneId): array
    {
        if (is_string($sede)) {
            $sede = Sede::query()->withoutGlobalScopes()->find($sede);
        }

        if ($sede instanceof Sede) {
            return [$sede->id, $sede->associazione_id];
        }

        return [null, $associazioneId ?? Chiusura::currentAssociazioneId()];
    }

    /**
     * Chiusure attive dell'associazione che possono toccare l'intervallo:
     * quelle annuali sempre, le altre se si sovrappongono.
     *
     * @return Collection<int, Chiusura>
     */
    private function chiusure(?string $associazioneId, CarbonImmutable $inizio, CarbonImmutable $fine): Collection
    {
        if ($associazioneId === null) {
            return new Collection;
        }

        return Chiusura::query()
            ->withoutGlobalScopes()
            ->where('associazione_id', $associazioneId)
            ->where('sospesa', false)
            ->where(function ($q) use ($inizio, $fine) {
                $q->where('annuale', true)
                    ->orWhere(fn ($q) => $q->whereDate('dal', '<=', $fine->toDateString())->whereDate('al', '>=', $inizio->toDateString()));
            })
            ->orderBy('dal')
            ->get();
    }
}
