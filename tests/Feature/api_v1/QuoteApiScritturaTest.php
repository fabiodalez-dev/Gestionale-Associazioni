<?php

namespace Tests\Feature\api_v1;

use App\Models\AddebitoSepa;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\DistintaSepa;
use App\Models\MandatoSepa;
use App\Models\Movimento;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseraCounter;
use App\Models\Utente;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\CalcoloQuota;
use App\Settings\BonificoSettings;
use App\Support\ModalitaAsdAttiva;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Quote dall'API: codice e link in lettura, creazione, pagamenti già ricevuti (#374). */
class QuoteApiScritturaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Associazione $altra;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->travelTo('2026-05-10 10:00:00');
        Notification::fake();
        $this->associazione = Associazione::factory()->create();
        $this->altra = Associazione::factory()->create();
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'cognome' => 'Riservato']);
        foreach (['leggi' => 'quote:read', 'crea' => 'quote:write', 'paga' => 'quote.pagamenti:write'] as $chiave => $permesso) {
            ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => $chiave, 'nome' => $chiave, 'permessi' => [$permesso], 'attiva' => true]);
        }
    }

    /** @param  array<string, mixed>  $dati */
    private function quota(array $dati = [], ?Socio $socio = null): Quota
    {
        $socio ??= $this->socio;

        return Quota::factory()->create($dati + ['associazione_id' => $socio->associazione_id, 'socio_id' => $socio->id, 'anno' => 2026, 'importo' => 25,
            'data_scadenza' => '2026-12-31', 'data_pagamento' => null, 'stato' => Quota::STATO_DA_PAGARE]);
    }

    /** @param  array<string, mixed>  $corpo */
    private function manda(string $url, array $corpo, string $chiave): TestResponse
    {
        return $this->postJson('/api/v1/quote'.$url, $corpo, ['X-API-Key' => $chiave]);
    }

    private function leggi(string $url): TestResponse
    {
        return $this->getJson('/api/v1/quote'.$url, ['X-API-Key' => 'leggi']);
    }

    /** @param  array<string, mixed>  $corpo */
    private function paga(Quota $quota, array $corpo = [], string $chiave = 'paga'): TestResponse
    {
        return $this->manda("/dettaglio/{$quota->id}/paga", $corpo + ['importo' => 25, 'metodo' => 'bonifico', 'data_pagamento' => '2026-05-08'], $chiave);
    }

    public function test_lettura_di_codice_ricevuta_e_stato_del_link(): void
    {
        $quota = $this->quota(['payment_token' => str_repeat('ab12', 16), 'payment_token_expires' => now()->addDay()]);
        $risposta = $this->leggi('')->assertOk()->assertJsonPath('quote.0.codice_pagamento', $quota->codice_pagamento)
            ->assertJsonPath('quote.0.ricevuta_emessa', false)->assertJsonPath('quote.0.link_pagamento_scade_il', $quota->payment_token_expires?->toIso8601String());
        $this->assertStringNotContainsString('ab12ab12', (string) $risposta->getContent());

        app(PaymentService::class)->registerOfflinePayment($quota, 'contanti', '2026-05-09');
        foreach (["/{$this->socio->id}" => 'quote.0', "/dettaglio/{$quota->id}" => 'quota'] as $url => $dove) {
            // Pagata: il link non serve più
            $this->leggi($url)->assertOk()->assertJsonPath("{$dove}.ricevuta_emessa", true)->assertJsonPath("{$dove}.link_pagamento_scade_il", null);
        }
    }

    public function test_il_codice_delle_quote_vecchie_nasce_nel_dettaglio_non_negli_elenchi(): void
    {
        $quota = $this->quota();
        $pagata = $this->quota(['data_pagamento' => '2026-01-02', 'anno' => 2025]);
        Quota::query()->withoutGlobalScopes()->toBase()->update(['codice_pagamento' => null]);

        $this->leggi('')->assertOk()->assertJsonPath('quote.0.codice_pagamento', null);
        $this->assertNull($quota->fresh()->codice_pagamento);
        $codice = $this->leggi("/dettaglio/{$quota->id}")->assertOk()->json('quota.codice_pagamento');
        $this->assertSame(8, strlen((string) $codice));
        $this->assertSame($codice, $quota->fresh()->codice_pagamento);
        // A una quota già pagata non serve
        $this->leggi("/dettaglio/{$pagata->id}")->assertOk()->assertJsonPath('quota.codice_pagamento', null);
    }

    public function test_ricerca_per_codice_della_causale(): void
    {
        $quota = $this->quota();
        $this->quota(['anno' => 2025]);
        $altrui = $this->quota([], Socio::factory()->create(['associazione_id' => $this->altra->id]));
        $scritto = ' '.strtolower(substr((string) $quota->codice_pagamento, 0, 4)).' '.substr((string) $quota->codice_pagamento, 4);

        foreach (['?codice_pagamento=', '?filter[codice_pagamento]='] as $filtro) {
            $this->leggi($filtro.urlencode($scritto))->assertOk()->assertJsonPath('total', 1)->assertJsonPath('quote.0.id', $quota->id);
            foreach (['XXXXXXXX', (string) $altrui->codice_pagamento] as $niente) {
                $this->leggi($filtro.$niente)->assertOk()->assertJsonPath('total', 0);
            }
        }
        $this->leggi('?codice_pagamento[]=x')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_crea_una_quota_da_pagare(): void
    {
        $creata = $this->manda('', ['socio_id' => $this->socio->id, 'anno' => 2026, 'importo' => 12.5, 'data_scadenza' => '2026-06-30', 'tipo' => 'Integrazione', 'note' => 'Da n8n'], 'crea')
            ->assertCreated()->assertJsonPath('quota.importo', '12.50')->assertJsonPath('quota.stato', Quota::STATO_DA_PAGARE)->assertJsonPath('quota.data_scadenza', '2026-06-30')
            // Chi crea e non legge non vede i dati del socio
            ->assertJsonMissingPath('quota.cognome')->assertJsonMissingPath('quota.note');
        $quota = Quota::query()->withoutGlobalScopes()->findOrFail($creata->json('quota.id'));
        $this->assertSame([$this->associazione->id, 'Integrazione', 'Da n8n', Quota::CATEGORIA_ASSOCIATIVA, $quota->codice_pagamento],
            [$quota->associazione_id, $quota->tipo, $quota->note, $quota->categoria, $creata->json('quota.codice_pagamento')]);

        // Senza data e tipo: quelli dell'associazione
        $this->manda('', ['socio_id' => $this->socio->id, 'anno' => 2026, 'importo' => 20], 'crea')->assertCreated()
            ->assertJsonPath('quota.tipo', 'Quota Associativa')->assertJsonPath('quota.data_scadenza', '2026-12-31');
        // La quota di un anno finito non nasce già scaduta
        $this->manda('', ['socio_id' => $this->socio->id, 'anno' => 2024, 'importo' => 20], 'crea')->assertCreated()->assertJsonPath('quota.data_scadenza', '2026-05-10');
    }

    public function test_dopo_una_scrittura_c_e_anche_lo_stato_calcolato(): void
    {
        $crea = fn (string $scadenza) => $this->manda('', ['socio_id' => $this->socio->id, 'anno' => 2026, 'importo' => 25, 'data_scadenza' => $scadenza], 'crea')->assertCreated();
        foreach (['2026-05-09' => Quota::STATO_SCADUTA, '2026-06-09' => Quota::STATO_IN_SCADENZA, '2026-06-10' => Quota::STATO_DA_PAGARE] as $scadenza => $stato) {
            $id = $crea($scadenza)->assertJsonPath('quota.stato', Quota::STATO_DA_PAGARE)->assertJsonPath('quota.stato_calcolato', $stato)->json('quota.id');
            $this->leggi('/dettaglio/'.$id)->assertOk()->assertJsonPath('quota.stato_calcolato', $stato);
        }
        $this->paga(Quota::query()->withoutGlobalScopes()->findOrFail($id))->assertOk()->assertJsonPath('quota.stato_calcolato', Quota::STATO_PAGATA);
    }

    public function test_non_si_chiede_una_quota_a_chi_non_e_stato_ammesso(): void
    {
        $corpo = ['socio_id' => $this->socio->id, 'anno' => 2026, 'importo' => 20, 'non_duplicare' => true];
        // Un socio cessato può avere ancora arretrati
        $this->socio->forceFill(['stato' => Socio::STATI_CESSATI[0]])->save();
        $this->manda('', $corpo, 'crea')->assertCreated();

        $this->socio->forceFill(['stato' => Socio::STATO_NON_AMMESSO])->save();
        $this->manda('', $corpo, 'crea')->assertStatus(400)->assertJsonPath('code', 'invalid_field')->assertJsonPath('campi.socio_id.0', Quota::MESSAGGIO_NON_AMMESSO);
        $this->assertSame(1, Quota::query()->withoutGlobalScopes()->count());
    }

    public function test_la_domanda_respinta_durante_la_richiesta_ferma_la_quota(): void
    {
        $this->socio->forceFill(['stato' => Socio::STATO_IN_ATTESA])->save();
        $letture = 0;
        Socio::retrieved(function (Socio $socio) use (&$letture): void {
            if (++$letture === 1) {
                Socio::query()->withoutGlobalScopes()->whereKey($socio->id)->toBase()->update(['stato' => Socio::STATO_NON_AMMESSO]);
            }
        });

        $this->manda('', ['socio_id' => $this->socio->id, 'anno' => 2026, 'importo' => 20], 'crea')
            ->assertStatus(400)->assertJsonPath('code', 'invalid_field')->assertJsonPath('campi.socio_id.0', Quota::MESSAGGIO_NON_AMMESSO);
        $this->assertSame(0, Quota::query()->withoutGlobalScopes()->count());
    }

    public function test_la_scadenza_segue_il_termine_di_rinnovo_scelto(): void
    {
        $this->associazione->tesseramento()->aggiorna(['quota_rinnovo_giorno' => 30, 'quota_rinnovo_mese' => 9]);
        $this->manda('', ['socio_id' => $this->socio->id, 'anno' => 2026, 'importo' => 20], 'crea')->assertCreated()->assertJsonPath('quota.data_scadenza', '2026-09-30');
    }

    public function test_non_duplicare_risponde_con_la_quota_che_c_e(): void
    {
        $corpo = ['socio_id' => $this->socio->id, 'anno' => 2026, 'importo' => 25, 'tipo' => 'Quota', 'non_duplicare' => true];
        $id = $this->manda('', $corpo, 'crea')->assertCreated()->json('quota.id');
        $this->manda('', $corpo, 'crea')->assertOk()->assertJsonPath('quota.id', $id);
        // Anche se nel frattempo è stata pagata o l'importo è un altro
        Quota::query()->withoutGlobalScopes()->findOrFail($id)->update(['data_pagamento' => '2026-05-01']);
        $this->manda('', ['importo' => 30] + $corpo, 'crea')->assertOk()->assertJsonPath('quota.id', $id)->assertJsonPath('quota.importo', '25.00')->assertJsonPath('quota.stato', Quota::STATO_PAGATA);

        // Un altro anno, un altro tipo, o chi non lo chiede
        foreach ([['anno' => 2027], ['tipo' => 'Altra'], ['non_duplicare' => false]] as $diverso) {
            $this->manda('', $diverso + $corpo, 'crea')->assertCreated();
        }
        $this->assertSame(4, Quota::query()->withoutGlobalScopes()->count());

        // Una annullata non rinasce alla prossima sincronizzazione; se ce n'è anche una valida risponde quella
        $corpo['tipo'] = 'Contributo';
        $id = $this->manda('', $corpo, 'crea')->assertCreated()->json('quota.id');
        Quota::query()->withoutGlobalScopes()->findOrFail($id)->forceFill(['annullata_at' => now()])->save();
        $this->manda('', $corpo, 'crea')->assertOk()->assertJsonPath('quota.id', $id)->assertJsonPath('quota.stato', Quota::STATO_ANNULLATA);
        $valida = $this->manda('', ['non_duplicare' => false] + $corpo, 'crea')->assertCreated()->json('quota.id');
        $this->manda('', $corpo, 'crea')->assertOk()->assertJsonPath('quota.id', $valida)->assertJsonPath('quota.stato', Quota::STATO_DA_PAGARE);
    }

    public function test_dati_non_validi_e_permessi_della_creazione(): void
    {
        $corpo = ['socio_id' => $this->socio->id, 'anno' => 2026, 'importo' => 25];
        $altrui = Socio::factory()->create(['associazione_id' => $this->altra->id]);
        $eliminato = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $eliminato->delete();
        foreach ([['socio_id' => $altrui->id], ['socio_id' => $eliminato->id], ['socio_id' => 'boh'], ['socio_id' => [['a', 'b']]], ['importo' => 0], ['importo' => 10.555], ['anno' => 1990], ['data_scadenza' => '30/06/2026']] as $sbagliato) {
            $this->manda('', $sbagliato + $corpo, 'crea')->assertStatus(400)->assertJsonPath('code', 'invalid_field')->assertJsonStructure(['campi' => [array_key_first($sbagliato)]]);
        }
        foreach (['leggi', 'paga'] as $chiave) {
            $this->manda('', $corpo, $chiave)->assertForbidden();
        }
        $this->assertSame(0, Quota::query()->withoutGlobalScopes()->count());
    }

    public function test_pagamento_ricevuto_con_tutto_cio_che_ne_segue(): void
    {
        $quota = $this->quota();
        $this->paga($quota, ['pagante_nome' => 'Ada Ferri', 'pagante_codice_fiscale' => 'rssmra80a01h501u'])->assertOk()->assertJsonPath('socio_attivato', false)
            ->assertJsonPath('quota.stato', Quota::STATO_PAGATA)->assertJsonPath('quota.data_pagamento', '2026-05-08')->assertJsonPath('quota.metodo_pagamento', 'bonifico')->assertJsonPath('quota.ricevuta_emessa', true);

        $quota->refresh();
        $this->assertSame(['Ada Ferri', 'RSSMRA80A01H501U'], [$quota->pagante_nome, $quota->pagante_codice_fiscale]);
        $this->assertSame(1, Ricevuta::query()->withoutGlobalScopes()->where('quota_id', $quota->id)->count());
        $this->assertSame('25.00', (string) Movimento::query()->withoutGlobalScopes()->where('origine_id', $quota->id)->sole()->importo);
        $this->assertTrue(Tessera::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->where('anno_validita', 2026)->exists());

        // Chi ritenta non incassa due volte, e vede con quale pagamento
        $this->paga($quota, ['metodo' => 'contanti'])->assertStatus(409)->assertJsonPath('code', 'quota_already_paid')->assertJsonPath('quota.metodo_pagamento', 'bonifico');
        $this->assertSame(1, Movimento::query()->withoutGlobalScopes()->count());
    }

    public function test_l_anno_sociale_si_legge_prima_della_transazione(): void
    {
        $quota = $this->quota();
        // I dati di prova l'hanno già in memoria: una richiesta vera parte senza
        $this->app->forgetInstance(ModalitaAsdAttiva::class);
        $fuori = DB::transactionLevel();
        $dentro = [];
        DB::listen(function (QueryExecuted $q) use (&$dentro, $fuori): void {
            if (DB::transactionLevel() > $fuori) {
                $dentro[] = $q->sql;
            }
        });
        $this->paga($quota)->assertOk();
        $contatore = array_key_first(array_filter($dentro, fn (string $sql): bool => str_contains($sql, '"'.(new TesseraCounter)->getTable().'"')));
        $this->assertNotNull($contatore);
        // Prima del contatore solo quota, addebiti SEPA e socio, che si leggono sotto blocco
        $prima = implode("\n", array_slice($dentro, 0, $contatore));
        $this->assertStringContainsString('from "quote"', $prima);
        $this->assertStringNotContainsString('from "associazioni"', $prima);
        $this->assertStringNotContainsString('from "settings"', $prima);
    }

    public function test_pagamenti_che_vanno_controllati_a_mano(): void
    {
        $quota = $this->quota();
        foreach ([24.99, 25.01, 50] as $importo) {
            $this->paga($quota, ['importo' => $importo])->assertStatus(409)->assertJsonPath('code', 'amount_mismatch');
        }
        foreach ([['importo' => null], ['metodo' => 'stripe'], ['data_pagamento' => '2026-05-11'], ['data_pagamento' => null], ['pagante_codice_fiscale' => 'RSSMRA80A01H501U'], ['pagante_nome' => 'Ada', 'pagante_codice_fiscale' => 'X'], ['pagante_nome' => 'Ada', 'pagante_codice_fiscale' => ['x']]] as $sbagliato) {
            $this->paga($quota, $sbagliato)->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        }

        $mandato = MandatoSepa::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'riferimento' => 'M1', 'iban' => 'IT60X0542811101000000123456', 'intestatario' => 'Prova', 'firmato_il' => '2026-01-01']);
        $distinta = DistintaSepa::query()->create(['associazione_id' => $this->associazione->id, 'messaggio' => 'D1', 'addebito_il' => '2026-05-15', 'totale' => 25]);
        $addebito = AddebitoSepa::query()->create(['associazione_id' => $this->associazione->id, 'distinta_id' => $distinta->id, 'mandato_id' => $mandato->id, 'quota_id' => $quota->id, 'importo' => 25, 'descrizione' => 'Quota', 'esito' => AddebitoSepa::ESITO_IN_CORSO]);
        $this->paga($quota)->assertStatus(409)->assertJsonPath('code', 'sepa_in_progress');
        $this->assertFalse($quota->fresh()->isPagata());
        $addebito->delete();

        // Una pagina di pagamento lasciata aperta non ferma un bonifico arrivato
        CalcoloQuota::checkoutAperto($quota);
        $this->paga($quota)->assertOk();
    }

    public function test_attiva_chi_aspettava_di_pagare_solo_se_l_associazione_l_ha_scelto(): void
    {
        $socio = fn (): Socio => Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);
        $impostazioni = PaymentGatewaySetting::factory()->create(['associazione_id' => $this->associazione->id, 'auto_attivazione_pagamento' => false]);
        $primo = $socio();
        $this->paga($this->quota([], $primo))->assertOk()->assertJsonPath('socio_attivato', false);
        $this->assertSame(Socio::STATO_IN_ATTESA_DI_PAGAMENTO, $primo->fresh()->stato);

        $impostazioni->update(['auto_attivazione_pagamento' => true]);
        $secondo = $socio();
        $this->paga($this->quota([], $secondo))->assertOk()->assertJsonPath('socio_attivato', true);
        $this->assertSame([Socio::STATO_ATTIVO, '2026-05-10'], [$secondo->fresh()->stato, $secondo->fresh()->data_iscrizione?->toDateString()]);
        $this->assertSame(1, Tessera::query()->withoutGlobalScopes()->where('socio_id', $secondo->id)->count());
        $this->assertDatabaseHas('storico_attivita_socio', ['socio_id' => $secondo->id, 'tipo_attivita' => 'Attivazione automatica']);
        // Un bonifico non è un pagamento online
        $this->assertDatabaseMissing('storico_attivita_socio', [['socio_id', '=', $secondo->id], ['descrizione', 'like', '%online%']]);

        // Un corso pagato non rende socio
        $terzo = $socio();
        $this->paga($this->quota(['categoria' => Quota::CATEGORIA_CORSO], $terzo))->assertOk()->assertJsonPath('socio_attivato', false);
        $this->assertSame(Socio::STATO_IN_ATTESA_DI_PAGAMENTO, $terzo->fresh()->stato);
        $this->assertSame(0, Tessera::query()->withoutGlobalScopes()->where('socio_id', $terzo->id)->count());
    }

    public function test_link_di_pagamento_che_non_cambia_finche_vale(): void
    {
        $quota = $this->quota();
        $url = "/dettaglio/{$quota->id}/link-pagamento";
        // Senza un modo per pagare il link porterebbe a una pagina vuota
        $this->manda($url, [], 'paga')->assertStatus(409)->assertJsonPath('code', 'payments_not_configured');
        $this->assertNull($quota->fresh()->payment_token);

        $this->associazione->impostazioni(BonificoSettings::class)->aggiorna(['attivo' => true, 'iban' => 'IT60X0542811101000000123456', 'intestatario' => 'Circolo Prova APS']);
        $primo = $this->manda($url, [], 'paga')->assertOk()->assertJsonPath('link.codice_pagamento', $quota->codice_pagamento)
            ->assertJsonPath('link.bonifico.iban', 'IT60X0542811101000000123456')->json('link');
        $this->assertSame(route('pagamento.show', ['token' => $quota->fresh()->payment_token]), $primo['url']);
        $this->assertStringContainsString((string) $quota->codice_pagamento, $primo['bonifico']['causale']);
        $this->travel(1)->hours();
        $this->assertSame($primo, $this->manda($url, [], 'paga')->assertOk()->json('link'));

        // Scaduto: se ne fa un altro. Con il solo pagamento online il bonifico manca
        $this->travel(PaymentService::TOKEN_EXPIRY_HOURS)->hours();
        $this->associazione->fresh()->impostazioni(BonificoSettings::class)->aggiorna(['attivo' => false]);
        PaymentGatewaySetting::factory()->conStripe()->create(['associazione_id' => $this->associazione->id]);
        $nuovo = $this->manda($url, [], 'paga')->assertOk()->assertJsonPath('link.bonifico', null)->json('link.url');
        $this->assertNotSame($primo['url'], $nuovo);

        $quota->fresh()->update(['data_pagamento' => '2026-05-10']);
        $this->manda($url, [], 'paga')->assertStatus(409)->assertJsonPath('code', 'quota_already_paid');
    }

    public function test_permessi_e_quote_degli_altri(): void
    {
        $quota = $this->quota();
        foreach (['leggi', 'crea'] as $chiave) {
            $this->paga($quota, [], $chiave)->assertForbidden();
            $this->manda("/dettaglio/{$quota->id}/link-pagamento", [], $chiave)->assertForbidden();
        }
        $altrui = $this->quota([], Socio::factory()->create(['associazione_id' => $this->altra->id]));
        $this->paga($altrui)->assertNotFound();
        $this->manda("/dettaglio/{$altrui->id}/link-pagamento", [], 'paga')->assertNotFound();
        $this->assertFalse($altrui->fresh()->isPagata());
    }

    public function test_token_personale_nel_perimetro_delle_sue_sedi(): void
    {
        $this->seed(RolesSeeder::class);
        [$centro, $porto] = array_map(fn (string $nome): Sede => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $nome]), ['Centro', 'Porto']);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([]);
        $utente->givePermissionTo(['quote.view', 'quote.create', 'quote.update', 'soci.view']);
        $utente->assegnaSedi([$centro->id]);
        $intestazioni = ['Authorization' => 'Bearer '.$utente->fresh()->createToken('Mio', ['quote:write', 'quote.pagamenti:write'])->plainTextToken];
        [$suo, $altrove] = array_map(fn (Sede $s): Socio => Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $s->id, 'stato' => Socio::STATO_ATTIVO]), [$centro, $porto]);

        $corpo = ['anno' => 2026, 'importo' => 25];
        $this->postJson('/api/v1/quote', $corpo + ['socio_id' => $altrove->id], $intestazioni)->assertStatus(400);
        $id = $this->postJson('/api/v1/quote', $corpo + ['socio_id' => $suo->id], $intestazioni)->assertCreated()->json('quota.id');
        $pagamento = ['importo' => 25, 'metodo' => 'contanti', 'data_pagamento' => '2026-05-10'];
        $this->postJson("/api/v1/quote/dettaglio/{$this->quota([], $altrove)->id}/paga", $pagamento, $intestazioni)->assertNotFound();
        $this->postJson("/api/v1/quote/dettaglio/{$id}/paga", $pagamento, $intestazioni)->assertOk();
        $this->assertDatabaseHas('storico_attivita_socio', ['socio_id' => $suo->id, 'tipo_attivita' => 'Pagamento Quota', 'utente_id' => $utente->id]);
    }
}
