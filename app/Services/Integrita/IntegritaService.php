<?php

namespace App\Services\Integrita;

use App\Services\Integrita\Regole\MovimentiSenzaOrigine;
use App\Services\Integrita\Regole\PrenotazioniSuEventoEliminato;
use App\Services\Integrita\Regole\QuoteDoppie;
use App\Services\Integrita\Regole\TessereDoppie;
use App\Services\Integrita\Regole\TessereSenzaSocio;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Controllo unificato dell'integrità dei dati (issue #67): rileva le
 * anomalie di ogni regola e ripara quelle riparabili, sempre dentro
 * un'associazione. Il riepilogo notturno (integrita:verifica) resta in cache
 * per il check di salute.
 *
 * I riferimenti a configurazioni eliminate (preset, gruppi, sedi) sono
 * dell'issue #63 (App\Support\RiferimentiOrfani) e qui non si ripetono.
 */
class IntegritaService
{
    public const CHIAVE_RIEPILOGO = 'integrita:riepilogo';

    private const ESEMPI = 5;

    /** @var list<class-string<RegolaIntegrita>> */
    public const REGOLE = [
        PrenotazioniSuEventoEliminato::class,
        TessereSenzaSocio::class,
        TessereDoppie::class,
        QuoteDoppie::class,
        MovimentiSenzaOrigine::class,
    ];

    /** @return array<string, RegolaIntegrita> */
    public function regole(): array
    {
        $regole = [];
        foreach (self::REGOLE as $classe) {
            $regola = $this->istanzia($classe);
            $regole[$regola->codice()] = $regola;
        }

        return $regole;
    }

    /** @param class-string<RegolaIntegrita> $classe */
    private function istanzia(string $classe): RegolaIntegrita
    {
        return app($classe);
    }

    /**
     * @return array<string, array{titolo: string, conteggio: int, esempi: list<string>, riparabile: bool, istruzioni: string}>
     */
    public function rileva(?string $associazioneId): array
    {
        $esito = [];

        foreach ($this->regole() as $codice => $regola) {
            $query = $regola->query($associazioneId);
            $conteggio = DB::query()->fromSub($query, 'anomalie')->count();

            $esito[$codice] = [
                'titolo' => $regola->titolo(),
                'conteggio' => $conteggio,
                'esempi' => $conteggio > 0
                    ? $query->limit(self::ESEMPI)->get()->map(fn ($riga) => $regola->descrivi($riga))->all()
                    : [],
                'riparabile' => $regola->riparabile(),
                'istruzioni' => $regola->istruzioniManuali(),
            ];
        }

        return $esito;
    }

    public function ripara(string $codice, string $associazioneId): int
    {
        $regola = $this->regole()[$codice] ?? throw new InvalidArgumentException("Regola sconosciuta: {$codice}");

        if (! $regola->riparabile()) {
            throw new InvalidArgumentException('Questa anomalia va sistemata a mano.');
        }

        return DB::transaction(fn () => $regola->ripara($associazioneId));
    }

    /**
     * Rileva per tutte le associazioni e salva il riepilogo (solo conteggi).
     *
     * @return array{aggiornato_il: string, associazioni: array<string, array<string, int>>, totale: int}
     */
    public function salvaRiepilogo(): array
    {
        $associazioni = [];
        $totale = 0;

        foreach (DB::table('associazioni')->pluck('id') as $id) {
            $conteggi = array_map(fn (array $r) => $r['conteggio'], $this->rileva((string) $id));
            $associazioni[(string) $id] = $conteggi;
            $totale += array_sum($conteggi);
        }

        $riepilogo = ['aggiornato_il' => now()->toIso8601String(), 'associazioni' => $associazioni, 'totale' => $totale];
        Cache::forever(self::CHIAVE_RIEPILOGO, $riepilogo);

        return $riepilogo;
    }

    /** @return array{aggiornato_il: string, associazioni: array<string, array<string, int>>, totale: int}|null */
    public function riepilogoSalvato(): ?array
    {
        $riepilogo = Cache::get(self::CHIAVE_RIEPILOGO);

        return is_array($riepilogo) ? $riepilogo : null;
    }
}
