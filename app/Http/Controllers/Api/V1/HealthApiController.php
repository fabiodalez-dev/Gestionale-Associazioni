<?php

namespace App\Http\Controllers\Api\V1;

use App\Data\ApiV1\HealthAssociazioneData;
use App\Data\ApiV1\HealthCredenzialeData;
use App\Data\ApiV1\HealthData;
use App\Data\ApiV1\HealthFlagData;
use App\Data\ApiV1\HealthModuliData;
use App\Data\ApiV1\HealthRisorseData;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Utente;
use App\Services\ApiV1\ApiClientContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * REST API v1 — stato del servizio (issue #75).
 */
class HealthApiController extends Controller
{
    /**
     * GET /api/v1/health — stato del servizio e versioni.
     *
     * Autenticazione facoltativa. Senza credenziali restituisce solo `status`,
     * `app_version` e `api_version`. Con una chiave API o un token valido
     * aggiunge `moduli.risorse`, le risorse leggibili e scrivibili con quella
     * credenziale. `associazione` vale null per le credenziali globali; per
     * quelle di un'associazione `associazione` e `moduli.flag` (i suoi
     * interruttori) compaiono solo se la credenziale può leggere almeno una
     * risorsa, altrimenti sono omessi. Una
     * credenziale presente ma non valida risponde 401/403 come gli altri
     * endpoint. Se il database non risponde: HTTP 503 con `status` "error".
     *
     * @unauthenticated
     *
     * La forma è quella di HealthData; Scramble non legge i Data di
     * spatie/laravel-data, quindi la risposta è descritta anche qui.
     *
     * @response array{
     *     success: bool,
     *     status: 'ok'|'error',
     *     app_version: string,
     *     api_version: string,
     *     associazione?: array{id: string, nome: string|null}|null,
     *     moduli?: array{
     *         risorse: array{
     *             soci: array{read: bool, write: bool},
     *             tessere: array{read: bool, write: bool},
     *             quote: array{read: bool, write: bool},
     *             eventi: array{read: bool, write: bool}
     *         },
     *         flag?: array{frontend_pubblico: bool, iscrizioni_aperte: bool, rubrica: bool, google_calendar: bool}
     *     },
     *     credenziale?: array{tipo: 'chiave'|'token', id: string}
     * }
     */
    public function __invoke(Request $request): JsonResponse
    {
        $databaseOk = $this->databaseRisponde();

        $health = new HealthData(
            success: $databaseOk,
            status: $databaseOk ? 'ok' : 'error',
            app_version: (string) config('update.version'),
            api_version: (string) config('scramble.info.version', 'v1'),
        );

        $client = $request->attributes->get('api_client');

        if ($client instanceof ApiClientContext) {
            // Token Sanctum: il proprietario limita le abilities come negli endpoint veri
            $proprietario = $request->attributes->get('api_utente');

            $risorse = HealthRisorseData::fromClient(
                $client,
                $proprietario instanceof Utente ? $proprietario : null,
            );
            $moduli = new HealthModuliData(risorse: $risorse);

            if ($client->isGlobale()) {
                $health->associazione = null;
            } elseif ($risorse->haAlmenoUnaLettura()) {
                // Nome e interruttori dell'associazione solo a chi può leggerne
                // almeno una risorsa: una credenziale senza permessi di lettura
                // vede le sole risorse (tutte false), non i dati del tenant
                $associazione = Associazione::query()->find($client->associazioneId);

                if ($associazione !== null) {
                    $health->associazione = HealthAssociazioneData::fromAssociazione($associazione);
                    $moduli->flag = HealthFlagData::fromAssociazione($associazione);
                } else {
                    $health->associazione = null;
                }
            }

            $health->moduli = $moduli;
            if ($client->credenziale !== null) {
                $health->credenziale = new HealthCredenzialeData($client->credenziale->tipo, $client->credenziale->id);
            }
        }

        return response()->json($health, $databaseOk ? 200 : 503);
    }

    private function databaseRisponde(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
