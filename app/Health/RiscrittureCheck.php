<?php

namespace App\Health;

use App\Support\Sistema\SondaRiscritture;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Riscrittura degli URL (.htaccess) funzionante, provata chiamando APP_URL:
 * rotta → failed (con URL provati e codici nei meta); non verificabile (il
 * server non riesce a chiamarsi) → ok con il riepilogo, senza allarme.
 */
class RiscrittureCheck extends Check
{
    public function run(): Result
    {
        $url = (string) config('app.url');
        if ($url === '') {
            return Result::make()->shortSummary('APP_URL vuoto')->ok('APP_URL non impostato: riscrittura non verificata.');
        }

        $esito = app(SondaRiscritture::class)->verifica($url);
        $risultato = Result::make()->meta(['esito' => $esito['esito'], 'prove' => $esito['prove']]);

        return match ($esito['esito']) {
            SondaRiscritture::ROTTA => $risultato->shortSummary('rotta')->failed($esito['messaggio']),
            SondaRiscritture::NON_VERIFICABILE => $risultato->shortSummary('non verificabile')->ok($esito['messaggio']),
            default => $risultato->shortSummary('ok')->ok(),
        };
    }
}
