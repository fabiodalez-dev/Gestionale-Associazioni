<?php

namespace Tests\Feature\Operativita;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\Bando;
use App\Models\Progetto;
use App\Models\RegistrazioneProtocollo;
use App\Models\RichiestaSegreteria;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Operativita\PagineDelMenu;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Ricerca globale: tutte le pagine del menu e i gruppi protocollo, verbali, inventario, progetti e richieste (#378). */
class RicercaPagineEDatiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->travelTo('2026-12-30 10:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->admin = $this->staff(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
    }

    private function staff(string $ruolo): Utente
    {
        $fabbrica = $ruolo === Utente::RUOLO_ADMIN_ASSOCIAZIONE ? Utente::factory()->adminAssociazione() : Utente::factory()->operatore();
        $utente = $fabbrica->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    /** @return list<array{titolo: string, sottotitolo: string, url: string}> */
    private function cerca(string $q, string $gruppo): array
    {
        $gruppi = $this->getJson(route('ricerca-globale', ['q' => $q]))->assertOk()->json('gruppi');

        return collect($gruppi)->firstWhere('gruppo', $gruppo)['risultati'] ?? [];
    }

    /** @return list<string> */
    private function titoli(string $q, string $gruppo): array
    {
        return array_column($this->cerca($q, $gruppo), 'titolo');
    }

    /** @param  array<string, mixed>  $dati */
    private function registra(array $dati = [], ?Associazione $associazione = null): RegistrazioneProtocollo
    {
        return RegistrazioneProtocollo::registra(($associazione ?? $this->associazione)->id, $dati + ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-01', 'corrispondente' => 'Comune di Rovigo', 'oggetto' => 'Concessione della sala']);
    }

    public function test_ogni_pagina_del_menu_si_trova_con_il_suo_titolo(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])->get(route('dashboard'))->assertOk();
        $pagine = app(PagineDelMenu::class)->per($this->admin);

        $this->assertGreaterThan(50, count($pagine));
        foreach (['Protocollo', 'Riunioni e assemblee', 'Estratto conto', 'Bandi', 'Webhook', 'Chiavi API', 'Nuovo socio', 'Verbali', 'Passaggi di consegne', 'Impostazioni', 'Ruoli e permessi'] as $titolo) {
            $this->assertContains($titolo, array_column($pagine, 'titolo'), $titolo);
        }
        // Nessun numero di cose da fare nei titoli e nessuna voce che apre solo un gruppo
        foreach ($pagine as $pagina) {
            $this->assertDoesNotMatchRegularExpression('/\s\d+$/', $pagina['titolo']);
            $this->assertStringStartsWith('http', $pagina['url']);
        }
        // Quello che il menu non gli mostra non lo trova neanche la ricerca
        $this->assertNotContains('Backup', array_column($pagine, 'titolo'));
        $this->assertNotContains('Utenti', array_column($pagine, 'titolo'));
    }

    public function test_il_titolo_uguale_viene_prima_e_i_sinonimi_dopo(): void
    {
        $this->actingAs($this->admin);

        $this->assertSame('Soci', $this->titoli('soci', 'Pagine')[0]);
        $this->assertSame('Protocollo', $this->titoli('PROTOCOLLO', 'Pagine')[0]);
        // Accenti e parole in un altro ordine
        $this->assertContains('Attività', $this->titoli('attivita', 'Pagine'));
        $this->assertContains('Riunioni e assemblee', $this->titoli('assemblee riunioni', 'Pagine'));
        $this->assertContains('Estratto conto', $this->titoli('bonifici', 'Pagine'));
        $this->assertLessThanOrEqual(6, count($this->titoli('re', 'Pagine')));
        $this->assertSame([], $this->titoli('zzzz', 'Pagine'));
    }

    public function test_i_passaggi_di_consegne_non_si_trovano_se_si_seguono_solo_alcune_sedi(): void
    {
        $persona = $this->staff(Utente::RUOLO_OPERATORE);
        $persona->syncRoles([]);
        $persona->givePermissionTo('struttura.update');
        $this->actingAs($persona->fresh());
        $this->assertSame(['Passaggi di consegne'], $this->titoli('passaggi di consegne', 'Pagine'));
        $this->get(route('passaggi-consegne.index'))->assertOk();

        $persona->assegnaSedi([Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro'])->id]);
        $this->actingAs($persona->fresh());
        $this->assertSame([], $this->titoli('passaggi di consegne', 'Pagine'));
    }

    public function test_chi_ha_pochi_permessi_trova_solo_le_pagine_che_vede_nel_menu(): void
    {
        $operatore = $this->staff(Utente::RUOLO_OPERATORE);
        $operatore->syncRoles([]);
        $operatore->givePermissionTo('soci.view');
        $menu = $this->actingAs($operatore)->get(route('dashboard'))->assertOk();

        $pagine = app(PagineDelMenu::class)->per($operatore);
        $this->assertContains('Soci', array_column($pagine, 'titolo'));
        foreach (['Nuovo socio', 'Scadenze', 'Verbali', 'Passaggi di consegne', 'Protocollo', 'Prima nota', 'Impostazioni', 'Utenti', 'Chiavi API'] as $vietata) {
            $this->assertNotContains($vietata, array_column($pagine, 'titolo'), $vietata);
        }
        foreach ($pagine as $pagina) {
            $menu->assertSee('href="'.e($pagina['url']).'"', false);
        }
    }

    public function test_senza_associazione_il_super_admin_trova_solo_le_pagine_di_sistema(): void
    {
        $this->registra();
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'cognome' => 'Backuppi']);
        $superAdmin = Utente::factory()->superAdmin()->create();
        $this->actingAs($superAdmin);

        $this->assertSame(['Backup'], $this->titoli('backup', 'Pagine'));
        $this->assertSame(['Pagine'], array_column($this->getJson(route('ricerca-globale', ['q' => 'backup']))->json('gruppi'), 'gruppo'));
        $this->getJson(route('ricerca-globale', ['q' => 'Concessione']))->assertOk()->assertJsonPath('gruppi', []);
        $this->assertSame([], $this->titoli('nuovo socio', 'Pagine'));

        // Scelta un'associazione tornano i suoi dati
        $this->withSession(['associazione_id' => $this->associazione->id]);
        $this->assertCount(1, $this->cerca('Concessione', 'Protocollo'));
        // Le altre pagine continuano a chiedere un'associazione
        $this->withSession(['associazione_id' => null])->get(route('soci.index'))->assertRedirect(route('dashboard'));
    }

    public function test_protocollo_per_numero_e_per_testo(): void
    {
        $altra = Associazione::factory()->create();
        $this->registra(['oggetto' => 'Concessione altrui'], $altra);
        $prima = $this->registra();
        $this->registra(['oggetto' => 'Rinnovo polizza', 'corrispondente' => 'Assicurazioni 100%', 'riferimento' => 'POL-77']);
        $this->actingAs($this->admin);

        // Con e senza zeri davanti, e solo quel numero
        foreach (['1/2026', '0001/2026'] as $numero) {
            $trovate = $this->cerca($numero, 'Protocollo');
            $this->assertCount(1, $trovate);
            $this->assertSame(route('protocollo.index', ['anno' => 2026, 'cerca' => $prima->numero_completo]), $trovate[0]['url']);
        }
        $this->assertSame([], $this->cerca('1/2025', 'Protocollo'));
        $this->assertCount(1, $this->cerca('Concessione', 'Protocollo'));
        $this->assertCount(1, $this->cerca('Comune di Rov', 'Protocollo'));
        $this->assertCount(1, $this->cerca('pol-77', 'Protocollo'));
        // «%» è testo, non «qualunque cosa»
        $this->assertSame([], $this->cerca('Concessione%sala', 'Protocollo'));
        $this->get($this->cerca('0001/2026', 'Protocollo')[0]['url'])->assertOk()->assertSee('Concessione della sala')->assertDontSee('Rinnovo polizza');
    }

    public function test_verbali_per_numero_titolo_e_delibera(): void
    {
        $verbale = Verbale::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Assemblea di marzo', 'numero' => 3, 'anno' => 2026, 'data_riunione' => '2026-03-01', 'tipo_riunione' => 'Assemblea', 'deliberazioni' => 'Si approva il bilancio']);
        Verbale::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Consiglio', 'numero' => 3, 'anno' => 2025, 'data_riunione' => '2025-03-01', 'tipo_riunione' => 'Consiglio']);
        $this->actingAs($this->admin);

        foreach (['3/2026', 'di marzo', 'approva il bilancio'] as $q) {
            $this->assertSame(['Assemblea di marzo'], $this->titoli($q, 'Verbali'), $q);
        }
        $this->get($this->cerca('3/2026', 'Verbali')[0]['url'])->assertOk()->assertSee($verbale->titolo)->assertDontSee('3/2025');
    }

    public function test_inventario_mezzi_progetti_e_bandi(): void
    {
        $proiettore = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Proiettore', 'codice_inventario' => 'INV-042', 'mezzo' => false]);
        $furgone = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Furgone', 'codice_inventario' => 'INV-043', 'mezzo' => true, 'targa' => 'AB123CD']);
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Quartiere vivo']);
        $bando = Bando::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Quartiere sicuro', 'ente' => 'Regione Veneto', 'stato' => 'vinto']);
        $this->actingAs($this->admin);

        $this->assertSame(route('attrezzature.show', $proiettore), $this->cerca('inv-042', 'Inventario e mezzi')[0]['url']);
        $this->assertSame([['titolo' => 'Furgone', 'sottotitolo' => 'Mezzo · INV-043 · AB123CD', 'url' => route('mezzi.show', $furgone)]], $this->cerca('ab123', 'Inventario e mezzi'));
        $this->assertSame([route('progetti.show', $progetto), route('bandi.show', $bando)], array_column($this->cerca('Quartiere', 'Progetti e bandi'), 'url'));
        $this->assertSame(['Quartiere sicuro'], $this->titoli('Regione', 'Progetti e bandi'));
        foreach (['INV-042' => 'Inventario e mezzi', 'ab123' => 'Inventario e mezzi', 'Quartiere' => 'Progetti e bandi'] as $q => $gruppo) {
            foreach ($this->cerca($q, $gruppo) as $risultato) {
                $this->get($risultato['url'])->assertOk();
            }
        }
    }

    public function test_richieste_dei_soci_nel_perimetro_delle_sedi(): void
    {
        [$centro, $mare] = [Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']), Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Mare'])];
        foreach ([[$centro, 'Certificato per il Comune'], [$mare, 'Certificato per la scuola']] as [$sede, $oggetto]) {
            $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id]);
            RichiestaSegreteria::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'richiedente' => 'Anna Neri', 'argomento' => 'altro', 'oggetto' => $oggetto, 'stato' => 'aperta', 'da_rispondere' => true, 'ultimo_messaggio_il' => now()]);
        }

        $this->actingAs($this->admin);
        $this->assertCount(2, $this->cerca('Certificato', 'Richieste dei soci'));
        $this->assertCount(2, $this->cerca('anna neri', 'Richieste dei soci'));

        // Un amministratore non è mai limitato a una sede: serve un altro ruolo
        $limitata = $this->staff('segretario');
        $limitata->assegnaSedi([$centro->id]);
        $this->actingAs($limitata->fresh());
        $this->assertSame(['Certificato per il Comune'], $this->titoli('Certificato', 'Richieste dei soci'));
    }

    public function test_senza_permesso_i_nuovi_gruppi_non_ci_sono(): void
    {
        $this->registra(['oggetto' => 'Prova']);
        Verbale::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Prova', 'numero' => 1, 'anno' => 2026, 'data_riunione' => '2026-03-01', 'tipo_riunione' => 'Assemblea']);
        Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Prova']);
        Progetto::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Prova']);
        $this->actingAs($this->admin);
        $this->assertSame(['Protocollo', 'Verbali', 'Inventario e mezzi', 'Progetti e bandi'], array_column($this->getJson(route('ricerca-globale', ['q' => 'prova']))->json('gruppi'), 'gruppo'));

        $operatore = $this->staff(Utente::RUOLO_OPERATORE);
        $operatore->syncRoles([]);
        $this->actingAs($operatore)->getJson(route('ricerca-globale', ['q' => 'prova']))->assertOk()->assertJsonPath('gruppi', []);
    }
}
