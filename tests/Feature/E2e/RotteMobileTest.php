<?php

namespace Tests\Feature\E2e;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Support\E2e\RotteMobile;
use App\Support\E2e\RotteMobileDati;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Elenco delle pagine della spec E2E 21-mobile-390 (azione e2e:fixture
 * rotte-mobile): ogni rotta GET è coperta, cioè aperta a 390 px, esclusa
 * (API, installer, export...) o saltata con un motivo.
 */
class RotteMobileTest extends TestCase
{
    use RefreshDatabase;

    public function test_ogni_rotta_get_e_nell_elenco_o_nelle_esclusioni(): void
    {
        $rotte = app(RotteMobile::class);
        $elenco = $rotte->elenco(null, false);

        $coperte = array_merge(
            array_column(array_merge(...array_values($elenco['aree'])), 'uri'),
            array_column($elenco['saltate'], 'uri'),
            array_column($elenco['escluse'], 'uri'),
        );
        $tutte = array_map(fn ($r) => $r->uri(), $rotte->rotteGet());

        sort($coperte);
        sort($tutte);
        $this->assertSame($tutte, $coperte, 'Ogni rotta GET deve comparire una sola volta');

        foreach (array_merge($elenco['saltate'], $elenco['escluse']) as $voce) {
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

        // Idempotente: un secondo giro non duplica i dati
        Artisan::call('e2e:fixture', ['azione' => 'rotte-mobile']);
        $this->assertSame(1, Socio::withoutGlobalScopes()->where('email', RotteMobileDati::SOCIO_EMAIL)->count());
    }

    public function test_senza_e2e_fixtures_l_azione_non_parte(): void
    {
        config(['app.e2e_fixtures' => false]);

        $this->assertSame(1, Artisan::call('e2e:fixture', ['azione' => 'rotte-mobile']));
    }
}
