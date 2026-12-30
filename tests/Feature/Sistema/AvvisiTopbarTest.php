<?php

namespace Tests\Feature\Sistema;

use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\Quota;
use App\Models\RichiestaSegreteria;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Avvisi "Da gestire" nella barra in alto e app installabile nel pannello.
 */
class AvvisiTopbarTest extends TestCase
{
    use RefreshDatabase;

    public function test_quote_scadute_tra_gli_avvisi_e_manifest_della_pwa(): void
    {
        $this->seed(RolesSeeder::class);
        $associazione = Associazione::factory()->create();
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id]);
        Quota::create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'anno' => now()->year, 'importo' => 25, 'data_scadenza' => now()->subDays(5)->toDateString(), 'stato' => 'Da Pagare', 'tipo' => 'Quota Associativa']);

        $this->actingAs($admin)->withSession(['associazione_id' => $associazione->id])
            ->get(route('dashboard'))->assertOk()
            ->assertSee('quota scaduta non pagata')
            ->assertSee('rel="manifest"', false)
            ->assertSee('service-worker.js', false);
    }

    public function test_richieste_dei_soci_e_appuntamenti_di_oggi_tra_gli_avvisi(): void
    {
        $this->seed(RolesSeeder::class);
        // Le 10 in Italia
        $this->travelTo('2027-03-02 09:00:00');
        $associazione = Associazione::factory()->create();
        [$centro, $mare] = [Sede::create(['associazione_id' => $associazione->id, 'nome' => 'Centro']), Sede::create(['associazione_id' => $associazione->id, 'nome' => 'Mare'])];
        $staff = function (string $ruolo) use ($associazione): Utente {
            $utente = Utente::factory()->operatore()->create(['associazione_id' => $associazione->id]);
            $utente->syncRoles([$ruolo]);

            return $utente;
        };
        $soci = [];
        foreach ([$centro, $mare] as $sede) {
            $soci[] = $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'sede_id' => $sede->id]);
            RichiestaSegreteria::query()->create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'richiedente' => 'Anna', 'argomento' => 'altro', 'oggetto' => 'Prova', 'ultimo_messaggio_il' => now()]);
        }
        RichiestaSegreteria::query()->create(['associazione_id' => $associazione->id, 'socio_id' => $soci[0]->id, 'richiedente' => 'Anna', 'argomento' => 'altro', 'oggetto' => 'Già risposta', 'da_rispondere' => false, 'stato' => RichiestaSegreteria::IN_CORSO, 'ultimo_messaggio_il' => now()]);
        $prendi = fn (Socio $socio, string $inizio, string $fine, bool $disdetto = false) => Appuntamento::query()->create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'inizio' => $inizio, 'fine' => $fine, 'disdetto_il' => $disdetto ? now() : null]);
        // Finito, in corso, più tardi, disdetto, domani
        $prendi($soci[0], '2027-03-02 09:00', '2027-03-02 09:30');
        $prendi($soci[0], '2027-03-02 09:45', '2027-03-02 10:15');
        $prendi($soci[1], '2027-03-02 18:00', '2027-03-02 18:30');
        $prendi($soci[1], '2027-03-02 19:00', '2027-03-02 19:30', true);
        $prendi($soci[0], '2027-03-03 09:00', '2027-03-03 09:30');

        $this->actingAs($staff('segretario'))->get(route('dashboard'))->assertOk()
            ->assertSee('<b>2</b> richieste dei soci a cui rispondere', false)->assertSee(e(route('segreteria.index', ['filtro' => 'da_rispondere'])), false)
            ->assertSee('<b>2</b> appuntamenti di oggi ancora da fare', false);

        // Chi segue una sola sede conta solo quelli dei suoi soci
        $limitato = $staff('segretario');
        $limitato->assegnaSedi([$centro->id]);
        $this->actingAs($limitato->fresh())->get(route('dashboard'))->assertOk()
            ->assertSee('<b>1</b> richiesta di un socio a cui rispondere', false)->assertSee('<b>1</b> appuntamento di oggi ancora da fare', false);

        $senza = $staff('segretario');
        $senza->syncRoles([]);
        $this->actingAs($senza)->get(route('dashboard'))->assertOk()->assertDontSee('a cui rispondere')->assertDontSee('di oggi ancora da fare');

        // A fine agenda l'avviso si spegne
        $this->travelTo('2027-03-02 18:00:00');
        $this->actingAs($staff('segretario'))->get(route('dashboard'))->assertOk()->assertDontSee('di oggi ancora da fare');
    }

    public function test_il_service_worker_non_salva_le_pagine(): void
    {
        $sw = (string) file_get_contents(public_path('service-worker.js'));
        $this->assertStringNotContainsString('DYNAMIC_CACHE', $sw);
        $this->assertStringContainsString("pathname.indexOf('/assets/') === 0", $sw);
        // Una sola pagina fa eccezione, ed è uguale per tutti: quella del check-in (#417)
        $this->assertSame(1, substr_count($sw, 'cache.put(PAGINA_CHECKIN'));
        $this->assertStringContainsString("var PAGINA_CHECKIN = '/checkin';", $sw);
        // Le navigazioni salvate in cache sono solo quelle
        $this->assertSame(2, substr_count($sw, 'cache.put('));
    }

    public function test_i_file_del_check_in_senza_rete_ci_sono_tutti(): void
    {
        preg_match('/PRECACHE_URLS = \[(.*?)\];/s', (string) file_get_contents(public_path('service-worker.js')), $m);
        preg_match_all("/'([^']+)'/", $m[1] ?? '', $url);
        $this->assertNotEmpty($url[1]);
        // Un solo file mancante e il service worker non si installa più
        foreach ($url[1] as $indirizzo) {
            $this->assertFileExists(public_path((string) parse_url($indirizzo, PHP_URL_PATH)), $indirizzo);
        }
        // Tutto quello che /checkin carica è tra i file salvati, font delle icone compreso
        preg_match_all('#(?:src|href)="[^"]*?(/assets/(?:js|vendor)/[^"]+)"#', (string) $this->get('/checkin')->assertOk()->getContent(), $caricati);
        $this->assertCount(5, $caricati[1]);
        $this->assertSame([], array_diff($caricati[1], $url[1]));
        preg_match('/url\("(fonts\/bootstrap-icons\.woff2\?[^"]+)"\)/', (string) file_get_contents(public_path('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css')), $font);
        $this->assertContains('/assets/vendor/bootstrap-icons/font/'.$font[1], $url[1]);
    }
}
