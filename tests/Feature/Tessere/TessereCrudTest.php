<?php

namespace Tests\Feature\Tessere;

use App\Models\Associazione;
use App\Models\EmailQueue;
use App\Models\EmailTemplate;
use App\Models\ModelloEsportazione;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TipoSocio;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\TesseraIssuer;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;

class TessereCrudTest extends TessereTestCase
{
    use RefreshDatabase;

    public function test_ospite_viene_rediretto_al_login(): void
    {
        $this->get('/tessere')->assertRedirect('/login');
    }

    public function test_index_mostra_le_tessere_dell_anno_corrente(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);

        $socio = Socio::factory()->create(['associazione_id' => $assoc->id]);
        $tessera = Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $assoc->id,
        ]);

        $response = $this->actingAs($admin)->get('/tessere');

        $response->assertOk();
        $response->assertViewIs('tessere.index');
        $response->assertSee($tessera->numero_tessera);
        $response->assertSee($socio->cognome);
    }

    public function test_i_grafici_si_leggono_anche_senza_vederli(): void
    {
        $assoc = Associazione::factory()->create(['costo_tessera' => 12.5]);
        $tipo = TipoSocio::create(['associazione_id' => $assoc->id, 'nome' => 'Sostenitore', 'costo_tessera' => 12.75]);
        foreach ([$tipo->id, $tipo->id, null] as $tipoId) {
            $socio = Socio::factory()->create(['associazione_id' => $assoc->id, 'tipo_socio_id' => $tipoId]);
            Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $assoc->id]);
        }

        $pagina = $this->actingAs($this->creaAdmin($assoc))->get('/tessere')->assertOk();
        $this->assertSame(2, substr_count((string) $pagina->getContent(), 'role="img" aria-label='));
        $pagina->assertSee(': 3 in tutto. I valori di ogni tipo', false)->assertSee(': 38,00 € in tutto. I valori di ogni tipo', false)
            ->assertSeeInOrder(['<caption class="caption-top">Tesserati per tipo</caption>', '<th scope="row">Sostenitore</th>', '<td class="text-end text-nowrap">2</td>'], false)
            ->assertSeeInOrder(['<caption class="caption-top">Ricavi teorici per tipo</caption>', '<th scope="row">Sostenitore</th>', '<td class="text-end text-nowrap">25,50 €</td>'], false);

        // Senza tessere non c'è né grafico né tabella
        $vuota = Associazione::factory()->create();
        $this->actingAs($this->creaAdmin($vuota))->get('/tessere')->assertOk()->assertDontSee('data-dati-grafico', false);
    }

    public function test_index_in_modalita_ajax_risponde_json_con_count_e_html(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);

        Tessera::factory()->count(2)->create([
            'socio_id' => fn () => Socio::factory()->create(['associazione_id' => $assoc->id])->id,
            'associazione_id' => $assoc->id,
        ]);

        $response = $this->actingAs($admin)->get('/tessere?ajax=1');

        $response->assertOk();
        $response->assertJsonStructure(['count', 'html', 'anno']);
        $this->assertSame(2, $response->json('count'));
    }

    public function test_link_titolo_e_vista_da_salvare_si_possono_allineare_ai_filtri(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $modello = ModelloEsportazione::query()->create(['associazione_id' => $assoc->id, 'user_id' => $admin->id, 'nome' => 'Per ente', 'formato' => 'csv', 'colonne' => [['campo' => 'cognome', 'intestazione' => 'Cognome', 'valore' => null]]]);

        $pagina = (string) $this->actingAs($admin)->get('/tessere?anno=2025&search=Rossi')->assertOk()->getContent();
        // CSV e ogni formato di stampa portano il segno, e partono già dai filtri della pagina
        $this->assertSame(1 + count(FormatoStampaTessera::opzioni()), preg_match_all('/<a\b[^>]*data-link-filtrato[^>]*>/', $pagina, $link));
        foreach ($link[0] as $tag) {
            $this->assertStringContainsString('anno=2025&amp;search=Rossi&amp;stato=all', $tag);
        }
        $this->assertStringContainsString('data-modello-esportazione="'.$modello->id.'"', $pagina);
        $this->assertStringContainsString('<span id="annoTitolo">2025</span>', $pagina);
        // Anche il filtro che non era nell'indirizzo ha il suo campo, vuoto
        foreach (['anno' => '2025', 'search' => 'Rossi', 'stato' => ''] as $campo => $valore) {
            $this->assertStringContainsString('<input type="hidden" name="'.$campo.'" value="'.$valore.'" data-filtro-vista="'.$campo.'">', $pagina);
        }

        // Il titolo dell'anno arriva con l'elenco: con l'anno sociale non è quello del menu
        $this->getJson('/tessere?anno=2024&ajax=1')->assertOk()->assertJsonPath('anno', '2024');
        $assoc->tesseramento()->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_SOCIALE, 'anno_sociale_giorno' => 1, 'anno_sociale_mese' => 9]);
        $this->getJson('/tessere?anno=2024&ajax=1')->assertOk()->assertJsonPath('anno', '2024/2025');
    }

    public function test_i_grafici_arrivano_con_l_elenco_e_seguono_i_filtri(): void
    {
        $assoc = Associazione::factory()->create();
        $tipo = TipoSocio::query()->create(['associazione_id' => $assoc->id, 'nome' => 'Ordinario', 'costo_tessera' => 20]);
        foreach (['Rossi', 'Verdi'] as $cognome) {
            Tessera::factory()->create(['socio_id' => Socio::factory()->create(['associazione_id' => $assoc->id, 'cognome' => $cognome, 'tipo_socio_id' => $tipo->id])->id, 'anno_validita' => 2025, 'stato' => Tessera::STATO_ATTIVA]);
        }
        $this->actingAs($this->creaAdmin($assoc));
        $json = fn (int $cnt, int $ricavi): string => 'data-aggregati="'.e((string) json_encode([['tipo' => 'Ordinario', 'cnt' => $cnt, 'ricavi' => $ricavi]])).'"';

        $this->get('/tessere?anno=2025')->assertOk()->assertSee($json(2, 40), false)->assertSee('Tesserati per tipo, 2025: 2 in tutto');
        $grafici = (string) $this->getJson('/tessere?anno=2025&search=Rossi&ajax=1')->assertOk()->assertJsonPath('count', 1)->json('grafici');
        $this->assertStringContainsString($json(1, 20), $grafici);
        $this->assertStringContainsString('Tesserati per tipo, 2025: 1 in tutto', $grafici);
        $this->assertStringContainsString('Ricavi teorici per tipo, 2025: 20,00 € in tutto', $grafici);

        // Nessuna tessera: nessun grafico, e il contenitore resta per la ricerca dopo
        $this->assertStringNotContainsString('<canvas', (string) $this->getJson('/tessere?anno=2025&search=Nessuno&ajax=1')->assertOk()->json('grafici'));
        $this->get('/tessere?anno=2025&search=Nessuno')->assertOk()->assertSee('id="graficiTessere"', false)->assertDontSee('<canvas', false);
    }

    public function test_creazione_tessera_singola(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $socio = Socio::factory()->create(['associazione_id' => $assoc->id]);

        $response = $this->actingAs($admin)->post('/tessere', [
            'socio_id' => $socio->id,
            'numero_tessera' => '20260042',
            'anno_validita' => 2026,
            'data_emissione' => '2026-06-11',
            'data_scadenza' => '2026-12-31',
            'stato' => 'Attiva',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('tessere', [
            'socio_id' => $socio->id,
            'associazione_id' => $assoc->id,
            'numero_tessera' => '20260042',
            'anno_validita' => 2026,
            'stato' => 'Attiva',
            // tipo_scadenza forzato dal default dell'associazione
            'tipo_scadenza' => 'solare',
        ]);

        // qr_code_url persistito all'emissione
        $tessera = Tessera::allTenants()->where('numero_tessera', '20260042')->first();
        $this->assertNotEmpty($tessera->qr_code_url);
        $this->assertStringContainsString('/verifica-tessera/'.$tessera->id, $tessera->qr_code_url);
    }

    public function test_data_scadenza_calcolata_se_assente_tipo_annuale(): void
    {
        $assoc = Associazione::factory()->scadenzaAnnuale()->create();
        $admin = $this->creaAdmin($assoc);
        $socio = Socio::factory()->create(['associazione_id' => $assoc->id]);

        $this->actingAs($admin)->post('/tessere', [
            'socio_id' => $socio->id,
            'numero_tessera' => 'T-001',
            'anno_validita' => (int) OraItaliana::oggi()->year,
            'data_emissione' => OraItaliana::oggi()->toDateString(),
            'data_scadenza' => '',
            'stato' => 'Attiva',
        ])->assertRedirect();

        $tessera = Tessera::allTenants()->where('numero_tessera', 'T-001')->first();
        $this->assertSame('annuale', $tessera->tipo_scadenza);
        $this->assertSame(OraItaliana::giorno()->addYear()->toDateString(), $tessera->data_scadenza->toDateString());
    }

    public function test_validazione_socio_di_altra_associazione_rifiutato(): void
    {
        $assocA = Associazione::factory()->create();
        $assocB = Associazione::factory()->create();
        $admin = $this->creaAdmin($assocA);
        $socioB = Socio::factory()->create(['associazione_id' => $assocB->id]);

        $response = $this->actingAs($admin)->post('/tessere', [
            'socio_id' => $socioB->id,
            'numero_tessera' => '20260001',
            'anno_validita' => 2026,
            'data_emissione' => '2026-06-11',
            'stato' => 'Attiva',
        ]);

        $response->assertSessionHasErrors('socio_id');
        $this->assertDatabaseCount('tessere', 0);
    }

    public function test_validazione_numero_tessera_duplicato_nella_stessa_associazione(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $socio = Socio::factory()->create(['associazione_id' => $assoc->id]);

        Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $assoc->id,
            'numero_tessera' => '20260001',
        ]);

        $response = $this->actingAs($admin)->post('/tessere', [
            'socio_id' => $socio->id,
            'numero_tessera' => '20260001',
            'anno_validita' => 2026,
            'data_emissione' => '2026-06-11',
            'stato' => 'Attiva',
        ]);

        $response->assertSessionHasErrors('numero_tessera');
    }

    public function test_stato_scaduta_non_accettato_da_input_utente(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $socio = Socio::factory()->create(['associazione_id' => $assoc->id]);

        $response = $this->actingAs($admin)->post('/tessere', [
            'socio_id' => $socio->id,
            'numero_tessera' => '20260001',
            'anno_validita' => 2026,
            'data_emissione' => '2026-06-11',
            'stato' => 'Scaduta',
        ]);

        $response->assertSessionHasErrors('stato');
    }

    public function test_modifica_tessera(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $socio = Socio::factory()->create(['associazione_id' => $assoc->id]);
        $tessera = Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $assoc->id,
        ]);

        $response = $this->actingAs($admin)->put('/tessere/'.$tessera->id, [
            'socio_id' => $socio->id,
            'numero_tessera' => 'NUOVO-99',
            'anno_validita' => $tessera->anno_validita,
            'data_emissione' => $tessera->data_emissione->toDateString(),
            'data_scadenza' => $tessera->data_scadenza->toDateString(),
            'stato' => 'Sospesa',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('tessere', [
            'id' => $tessera->id,
            'numero_tessera' => 'NUOVO-99',
            'stato' => 'Sospesa',
        ]);
    }

    public function test_eliminazione_tessera(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $tessera = Tessera::factory()->create([
            'socio_id' => fn () => Socio::factory()->create(['associazione_id' => $assoc->id])->id,
            'associazione_id' => $assoc->id,
        ]);

        $this->actingAs($admin)
            ->delete('/tessere/'.$tessera->id)
            ->assertRedirect();

        $this->assertDatabaseMissing('tessere', ['id' => $tessera->id]);
    }

    public function test_isolamento_tenant_admin_di_a_non_vede_ne_modifica_tessere_di_b(): void
    {
        $assocA = Associazione::factory()->create();
        $assocB = Associazione::factory()->create();
        $adminA = $this->creaAdmin($assocA);

        $socioB = Socio::factory()->create(['associazione_id' => $assocB->id]);
        $tesseraB = Tessera::factory()->create([
            'socio_id' => $socioB->id,
            'associazione_id' => $assocB->id,
        ]);

        // Non compare nella lista
        $this->actingAs($adminA)
            ->get('/tessere')
            ->assertOk()
            ->assertDontSee($tesseraB->numero_tessera);

        // Update e delete → 404 (global scope sul route binding)
        $this->actingAs($adminA)->put('/tessere/'.$tesseraB->id, [
            'socio_id' => $socioB->id,
            'numero_tessera' => 'HACK',
            'anno_validita' => 2026,
            'data_emissione' => '2026-01-01',
            'stato' => 'Attiva',
        ])->assertNotFound();

        $this->actingAs($adminA)->delete('/tessere/'.$tesseraB->id)->assertNotFound();
        $this->assertDatabaseHas('tessere', ['id' => $tesseraB->id, 'numero_tessera' => $tesseraB->numero_tessera]);
    }

    public function test_filtro_stato_attiva_esclude_le_tessere_scadute_di_fatto(): void
    {
        $assoc = Associazione::factory()->create();
        $admin = $this->creaAdmin($assoc);
        $socio = Socio::factory()->create(['associazione_id' => $assoc->id]);

        $valida = Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $assoc->id,
            'numero_tessera' => 'VALIDA-1',
        ]);

        // Attiva sul DB ma con data scadenza superata (stesso anno)
        Tessera::factory()->create([
            'socio_id' => Socio::factory()->create(['associazione_id' => $assoc->id])->id,
            'associazione_id' => $assoc->id,
            'numero_tessera' => 'SCADUTA-1',
            'stato' => 'Attiva',
            'data_emissione' => OraItaliana::giorno()->subMonths(2)->toDateString(),
            'data_scadenza' => OraItaliana::giorno()->subDay()->toDateString(),
        ]);

        $response = $this->actingAs($admin)->get('/tessere?stato=Attiva&ajax=1');

        $response->assertOk();
        $this->assertSame(1, $response->json('count'));
        $this->assertStringContainsString('VALIDA-1', $response->json('html'));

        $response = $this->actingAs($admin)->get('/tessere?stato=Scaduta&ajax=1');
        $this->assertSame(1, $response->json('count'));
        $this->assertStringContainsString('SCADUTA-1', $response->json('html'));
    }

    /**
     * I dati del socio entrano nel body_html della coda: devono arrivare
     * HTML-escaped (un nome con markup non può iniettare HTML nell'email).
     */
    public function test_email_di_rinnovo_in_coda_ha_i_dati_del_socio_escapati(): void
    {
        $assoc = Associazione::factory()->create();
        SmtpSetting::create([
            'associazione_id' => $assoc->id,
            'smtp_host' => 'smtp.test',
            'smtp_pass_encrypted' => 'x',
            'auto_rinnovo_tessera' => true,
        ]);
        EmailTemplate::create([
            'associazione_id' => $assoc->id,
            'codice' => 'rinnovo_tessera',
            'nome' => 'Rinnovo',
            'oggetto' => 'Rinnovo tessera {NUMERO_TESSERA} per {NOME}',
            'corpo_html' => '<p>Ciao {NOME} {COGNOME} ({NOME_COMPLETO}), tessera {NUMERO_TESSERA} di {ASSOCIAZIONE_NOME} valida fino al {DATA_SCADENZA}.</p>',
            'attivo' => true,
        ]);
        $socio = Socio::factory()->create([
            'associazione_id' => $assoc->id,
            'nome' => '<b>Mario</b>',
            'cognome' => 'Rossi<script>alert(1)</script>',
            'email' => 'mario@example.test',
        ]);

        $tessera = app(TesseraIssuer::class)->emetti($socio, [], accodaEmail: true);

        $email = EmailQueue::allTenants()->where('socio_id', $socio->id)->sole();
        $this->assertStringContainsString('&lt;b&gt;Mario&lt;/b&gt;', $email->body_html);
        $this->assertStringContainsString('Rossi&lt;script&gt;', $email->body_html);
        $this->assertStringNotContainsString('<b>Mario</b>', $email->body_html);
        $this->assertStringNotContainsString('<script>', $email->body_html);
        $this->assertStringContainsString($tessera->numero_tessera, $email->body_html);
        $this->assertStringContainsString($tessera->data_scadenza->format('d/m/Y'), $email->body_html);
        // L'oggetto è testo semplice: niente entità HTML
        $this->assertSame('Rinnovo tessera '.$tessera->numero_tessera.' per <b>Mario</b>', $email->subject);
    }
}
