<?php

namespace Tests\Feature\Sistema;

use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\CandidaturaVolontario;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\PrenotazioneSpazio;
use App\Models\Quota;
use App\Models\RichiestaConsultazione;
use App\Models\RichiestaPrestito;
use App\Models\RichiestaRecesso;
use App\Models\RichiestaRegistrazione;
use App\Models\RichiestaSegreteria;
use App\Models\RimborsoPrenotazione;
use App\Models\RimborsoSpese;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Operativita\AvvisiTopbar;
use App\Support\OraItaliana;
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
        Quota::create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'anno' => OraItaliana::oggi()->year, 'importo' => 25, 'data_scadenza' => OraItaliana::giorno()->subDays(5)->toDateString(), 'stato' => 'Da Pagare', 'tipo' => 'Quota Associativa']);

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

    /** @return array<string, int> testo => numero, come nella campanella */
    private function avvisi(Utente $utente, ?string $associazione = null): array
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente);
        session(['associazione_id' => $associazione ?? $utente->associazione_id]);

        return app(AvvisiTopbar::class)->per($utente, true)->pluck('n', 'testo')->all();
    }

    /** @param  list<string>  $permessi */
    private function staff(Associazione $associazione, array $permessi): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $associazione->id]);
        $utente->syncRoles([]);
        $utente->givePermissionTo($permessi);

        return $utente->fresh();
    }

    public function test_un_rimborso_di_tutta_l_associazione_non_avvisa_chi_segue_una_sede(): void
    {
        $this->seed(RolesSeeder::class);
        $associazione = Associazione::factory()->create();
        $base = ['associazione_id' => $associazione->id];
        $centro = Sede::create($base + ['nome' => 'Centro']);
        $evento = Evento::factory()->create($base + ['sede_id' => null]);
        $prenotazione = Prenotazione::factory()->create($base + ['evento_id' => $evento->id]);
        $rimborso = RimborsoPrenotazione::create($base + ['sede_id' => null, 'evento_id' => $evento->id, 'prenotazione_id' => $prenotazione->id, 'versamento_id' => $prenotazione->id, 'importo' => 10, 'motivo' => 'Evento annullato', 'stato' => RimborsoPrenotazione::DA_FARE]);

        $chi = $this->staff($associazione, ['economia.view', 'economia.create']);
        $this->assertSame(['prenotazione da rimborsare' => 1], $this->avvisi($chi));

        $chi->assegnaSedi([$centro->id]);
        $this->assertFalse($chi->fresh()->can('update', $rimborso));
        $this->assertSame([], $this->avvisi($chi->fresh()));
    }

    public function test_recessi_consultazioni_rimborsi_prestiti_spazi_e_candidature(): void
    {
        $this->seed(RolesSeeder::class);
        // Le 10 in Italia
        $this->travelTo('2027-03-02 09:00:00');
        $associazione = Associazione::factory()->create();
        $altra = Associazione::factory()->create();
        [$centro, $mare] = [Sede::create(['associazione_id' => $associazione->id, 'nome' => 'Centro']), Sede::create(['associazione_id' => $associazione->id, 'nome' => 'Mare'])];

        foreach ([[$associazione, $centro->id], [$associazione, $mare->id], [$altra, null]] as [$di, $sede]) {
            $base = ['associazione_id' => $di->id];
            $socio = Socio::factory()->create($base + ['sede_id' => $sede]);
            $delSocio = $base + ['socio_id' => $socio->id];

            // Per ogni voce: una da gestire e almeno una che non lo è più
            RichiestaRecesso::create($delSocio + ['confermata_at' => now()]);
            foreach ([['confermata_at' => null], ['confermata_at' => now(), 'ritirata_at' => now()], ['confermata_at' => now(), 'registrata_at' => now()]] as $date) {
                RichiestaRecesso::create($delSocio + $date);
            }
            foreach ([null, now()] as $chiusa) {
                RichiestaConsultazione::create($delSocio + ['richiedente' => 'Anna', 'libro' => RichiestaConsultazione::LIBRO_SOCI, 'chiusa_il' => $chiusa]);
            }
            foreach ([RimborsoSpese::STATO_RICHIESTO, RimborsoSpese::STATO_APPROVATO, RimborsoSpese::STATO_PAGATO] as $stato) {
                RimborsoSpese::create($delSocio + ['descrizione' => 'Treno', 'voci' => [], 'totale' => 9, 'stato' => $stato]);
            }
            $evento = Evento::factory()->create($base + ['sede_id' => $sede]);
            foreach ([RimborsoPrenotazione::DA_FARE, RimborsoPrenotazione::FATTO] as $stato) {
                $prenotazione = Prenotazione::factory()->create($base + ['evento_id' => $evento->id]);
                RimborsoPrenotazione::create($base + ['sede_id' => $sede, 'evento_id' => $evento->id, 'prenotazione_id' => $prenotazione->id, 'versamento_id' => $prenotazione->id, 'importo' => 10, 'motivo' => 'Evento annullato', 'stato' => $stato]);
            }
            $bene = Attrezzatura::factory()->create($base);
            foreach ([RichiestaPrestito::ATTESA, RichiestaPrestito::APPROVATA, RichiestaPrestito::RIFIUTATA] as $stato) {
                RichiestaPrestito::create($delSocio + ['attrezzatura_id' => $bene->id, 'stato' => $stato]);
            }
            $spazio = Spazio::factory()->create($base + ['sede_id' => $sede]);
            foreach ([['2027-03-02 09:30', '2027-03-02 10:30', PrenotazioneSpazio::STATO_IN_APPROVAZIONE], ['2027-03-05 18:00', '2027-03-05 20:00', PrenotazioneSpazio::STATO_CONFERMATA],
                // Finita alle 9:45 italiane, mai valutata: la pagina non la mostra più
                ['2027-03-02 08:00', '2027-03-02 09:45', PrenotazioneSpazio::STATO_IN_APPROVAZIONE]] as [$dal, $al, $stato]) {
                PrenotazioneSpazio::create($base + ['spazio_id' => $spazio->id, 'titolo' => 'Prove', 'dal' => $dal, 'al' => $al, 'stato' => $stato]);
            }
            foreach ([CandidaturaVolontario::NUOVA, CandidaturaVolontario::COLLOQUIO] as $stato) {
                CandidaturaVolontario::create($base + ['sede_id' => $sede, 'posizione' => 'Doposcuola', 'nome' => 'Anna', 'cognome' => 'Rossi', 'email' => 'anna@example.com', 'data_nascita' => '1990-05-04', 'stato' => $stato]);
            }
        }

        // Permessi di chi può agire => avviso; il primo permesso da solo, o la sola lettura, non basta
        $voci = [
            [['soci.view', 'soci.update'], 'recessi da registrare', 'recesso da registrare', route('cessazioni.index')],
            [['verbali.view', 'verbali.update'], 'richieste di vedere i libri sociali', null, route('consultazioni.index')],
            [['economia.view', 'economia.update'], 'rimborsi da approvare', null, route('rimborsi.index', ['stato' => 'richiesto'])],
            [['economia.view', 'economia.create'], 'prenotazioni da rimborsare', 'prenotazione da rimborsare', route('rimborsi-eventi.index')],
            [['spazi.view', 'spazi.create'], 'richieste di prestito da valutare', 'richiesta di prestito da valutare', route('prestiti.richieste.index')],
            [['spazi.view', 'spazi.update'], 'prenotazioni di spazi da approvare', 'prenotazione di uno spazio da approvare', route('spazi.prenotazioni.index')],
            [['volontari.view', 'volontari.update'], 'nuove candidature da volontario', 'nuova candidatura da volontario', route('volontari.candidature.index', ['stato' => 'nuova'])],
        ];
        foreach ($voci as [$permessi, $tutte, $una, $url]) {
            $chi = $this->staff($associazione, $permessi);
            $this->assertSame([$tutte => 2], $this->avvisi($chi), $tutte);
            // Il numero porta a una pagina che quella persona può aprire
            $this->get(route('dashboard'))->assertOk()->assertSee('<b>2</b> '.$tutte, false)->assertSee('href="'.e($url).'"', false);
            $this->get($url)->assertOk();

            $this->assertSame([], $this->avvisi($this->staff($associazione, [$permessi[0]])), 'Solo lettura: '.$tutte);

            // Chi segue una sede conta solo i suoi; dove i dati sono di tutta l'associazione, niente
            $chi->assegnaSedi([$centro->id]);
            $this->assertSame($una === null ? [] : [$una => 1], $this->avvisi($chi->fresh()), 'Una sede: '.$tutte);
        }

        // Un amministratore vede tutto, il super admin quando entra nell'associazione
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $super = Utente::factory()->superAdmin()->create();
        foreach ([$this->avvisi($admin), $this->avvisi($super, $associazione->id)] as $avvisi) {
            $this->assertEquals(array_fill_keys(array_column($voci, 1), 2), $avvisi);
        }
    }

    public function test_senza_associazione_solo_le_richieste_di_registrazione(): void
    {
        $this->seed(RolesSeeder::class);
        $associazione = Associazione::factory()->create();
        RichiestaRecesso::create(['associazione_id' => $associazione->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $associazione->id])->id, 'confermata_at' => now()]);
        $super = Utente::factory()->superAdmin()->create();
        $this->assertSame([], app(AvvisiTopbar::class)->per($super, false)->all());
        RichiestaRegistrazione::query()->create(['stato' => RichiestaRegistrazione::STATO_IN_ATTESA, 'nome' => 'Circolo del Faro', 'email' => 'circolo@faro.it', 'admin_nome' => 'Ivo', 'admin_cognome' => 'Sala', 'admin_email' => 'ivo@faro.it', 'admin_password_hash' => bcrypt('Password-lunga-1'), 'privacy_accettata_at' => now(), 'email_verificata_at' => now()]);
        $this->assertSame(['associazione chiede di iscriversi'], app(AvvisiTopbar::class)->per($super, false)->pluck('testo')->all());

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $this->assertSame(['recesso da registrare' => 1], $this->avvisi($admin));
        // Con il doppio fattore obbligatorio e non ancora attivo non si contano dati dell'associazione
        $this->assertSame([], app(AvvisiTopbar::class)->per($admin, false)->all());
    }

    public function test_verbali_da_firmare_solo_i_propri_e_con_il_link_ancora_valido(): void
    {
        $this->seed(RolesSeeder::class);
        $this->travelTo('2027-03-02 09:00:00');
        $associazione = Associazione::factory()->create();
        // Chi firma può non avere alcun permesso sui verbali
        $io = $this->staff($associazione, []);
        $altro = $this->staff($associazione, []);
        $riga = function (Utente $utente, ?string $invitato, array $dati = []) use ($associazione) {
            $verbale = Verbale::create(['associazione_id' => $associazione->id, 'titolo' => 'Consiglio', 'data_riunione' => '2027-02-01', 'tipo_riunione' => 'Consiglio Direttivo']);

            return $verbale->firmatari()->create($dati + ['associazione_id' => $associazione->id, 'utente_id' => $utente->id, 'invitato_il' => $invitato]);
        };
        $riga($io, null);
        $riga($io, '2027-02-20 09:00:00', ['firmato_at' => now()]);
        $riga($io, '2027-01-31 09:00:00');
        $riga($altro, '2027-02-20 09:00:00');
        $riga($io, '2027-02-19 09:00:00')->verbale->delete();
        $this->assertSame([], $this->avvisi($io));

        $riga($io, '2027-02-25 09:00:00');
        $this->assertSame(['verbale da firmare' => 1], $this->avvisi($io));
        $vecchia = $riga($io, '2027-02-10 09:00:00');
        $this->assertSame(['verbali da firmare' => 2], $this->avvisi($io));

        // Apre il più vecchio, dalla pagina dove si firma davvero
        $url = app(AvvisiTopbar::class)->per($io, true)->first()['url'];
        $this->assertSame($vecchia->fresh()->link(), $url);
        $this->get($url)->assertOk()->assertSee('Consiglio');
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

    public function test_lo_script_comune_non_scrive_numeri_a_caso_ne_cerca_le_vecchie_notifiche(): void
    {
        $js = (string) file_get_contents(public_path('assets/js/main.js'));
        foreach (['numero_socio', 'Math.random', 'notifications.php', 'loadNotifications'] as $residuo) {
            $this->assertStringNotContainsString($residuo, $js);
        }
        // I moduli usano ancora i messaggi a comparsa
        $this->assertStringContainsString('function showToast(', $js);
    }
}
