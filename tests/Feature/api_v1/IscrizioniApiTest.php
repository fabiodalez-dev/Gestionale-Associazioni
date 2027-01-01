<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\Consenso;
use App\Models\Documento;
use App\Models\IscrizioneDaConfermare;
use App\Models\RichiestaIscrizione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Utente;
use App\Models\ValoreCampoPersonalizzato;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Notifications\Iscrizioni\ConfermaEmailIscrizioneNotification;
use App\Notifications\Iscrizioni\ConfermaRichiestaInviataNotification;
use App\Notifications\Iscrizioni\RichiestaIscrizioneRicevutaNotification;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Settings\AsdSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/** Domande di iscrizione via API v1 (#325). */
class IscrizioniApiTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private const CONSENSI = [
        ['chiave' => 'regolamento', 'testo' => 'Accetto il regolamento.', 'obbligatorio' => true, 'link_url' => null],
        ['chiave' => 'foto', 'testo' => 'Potete pubblicare le mie foto.', 'obbligatorio' => false, 'link_url' => null],
    ];

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Queue::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->associazione = Associazione::factory()->create(['slug' => 'faro', 'frontend_pubblico_attivo' => true, 'iscrizioni_socio_aperte' => true, 'modalita_iscrizione' => 'preiscrizione']);
        $this->chiave($this->associazione, 'prova');
    }

    /** @param list<string> $permessi */
    private function chiave(?Associazione $associazione, string $segreto, array $permessi = ['iscrizioni:read', 'iscrizioni:write']): ApiKey
    {
        return ApiKey::create(['associazione_id' => $associazione?->id, 'globale' => $associazione === null, 'api_key' => $segreto, 'nome' => 'Sito', 'permessi' => $permessi, 'attiva' => true]);
    }

    /**
     * @param  array<string, mixed>  $altro
     * @return array<string, mixed>
     */
    private function dati(array $altro = []): array
    {
        return $altro + ['nome' => 'Anna', 'cognome' => 'Blu', 'email' => 'anna@example.com', 'telefono' => '3331234567', 'data_nascita' => '1990-05-10', 'privacy' => true];
    }

    /** @param array<string, mixed> $dati */
    private function invia(array $dati, string $segreto = 'prova'): TestResponse
    {
        return $this->postJson('/api/v1/iscrizioni', $dati, ['X-API-Key' => $segreto]);
    }

    private function campo(string $nome, string $tipo, bool $obbligatorio = false, ?string $opzioni = null): CampoPersonalizzato
    {
        $campo = CampoPersonalizzato::create(['associazione_id' => $this->associazione->id, 'nome_campo' => $nome, 'tipo_campo' => $tipo, 'obbligatorio' => $obbligatorio, 'opzioni' => $opzioni, 'ordine' => 0]);
        $config = $this->associazione->iscrizioni()->iscrizione_form_config ?? [];
        $config['campi_personalizzati'][] = $campo->id;
        $this->associazione->iscrizioni()->aggiorna(['iscrizione_form_config' => $config]);

        return $campo;
    }

    // ---- Invio con conferma ----

    public function test_di_base_la_domanda_nasce_solo_dopo_il_clic(): void
    {
        Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->associazione->moduli()->aggiorna(['consensi' => self::CONSENSI]);

        $this->invia($this->dati(['consensi' => ['regolamento' => true]]))->assertStatus(202)->assertJsonPath('stato', 'da_confermare');

        $this->assertSame(0, Socio::query()->withoutGlobalScopes()->count());
        Notification::assertSentOnDemand(ConfermaEmailIscrizioneNotification::class, fn ($n, array $canali, AnonymousNotifiable $a): bool => $a->routes['mail'] === 'anna@example.com' && $n->nome === 'Anna');
        Notification::assertNothingSentTo(Utente::query()->sole());

        $pendente = IscrizioneDaConfermare::query()->withoutGlobalScopes()->sole();
        $this->get(app(FormIscrizioneService::class)->linkConferma($pendente, $this->associazione))->assertRedirect();

        $richiesta = RichiestaIscrizione::query()->withoutGlobalScopes()->sole();
        $this->assertSame([RichiestaIscrizione::STATO_IN_ATTESA, 'anna@example.com'], [$richiesta->stato, $richiesta->socio?->email]);
        // L'IP di chi apre il link non è quello di chi ha dato i consensi
        $consensi = Consenso::query()->withoutGlobalScopes()->get();
        $this->assertSame([['api', null]], $consensi->map(fn (Consenso $c): array => [$c->origine, $c->ip])->unique()->values()->all());
        $this->assertSame(['privacy' => true, 'regolamento' => true, 'foto' => false], $consensi->pluck('accettato', 'chiave')->all());
        $this->assertArrayNotHasKey('origine', $richiesta->dati_form);
        $this->assertStringContainsString('via API', StoricoAttivitaSocio::query()->withoutGlobalScopes()->sole()->descrizione);
    }

    public function test_la_risposta_non_dice_se_l_email_e_gia_di_un_socio(): void
    {
        $nuova = $this->invia($this->dati());
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'socio@example.com']);

        $gia = $this->invia($this->dati(['email' => 'socio@example.com']));

        $this->assertSame([$nuova->status(), $nuova->json()], [$gia->status(), $gia->json()]);
        Notification::assertSentOnDemandTimes(ConfermaEmailIscrizioneNotification::class, 1);
    }

    public function test_limite_di_email_verso_lo_stesso_indirizzo(): void
    {
        foreach (range(1, FormIscrizioneService::CONFERME_PER_INDIRIZZO + 2) as $volta) {
            $this->invia($this->dati())->assertStatus(202);
        }

        Notification::assertSentOnDemandTimes(ConfermaEmailIscrizioneNotification::class, FormIscrizioneService::CONFERME_PER_INDIRIZZO);
    }

    public function test_con_il_sito_spento_il_link_non_si_aprirebbe(): void
    {
        $this->associazione->update(['frontend_pubblico_attivo' => false]);

        $this->invia($this->dati())->assertStatus(409)->assertJsonPath('code', 'site_disabled');
        $this->invia($this->dati(['conferma_email' => false]))->assertCreated();
        Notification::assertSentOnDemandTimes(ConfermaEmailIscrizioneNotification::class, 0);
    }

    // ---- Email già verificata ----

    public function test_email_gia_verificata_la_domanda_resta_da_deliberare(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'codice_referral' => 'AMICO1']);
        WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'n8n', 'url' => 'https://hooks.example.com/x', 'segreto' => 'prova', 'eventi' => ['iscrizione.ricevuta']]);

        $risposta = $this->invia($this->dati(['conferma_email' => false, 'ip_richiedente' => '203.0.113.7', 'referral_codice' => 'AMICO1']))
            ->assertCreated()->assertJsonPath('iscrizione.stato', 'in_attesa')->assertJsonPath('iscrizione.email', 'anna@example.com');

        $richiesta = RichiestaIscrizione::query()->withoutGlobalScopes()->sole();
        $this->assertSame([$richiesta->id, $richiesta->socio_id, 'AMICO1'], [$risposta->json('iscrizione.id'), $risposta->json('iscrizione.socio_id'), $richiesta->referral_codice]);
        $this->assertSame(Socio::STATO_IN_ATTESA, $richiesta->socio?->stato);
        $consenso = Consenso::query()->withoutGlobalScopes()->sole();
        $this->assertSame(['api', '203.0.113.7'], [$consenso->origine, $consenso->ip]);
        Notification::assertSentTo($admin, RichiestaIscrizioneRicevutaNotification::class);
        Notification::assertSentOnDemand(ConfermaRichiestaInviataNotification::class);
        Notification::assertSentOnDemandTimes(ConfermaEmailIscrizioneNotification::class, 0);
        $this->assertSame('api', json_decode(WebhookConsegna::allTenants()->sole()->contenuto, true)['origine']);
    }

    public function test_senza_ip_non_si_registra_quello_del_programma(): void
    {
        $this->invia($this->dati(['conferma_email' => false, 'referral_codice' => 'INESISTENTE']))->assertCreated();

        $this->assertNull(Consenso::query()->withoutGlobalScopes()->sole()->ip);
        $this->assertNull(RichiestaIscrizione::query()->withoutGlobalScopes()->sole()->referral_codice);
    }

    public function test_con_l_iscrizione_diretta_la_conferma_non_si_salta(): void
    {
        $this->associazione->iscrizioni()->aggiorna(['modalita_iscrizione' => 'diretta']);

        $this->invia($this->dati(['conferma_email' => false]))->assertStatus(409)->assertJsonPath('code', 'confirmation_required');
        $this->assertSame(0, Socio::query()->withoutGlobalScopes()->count());
        $this->invia($this->dati())->assertStatus(202);
    }

    public function test_doppia_domanda_con_email_verificata(): void
    {
        $this->invia($this->dati(['conferma_email' => false]))->assertCreated();
        $this->invia($this->dati(['conferma_email' => false]))->assertStatus(409)->assertJsonPath('code', 'already_present');

        $this->assertSame(1, Socio::query()->withoutGlobalScopes()->count());
    }

    public function test_la_domanda_di_un_familiare_la_sostituisce_solo_chi_apre_il_link(): void
    {
        $familiare = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_IN_ATTESA, 'email' => 'anna@example.com']);
        $domanda = RichiestaIscrizione::create(['associazione_id' => $this->associazione->id, 'socio_id' => $familiare->id, 'stato' => RichiestaIscrizione::STATO_IN_ATTESA, 'dati_form' => ['iscritto_con' => 'Mario Rossi (n. 1)']]);

        $this->invia($this->dati(['conferma_email' => false]))->assertStatus(409)->assertJsonPath('code', 'already_present');
        $this->assertSame([RichiestaIscrizione::STATO_IN_ATTESA, $familiare->id], [$domanda->refresh()->stato, $domanda->socio_id]);

        $this->invia($this->dati())->assertStatus(202);
        $this->get(app(FormIscrizioneService::class)->linkConferma(IscrizioneDaConfermare::query()->withoutGlobalScopes()->sole(), $this->associazione));
        $this->assertSame(RichiestaIscrizione::STATO_RIFIUTATA, $domanda->refresh()->stato);
    }

    // ---- Campi ----

    public function test_i_campi_che_il_modulo_non_chiede_si_rifiutano(): void
    {
        $this->associazione->moduli()->aggiorna(['consensi' => self::CONSENSI]);

        // «indirizzo» esiste ma è nascosto
        $risposta = $this->invia($this->dati(['indirizzo' => 'Via Roma 1', 'stato' => 'Attivo', 'origine' => 'web', 'familiari' => [], 'custom_field' => ['x' => 1], 'consensi' => ['regolamento' => true, 'inventato' => true]]))
            ->assertStatus(400)->assertJsonPath('code', 'unexpected_field');

        foreach (['indirizzo', 'stato', 'origine', 'familiari', 'custom_field.x', 'consensi.inventato'] as $campo) {
            $this->assertStringContainsString($campo, (string) $risposta->json('error'));
        }
        $this->assertSame(0, IscrizioneDaConfermare::query()->withoutGlobalScopes()->count());
    }

    public function test_errori_di_validazione_tutti_insieme(): void
    {
        $this->associazione->moduli()->aggiorna(['consensi' => self::CONSENSI]);

        $risposta = $this->invia(['nome' => ' ', 'cognome' => ['x'], 'email' => 'no', 'telefono' => '12', 'data_nascita' => '1990-05-10', 'privacy' => false, 'ip_richiedente' => 'casa', 'conferma_email' => 'forse'])
            ->assertStatus(400)->assertJsonPath('code', 'invalid_field');

        $this->assertEqualsCanonicalizing(['nome', 'cognome', 'email', 'telefono', 'privacy', 'consensi.regolamento', 'ip_richiedente', 'conferma_email'], array_keys($risposta->json('campi')));
    }

    public function test_corpo_mancante_o_rotto(): void
    {
        foreach (['' => 'empty_body', '{}' => 'empty_body', '{rotto' => 'invalid_json', '"testo"' => 'invalid_json'] as $corpo => $codice) {
            $this->call('POST', '/api/v1/iscrizioni', server: ['HTTP_X-API-Key' => 'prova', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $corpo)
                ->assertStatus(400)->assertJsonPath('code', $codice);
        }
    }

    public function test_un_minorenne_ha_bisogno_del_tutore(): void
    {
        $minore = $this->dati(['data_nascita' => OraItaliana::giorno()->subYears(10)->toDateString(), 'conferma_email' => false]);

        $this->assertEqualsCanonicalizing(['tutore_nome', 'tutore_telefono', 'tutore_email'], array_keys($this->invia($minore)->assertStatus(400)->json('campi')));
        $this->invia($minore + ['tutore_nome' => 'Rita Blu', 'tutore_telefono' => '3337654321', 'tutore_email' => 'rita@example.com'])->assertCreated();
        $this->assertSame('Rita Blu', Socio::query()->withoutGlobalScopes()->sole()->tutore_nome);

        // Scritta come numero la data non deve far saltare il controllo
        foreach ([(int) now()->subYears(10)->format('Ymd'), 1577836800, '10 years ago'] as $data) {
            $this->assertArrayHasKey('data_nascita', $this->invia(['data_nascita' => $data, 'email' => 'x@example.com'] + $minore)->assertStatus(400)->json('campi'));
        }
    }

    public function test_campi_personalizzati_con_i_loro_tipi(): void
    {
        $taglia = $this->campo('Taglia', 'select', true, "S\nM");
        $giornale = $this->campo('Giornale', 'checkbox');
        $turni = $this->campo('Turni', 'checkbox');
        $anni = $this->campo('Anni', 'number');
        $valori = fn (mixed $t): array => $this->dati(['conferma_email' => false, 'custom_field' => [$taglia->id => $t, $giornale->id => true, $turni->id => false, $anni->id => 3]]);

        $this->assertStringContainsString('Taglia', (string) $this->invia($valori('XL'))->assertStatus(400)->json('error'));
        $this->invia($valori('M'))->assertCreated();

        $this->assertEquals([$taglia->id => 'M', $giornale->id => '1', $anni->id => '3'], ValoreCampoPersonalizzato::query()->withoutGlobalScopes()->pluck('valore', 'campo_id')->all());
    }

    public function test_firma_obbligatoria_solo_dalla_pagina(): void
    {
        $this->attivaAsd($this->associazione, ['firma_modulo' => AsdSettings::MODULO_OBBLIGATORIA]);
        $this->assertStringContainsString('/a/faro/iscriviti', (string) $this->invia($this->dati())->assertStatus(409)->assertJsonPath('code', 'web_form_required')->json('error'));
        $this->getJson('/api/v1/iscrizioni/schema', ['X-API-Key' => 'prova'])->assertJsonPath('schema.da_api', false);

        // Facoltativa: si invia senza, e il campo non è ammesso
        $this->attivaAsd($this->associazione, ['firma_modulo' => AsdSettings::MODULO_FACOLTATIVA]);
        $this->invia($this->dati(['firma_png' => 'x']))->assertStatus(400)->assertJsonPath('code', 'unexpected_field');
        $this->invia($this->dati())->assertStatus(202);
    }

    public function test_iscrizioni_chiuse(): void
    {
        $this->associazione->iscrizioni()->aggiorna(['iscrizioni_socio_aperte' => false]);

        $this->invia($this->dati())->assertStatus(409)->assertJsonPath('code', 'registration_closed');
    }

    // ---- Lettura ----

    public function test_schema_del_modulo(): void
    {
        $campo = $this->campo('Taglia', 'select', true, "S\nM");
        $this->associazione->moduli()->aggiorna(['consensi' => self::CONSENSI]);
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        Sede::create(['associazione_id' => Associazione::factory()->create()->id, 'nome' => 'Di altri']);

        $schema = $this->getJson('/api/v1/iscrizioni/schema', ['X-API-Key' => 'prova'])->assertOk()->json('schema');

        $this->assertSame([true, 'preiscrizione', true], [$schema['iscrizioni_aperte'], $schema['modalita'], $schema['da_api']]);
        $this->assertSame(['nome' => true, 'cognome' => true, 'email' => true, 'privacy' => true, 'telefono' => true, 'codice_fiscale' => false, 'data_nascita' => true, 'citta' => false], array_column($schema['campi_standard'], 'obbligatorio', 'campo'));
        $this->assertSame([['id' => $campo->id, 'nome' => 'Taglia', 'tipo' => 'select', 'opzioni' => ['S', 'M'], 'obbligatorio' => true]], $schema['campi_personalizzati']);
        $this->assertSame(['tutore_nome', 'tutore_telefono', 'tutore_email'], $schema['campi_tutore']);
        $this->assertSame(['regolamento', 'foto'], array_column($schema['consensi'], 'chiave'));
        $this->assertSame([['id' => $sede->id, 'nome' => 'Centro']], $schema['sedi']);
        $this->assertSame(['statuto' => null, 'informativa' => null], $schema['documenti']);
        // Senza un PDF scelto vale la pagina del gestionale, che si apre
        $this->assertSame(route('privacy-policy.show', ['associazione' => $this->associazione->id]), $schema['informativa_url']);
        $this->get($schema['informativa_url'])->assertOk();
    }

    public function test_la_versione_dello_schema_ferma_chi_ha_mostrato_testi_vecchi(): void
    {
        $this->associazione->moduli()->aggiorna(['consensi' => self::CONSENSI]);
        $versione = fn (): string => $this->getJson('/api/v1/iscrizioni/schema', ['X-API-Key' => 'prova'])->assertOk()->json('schema.versione');
        $prima = $versione();
        $this->assertSame($prima, $versione());
        $consensi = ['consensi' => ['regolamento' => true], 'conferma_email' => false];
        $this->invia($this->dati($consensi + ['versione' => $prima]))->assertCreated();

        $cambiati = self::CONSENSI;
        $cambiati[0]['testo'] = 'Un testo nuovo';
        $this->associazione->moduli()->aggiorna(['consensi' => $cambiati]);
        $this->assertNotSame($prima, $versione());
        $this->invia($this->dati($consensi + ['versione' => $prima, 'email' => 'due@example.com']))->assertStatus(409)->assertJsonPath('code', 'schema_changed');
        $this->invia($this->dati($consensi + ['versione' => ['x'], 'email' => 'due@example.com']))->assertStatus(409);
        // Chi non la manda va avanti come prima
        $this->invia($this->dati($consensi + ['email' => 'due@example.com']))->assertCreated();
    }

    public function test_lo_statuto_da_accettare_a_sito_spento_ferma_la_domanda(): void
    {
        $statuto = Documento::query()->create(['associazione_id' => $this->associazione->id, 'nome_file' => 'statuto.pdf', 'percorso_file' => 'prova/statuto.pdf', 'pubblico' => true, 'categoria_pubblica' => 'statuto']);
        $this->associazione->moduli()->aggiorna(['documento_statuto' => $statuto->id, 'accetta_statuto' => true]);
        $this->invia($this->dati(['conferma_email' => false]))->assertStatus(400)->assertJsonPath('code', 'invalid_field');

        $this->associazione->update(['frontend_pubblico_attivo' => false]);
        $this->invia($this->dati(['conferma_email' => false]))->assertStatus(409)->assertJsonPath('code', 'site_disabled');
        $this->getJson('/api/v1/iscrizioni/schema', ['X-API-Key' => 'prova'])->assertJsonPath('schema.da_api', false);

        // Senza l'obbligo di accettarlo la domanda si può fare
        $this->associazione->moduli()->aggiorna(['accetta_statuto' => false]);
        $this->invia($this->dati(['conferma_email' => false]))->assertCreated();
        $this->assertSame(1, RichiestaIscrizione::query()->withoutGlobalScopes()->count());
    }

    public function test_elenco_e_dettaglio(): void
    {
        $this->invia($this->dati(['conferma_email' => false]))->assertCreated();
        $this->travel(1)->minutes();
        $this->invia($this->dati(['conferma_email' => false, 'email' => 'bruno@example.com', 'nome' => 'Bruno']))->assertCreated();
        $bruno = RichiestaIscrizione::query()->withoutGlobalScopes()->latest()->firstOrFail();
        $bruno->update(['stato' => 'rifiutata', 'motivo_rifiuto' => 'Posti finiti', 'delibera_numero' => '12', 'delibera_data' => '2026-03-02']);
        $leggi = fn (string $dove) => $this->getJson('/api/v1/iscrizioni'.$dove, ['X-API-Key' => 'prova']);

        $this->assertSame(['Bruno', 'Anna'], array_column($leggi('')->assertOk()->assertJsonPath('total', 2)->json('iscrizioni'), 'nome'));
        $this->assertSame(['Anna'], array_column($leggi('?stato=in_attesa')->json('iscrizioni'), 'nome'));
        $this->assertSame(['Anna'], array_column($leggi('?limit=1&page=2')->json('iscrizioni'), 'nome'));
        $leggi('?stato=altro')->assertStatus(400)->assertJsonPath('code', 'invalid_stato');

        $leggi('/'.$bruno->id)->assertOk()
            ->assertJsonPath('iscrizione.dati_form.telefono', '3331234567')->assertJsonPath('iscrizione.motivo_rifiuto', 'Posti finiti')
            ->assertJsonPath('iscrizione.delibera_numero', '12')->assertJsonPath('iscrizione.delibera_data', '2026-03-02')
            ->assertJsonPath('iscrizione.consensi.0.chiave', 'privacy')->assertJsonMissingPath('iscrizione.associazione_id');

        // Dopo la pulizia restano la domanda e l'esito, senza i dati
        $bruno->forceFill(['dati_form' => [], 'socio_id' => null])->save();
        $dopo = $leggi('/'.$bruno->id)->assertOk();
        $this->assertStringContainsString('"dati_form":{}', $dopo->getContent());
        $this->assertSame([null, []], [$dopo->json('iscrizione.email'), $dopo->json('iscrizione.consensi')]);
    }

    public function test_le_domande_di_un_altra_associazione_non_si_vedono(): void
    {
        $this->invia($this->dati(['conferma_email' => false]))->assertCreated();
        $id = RichiestaIscrizione::query()->withoutGlobalScopes()->sole()->id;
        $altra = Associazione::factory()->create();
        $this->chiave($altra, 'altra');
        $this->chiave(null, 'globale');

        $this->getJson('/api/v1/iscrizioni', ['X-API-Key' => 'altra'])->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/iscrizioni?associazione_id='.$this->associazione->id, ['X-API-Key' => 'altra'])->assertJsonPath('total', 0);
        $this->getJson('/api/v1/iscrizioni/'.$id, ['X-API-Key' => 'altra'])->assertNotFound();
        $this->getJson('/api/v1/iscrizioni/'.$id, ['X-API-Key' => 'globale'])->assertOk()->assertJsonPath('iscrizione.associazione_id', $this->associazione->id);
        $this->getJson('/api/v1/iscrizioni?associazione_id='.$altra->id, ['X-API-Key' => 'globale'])->assertJsonPath('total', 0);
    }

    public function test_con_una_chiave_globale_va_indicata_l_associazione(): void
    {
        $this->chiave(null, 'globale');

        $this->invia($this->dati(), 'globale')->assertStatus(400)->assertJsonPath('code', 'missing_association');
        $this->getJson('/api/v1/iscrizioni/schema', ['X-API-Key' => 'globale'])->assertStatus(400)->assertJsonPath('code', 'missing_association');
        $this->invia($this->dati(['associazione_id' => fake()->uuid()]), 'globale')->assertNotFound();
        $this->invia($this->dati(['associazione_id' => $this->associazione->id, 'conferma_email' => false]), 'globale')->assertCreated()->assertJsonPath('iscrizione.associazione_id', $this->associazione->id);

        // Una chiave di un'associazione usa sempre la sua
        $altra = Associazione::factory()->create();
        $this->invia($this->dati(['associazione_id' => $altra->id, 'email' => 'due@example.com', 'conferma_email' => false]))->assertCreated();
        $this->assertSame(0, RichiestaIscrizione::query()->withoutGlobalScopes()->where('associazione_id', $altra->id)->count());
    }

    public function test_permessi_di_chiavi_e_token(): void
    {
        $this->chiave($this->associazione, 'legge', ['iscrizioni:read']);
        $this->invia($this->dati(), 'legge')->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->getJson('/api/v1/iscrizioni', ['X-API-Key' => 'legge'])->assertOk();

        // Il sito che invia legge lo schema, non le domande degli altri
        $this->chiave($this->associazione, 'scrive', ['iscrizioni:write']);
        $this->getJson('/api/v1/iscrizioni/schema', ['X-API-Key' => 'scrive'])->assertOk()->assertJsonPath('success', true);
        $this->getJson('/api/v1/iscrizioni', ['X-API-Key' => 'scrive'])->assertForbidden();
        $this->getJson('/api/v1/iscrizioni/schema', ['X-API-Key' => 'legge'])->assertOk();
        $this->chiave($this->associazione, 'altro', ['soci:read']);
        $this->getJson('/api/v1/iscrizioni/schema', ['X-API-Key' => 'altro'])->assertForbidden()->assertJsonPath('error', "Permesso 'iscrizioni:read' non concesso a questa API key.");

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $token = $operatore->createToken('Mio', ['iscrizioni:read'])->plainTextToken;
        $this->getJson('/api/v1/iscrizioni', ['Authorization' => 'Bearer '.$token])->assertOk();
        $soloInvio = $operatore->createToken('Sito', ['iscrizioni:write'])->plainTextToken;
        $this->getJson('/api/v1/iscrizioni/schema', ['Authorization' => 'Bearer '.$soloInvio])->assertOk();
        $this->getJson('/api/v1/iscrizioni', ['Authorization' => 'Bearer '.$soloInvio])->assertForbidden();
        $this->postJson('/api/v1/iscrizioni', $this->dati(), ['Authorization' => 'Bearer '.$token])->assertForbidden();
    }
}
