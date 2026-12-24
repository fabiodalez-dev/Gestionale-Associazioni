<?php

namespace Tests\Feature\E2e;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Support\E2e\RotteMobile;
use App\Support\E2e\RotteMobileDati;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Elenco delle pagine della spec E2E 21-mobile-390 (azione e2e:fixture
 * rotte-mobile). Le esclusioni per regex sono confrontate con il tipo di
 * ritorno delle azioni: una vista esclusa è una pagina che la spec non
 * aprirebbe mai, una risposta solo JSON/file tra le aree non è una pagina.
 */
class RotteMobileTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Rotte escluse anche se rispondono con una vista HTML, o di cui il tipo
     * di ritorno non dice nulla (closure, pacchetti, azioni senza tipo):
     * ognuna è stata controllata a mano. Una nuova rotta esclusa che non è
     * qui deve dichiarare un tipo di ritorno che non sia una View.
     *
     * @var array<string, string> regex sull'URI => perché resta esclusa
     */
    private const ESCLUSE_VERIFICATE = [
        '#^install(/|$)#' => 'installer: raggiungibile solo prima dell\'installazione',
        '#^checkin-kiosk/\{evento\}$#' => 'kiosk a schermo intero su tablet',
        '#^presenze-sede/kiosk$#' => 'kiosk delle presenze in sede, a schermo intero all\'ingresso',
        '#^tessere/\{tessera\}/stampa$#' => 'pagina di stampa della tessera (layout per la carta)',
        '#^health$#' => 'endpoint tecnico (JSON, HTML solo per il browser)',
        '#^(api/v1/\{path\}|docs/api|docs/api\.json|sanctum/csrf-cookie)$#' => 'API e documentazione generata da Scramble',
        '#^(up|storage/\{path\})$#' => 'endpoint del framework',
        '#^user/(two-factor-|confirmed-password-status)#' => 'JSON di Fortify',
        '#^(soci|export-import)/export$#' => 'export senza tipo di ritorno (download CSV/Excel)',
        '#^quote/\{quota\}/ricevuta/pagante$#' => 'esiste solo con una nota per la detrazione in attesa del codice fiscale del pagante (404 altrimenti): coperta da RicevutaDetrazioneTest',
    ];

    public function test_nessuna_pagina_html_esclusa_dalle_regex(): void
    {
        $rotte = app(RotteMobile::class);
        $perUri = collect($rotte->rotteGet())->keyBy(fn (Route $r) => $r->uri());

        $errori = [];
        foreach ($rotte->elenco(null, false)['escluse'] as $voce) {
            $this->assertNotSame('', $voce['motivo'], $voce['uri']);
            if ($this->verificataAMano($voce['uri'])) {
                continue;
            }

            $tipi = $this->tipiDiRitorno($perUri[$voce['uri']]);
            if ($tipi === []) {
                $errori[] = "{$voce['uri']} ({$voce['motivo']}): l'azione non dichiara il tipo di ritorno";
            } elseif ($this->haVista($tipi)) {
                $errori[] = "{$voce['uri']} ({$voce['motivo']}): risponde con una vista, è una pagina";
            }
        }

        $this->assertSame([], $errori, 'Rotte escluse da controllare');
    }

    public function test_nelle_aree_nessuna_rotta_che_risponde_solo_json_o_file(): void
    {
        $rotte = app(RotteMobile::class);
        $perUri = collect($rotte->rotteGet())->keyBy(fn (Route $r) => $r->uri());

        $errori = [];
        foreach ($rotte->elenco(null, false)['aree'] as $area => $voci) {
            foreach ($voci as $voce) {
                $tipi = $this->tipiDiRitorno($perUri[$voce['uri']]);
                $soloDati = $tipi !== [] && array_diff($tipi, [JsonResponse::class, StreamedResponse::class, BinaryFileResponse::class]) === [];
                if ($soloDati) {
                    $errori[] = "{$area}: {$voce['uri']} risponde ".implode('|', $tipi);
                }
            }
        }

        $this->assertSame([], $errori, 'Rotte che non sono pagine');
    }

    public function test_ogni_rotta_saltata_ha_un_motivo(): void
    {
        foreach (app(RotteMobile::class)->elenco(null, false)['saltate'] as $voce) {
            $this->assertNotSame('', $voce['motivo'], $voce['uri']);
        }
    }

    public function test_api_installer_export_e_kiosk_non_sono_nelle_aree(): void
    {
        $elenco = app(RotteMobile::class)->elenco(null, false);

        foreach ($elenco['aree'] as $area => $rotte) {
            foreach ($rotte as $rotta) {
                $this->assertDoesNotMatchRegularExpression(
                    '#^(api|install|_debugbar)(/|$)|kiosk|(^|/)(export|pdf|download)(/|$)|\.(pdf|ics)$#',
                    $rotta['uri'],
                    "{$rotta['uri']} non dovrebbe essere nell'area {$area}",
                );
            }
        }
    }

    public function test_aree_dai_middleware(): void
    {
        $aree = app(RotteMobile::class)->elenco(null, false)['aree'];
        $uri = fn (string $area): array => array_column($aree[$area], 'uri');

        $this->assertContains('soci/{socio}', $uri('admin'));
        $this->assertContains('dashboard', $uri('admin'));
        $this->assertContains('area-soci', $uri('soci'));
        $this->assertContains('a/{associazione}/account', $uri('account'));
        $this->assertContains('a/{associazione}/eventi', $uri('pubblico'));
        $this->assertContains('login', $uri('pubblico'));
    }

    public function test_senza_dati_gli_url_con_parametri_restano_da_risolvere(): void
    {
        $admin = collect(app(RotteMobile::class)->elenco(null, false)['aree']['admin'])->keyBy('uri');

        $this->assertSame('/dashboard', $admin['dashboard']['url']);
        $this->assertNull($admin['soci/{socio}']['url']);
    }

    public function test_azione_fixture_crea_i_dati_e_risolve_gli_url(): void
    {
        config(['app.e2e_fixtures' => true]);
        $tenant = Associazione::factory()->create(['slug' => 'e2e', 'frontend_pubblico_attivo' => true]);
        Utente::factory()->adminAssociazione()->create(['associazione_id' => $tenant->id]);
        Account::factory()->create(['associazione_id' => $tenant->id, 'email' => RotteMobileDati::ACCOUNT_EMAIL]);

        $this->assertSame(0, Artisan::call('e2e:fixture', ['azione' => 'rotte-mobile']));
        $dati = json_decode(trim(Artisan::output()), true);

        $socio = Socio::withoutGlobalScopes()->where('email', RotteMobileDati::SOCIO_EMAIL)->firstOrFail();
        $admin = collect($dati['aree']['admin'])->keyBy('uri');
        $pubblico = collect($dati['aree']['pubblico'])->keyBy('uri');

        $this->assertSame('/soci/'.$socio->id, $admin['soci/{socio}']['url']);
        $this->assertSame('/a/e2e/eventi', $pubblico['a/{associazione}/eventi']['url']);
        $this->assertSame(RotteMobileDati::SOCIO_EMAIL, $dati['socio_email']);

        // Ogni pagina con un parametro ha il suo record: senza, la prova a 390 px in CI fallisce
        $this->assertSame([], collect($dati['aree'])->flatten(1)->whereNull('url')->pluck('uri')->values()->all());

        // Idempotente: un secondo giro non duplica i dati
        Artisan::call('e2e:fixture', ['azione' => 'rotte-mobile']);
        $this->assertSame(1, Socio::withoutGlobalScopes()->where('email', RotteMobileDati::SOCIO_EMAIL)->count());
    }

    public function test_senza_e2e_fixtures_l_azione_non_parte(): void
    {
        config(['app.e2e_fixtures' => false]);

        $this->assertSame(1, Artisan::call('e2e:fixture', ['azione' => 'rotte-mobile']));
    }

    private function verificataAMano(string $uri): bool
    {
        foreach (array_keys(self::ESCLUSE_VERIFICATE) as $regex) {
            if (preg_match($regex, $uri) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Classi del tipo di ritorno dichiarato dall'azione (union comprese);
     * vuoto se l'azione non lo dichiara.
     *
     * @return list<string>
     */
    private function tipiDiRitorno(Route $route): array
    {
        $azione = $route->getAction('uses');
        if ($azione instanceof \Closure) {
            $riflessione = new \ReflectionFunction($azione);
        } elseif (is_string($azione) && str_contains($azione, '@')) {
            [$classe, $metodo] = explode('@', $azione, 2);
            $riflessione = new \ReflectionMethod($classe, $metodo);
        } elseif (is_string($azione) && method_exists($azione, '__invoke')) {
            $riflessione = new \ReflectionMethod($azione, '__invoke');
        } else {
            return [];
        }

        $tipo = $riflessione->getReturnType();
        $tipi = match (true) {
            $tipo instanceof \ReflectionNamedType => [$tipo],
            $tipo instanceof \ReflectionUnionType => $tipo->getTypes(),
            default => [],
        };

        return array_values(array_map(fn (\ReflectionType $t): string => $t instanceof \ReflectionNamedType ? $t->getName() : (string) $t, $tipi));
    }

    /** @param list<string> $tipi */
    private function haVista(array $tipi): bool
    {
        foreach ($tipi as $tipo) {
            if (is_a($tipo, View::class, true) || is_a($tipo, Renderable::class, true)) {
                return true;
            }
        }

        return false;
    }
}
