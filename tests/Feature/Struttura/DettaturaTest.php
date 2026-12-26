<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Settings\DettaturaSettings;
use App\Support\RuoliAssociazione;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** Dettatura vocale (issue #213): chi riceve script e microfono, chi la accende e in quali campi. */
class DettaturaTest extends TestCase
{
    use RefreshDatabase;

    private const CHIUSO = 'geolocation=(), microphone=(), camera=()';

    private const APERTO = 'geolocation=(), microphone=(self), camera=()';

    /** Gli unici campi in cui si detta: prima di aggiungerne uno, controlla che non raccolga dati delicati. */
    private const CAMPI = [
        'comunicazione/annunci/form.blade.php' => ['corpo_html'],
        'comunicazione/lettere/index.blade.php' => ['testo'],
        'comunicazione/soci/_invia-email.blade.php' => ['invia-email-corpo'],
        'documenti-verbali-scadenze/verbali/index.blade.php' => ['ordine_del_giorno', 'deliberazioni'],
        'email/comunicazioni.blade.php' => ['gjs-editor'],
    ];

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create(['nome' => 'Circolo Aurora', 'frontend_pubblico_attivo' => true]);
    }

    private function accendi(?Associazione $associazione = null): void
    {
        ($associazione ?? $this->associazione)->impostazioni(DettaturaSettings::class)->aggiorna(['attiva' => true]);
    }

    private function amministratore(?Associazione $associazione = null): Utente
    {
        $utente = Utente::factory()->create(['associazione_id' => ($associazione ?? $this->associazione)->id]);
        $utente->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);

        return $utente;
    }

    private function operatore(string ...$cariche): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles($cariche);

        return $utente;
    }

    private function apri(Utente $utente, string $url): TestResponse
    {
        return $this->actingAs($utente, 'web')->withSession(['associazione_id' => $utente->associazione_id ?? $this->associazione->id])->get($url)->assertOk();
    }

    private function assertDetta(TestResponse $risposta): void
    {
        $risposta->assertHeader('Permissions-Policy', self::APERTO)->assertSee('assets/js/dettatura.js', false);
        $this->assertSame(1, substr_count((string) $risposta->getContent(), 'assets/js/dettatura.js'));
    }

    private function assertNonDetta(TestResponse $risposta): void
    {
        $risposta->assertHeader('Permissions-Policy', self::CHIUSO)->assertDontSee('assets/js/dettatura.js', false);
    }

    public function test_spenta_in_partenza_non_da_niente_a_nessuno(): void
    {
        $this->assertNonDetta($this->apri($this->amministratore(), route('verbali.index')));
        $this->assertNonDetta($this->apri($this->operatore('segretario', 'dettatura'), route('verbali.index')));
    }

    public function test_accesa_serve_il_permesso(): void
    {
        $this->accendi();

        foreach (['presidente', 'segretario', 'operatore'] as $carica) {
            $this->assertNonDetta($this->apri($this->operatore($carica), route('verbali.index')));
        }
        $this->assertDetta($this->apri($this->operatore('segretario', 'dettatura'), route('verbali.index')));
        $this->assertDetta($this->apri($this->amministratore(), route('verbali.index')));
    }

    public function test_il_microfono_si_apre_in_ogni_pagina_con_un_campo_dettabile_e_solo_li(): void
    {
        $this->accendi();
        $utente = $this->operatore('segretario', 'dettatura');
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Anna', 'cognome' => 'Verdi', 'email' => 'anna.verdi@example.com']);

        foreach ([route('verbali.index'), route('comunicazioni.index'), route('annunci.create'), route('lettere.index'), route('soci.show', $socio)] as $url) {
            $this->assertDetta($this->apri($utente, $url));
        }
        foreach ([route('dashboard'), route('soci.index'), route('soci.edit', $socio), route('annunci.index')] as $url) {
            $this->assertNonDetta($this->apri($utente, $url));
        }
        // Senza email non c'è il modulo, e quindi neanche il microfono
        $socio->update(['email' => null]);
        $this->assertNonDetta($this->apri($utente, route('soci.show', $socio)));
        // Chi legge i verbali ma non li scrive non ha campi in cui dettare
        $this->assertNonDetta($this->apri($this->operatore('consigliere', 'dettatura'), route('verbali.index')));
    }

    public function test_la_csp_resta_quella_di_prima(): void
    {
        $utente = $this->operatore('segretario', 'dettatura');
        $csp = fn (): string => (string) preg_replace("/'nonce-[^']+'/", 'NONCE', (string) $this->apri($utente, route('verbali.index'))->headers->get('Content-Security-Policy'));
        $prima = $csp();
        $this->accendi();

        $this->assertNotSame('', $prima);
        $this->assertSame($prima, $csp());
    }

    public function test_vale_solo_per_l_associazione_che_l_ha_accesa(): void
    {
        $altra = Associazione::factory()->create(['nome' => 'Banda Musicale']);
        $this->accendi($altra);

        $this->assertNonDetta($this->apri($this->operatore('segretario', 'dettatura'), route('verbali.index')));
        $this->assertDetta($this->apri($this->amministratore($altra), route('verbali.index')));
        $this->assertFalse($this->operatore('dettatura')->can('usaDettatura', $altra));
        $this->assertFalse(Associazione::query()->findOrFail($this->associazione->id)->impostazioni(DettaturaSettings::class)->attiva);
    }

    public function test_sito_accesso_area_soci_e_scanner_restano_chiusi(): void
    {
        $this->accendi();
        foreach (['/login', '/a/'.$this->associazione->slug, '/a/'.$this->associazione->slug.'/iscriviti'] as $url) {
            $this->assertNonDetta($this->get($url)->assertOk());
        }

        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Luca', 'cognome' => 'Bruni']);
        $this->assertNonDetta($this->actingAs($socio, 'socio')->get(route('area-soci.dashboard'))->assertOk());

        $this->apri($this->amministratore(), '/tessere/checkin')
            ->assertHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=(self)')
            ->assertDontSee('assets/js/dettatura.js', false);
    }

    public function test_la_accende_solo_l_amministratore(): void
    {
        foreach (['presidente', 'segretario', 'dettatura'] as $carica) {
            $this->actingAs($this->operatore($carica), 'web')->post(route('configurazioni.dettatura'), ['attiva' => '1'])->assertForbidden();
        }
        $this->assertFalse(DettaturaSettings::per($this->associazione)->attiva);

        $admin = $this->amministratore();
        $pagina = route('configurazioni.index', ['section' => 'dettatura']);
        $this->apri($admin, $pagina)->assertSee('resta sul dispositivo')->assertSee('Spenta');
        $this->post(route('configurazioni.dettatura'), ['attiva' => '1'])->assertRedirect($pagina);
        $this->assertTrue(DettaturaSettings::per($this->associazione)->attiva);
        $this->post(route('configurazioni.dettatura'))->assertRedirect($pagina);
        $this->assertFalse(DettaturaSettings::per($this->associazione)->attiva);
    }

    public function test_il_permesso_c_e_ma_non_lo_ha_nessuna_carica_di_prima(): void
    {
        $this->assertTrue(Permission::query()->where('name', 'dettatura.usa')->exists());
        $conPermesso = array_values(array_filter(RuoliAssociazione::ruoli(), fn (string $r): bool => in_array('dettatura.usa', RuoliAssociazione::permessi($r), true)));
        $this->assertEqualsCanonicalizing(['super_admin', 'admin_associazione', 'dettatura'], $conPermesso);
        $this->assertEqualsCanonicalizing(['dettatura.usa', 'manuale.view'], RuoliAssociazione::permessi('dettatura'));

        // L'amministratore lo dà alla persona, insieme alla carica che ha già
        $operatore = $this->operatore('segretario');
        $this->assertFalse($operatore->can('dettatura.usa'));
        $this->apri($this->amministratore(), route('ruoli.index'))->assertSee('Dettatura vocale')->assertSee('Dettare a voce i testi lunghi');
        $this->put(route('ruoli.update', $operatore), ['ruoli' => ['segretario', 'dettatura']])->assertSessionHasNoErrors();
        $this->assertTrue($operatore->fresh()->can('dettatura.usa'));
    }

    public function test_si_detta_solo_nei_campi_dell_elenco(): void
    {
        $trovati = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            $testo = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $file->getContents());
            if (! str_contains($testo, 'data-dettatura')) {
                continue;
            }
            $vista = str_replace('\\', '/', $file->getRelativePathname());
            preg_match_all('/<(?:textarea|div)\b(?:[^>]|(?<=[-=])>)*\bdata-dettatura\b/', $testo, $campi);
            // Ogni attributo sta in un campo riconosciuto, con il suo id
            $this->assertCount(substr_count($testo, 'data-dettatura'), $campi[0], $vista);
            foreach ($campi[0] as $campo) {
                $this->assertSame(1, preg_match('/\bid="([^"]+)"/', $campo, $id), $vista);
                $trovati[$vista][] = $id[1];
            }
            $this->assertStringContainsString("@include('partials.dettatura')", $testo, $vista);
        }
        ksort($trovati);

        $this->assertSame(self::CAMPI, $trovati);
    }

    /** @return array<string, array{string}> */
    public static function campiVietati(): array
    {
        return [
            'infortuni' => ['adempimenti/infortunio.blade.php'],
            'segnalazioni' => ['adempimenti/segnalazioni.blade.php'],
            'segnalazione dal sito' => ['pubblico/safeguarding.blade.php'],
            'scheda del minore' => ['pubblico/account/scheda-minore.blade.php'],
            'note del socio' => ['soci/partials/form.blade.php'],
            'nuovo socio' => ['soci/create.blade.php'],
            'note in scheda' => ['operativita/_tab-note.blade.php'],
            'beneficiari' => ['beneficiari/edit.blade.php'],
        ];
    }

    #[DataProvider('campiVietati')]
    public function test_mai_nei_moduli_con_dati_delicati(string $vista): void
    {
        $this->assertStringNotContainsString('dettatura', (string) file_get_contents(resource_path('views/'.$vista)));
    }
}
