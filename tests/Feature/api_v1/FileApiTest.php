<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\ModuloOnline;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\RispostaModulo;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseraTemplate;
use App\Models\Utente;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Tessere\Disegno\DisegnoTessera;
use App\Services\Tessere\Disegno\DisposizioniTessera;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\TesseraPdfRenderer;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/** Tessere, ricevute e file dei moduli scaricati via API (#332). */
class FileApiTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Associazione $altra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(RolesSeeder::class);
        $this->travelTo('2026-11-10 09:00:00');
        Storage::fake('media_private');
        $this->associazione = Associazione::factory()->create();
        $this->altra = Associazione::factory()->create();
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'prova', 'nome' => 'n8n', 'permessi' => ['tessere.pdf:read', 'quote.ricevute:read', 'moduli.risposte:read'], 'attiva' => true]);
        ApiKey::create(['associazione_id' => null, 'globale' => true, 'api_key' => 'globale', 'nome' => 'Tutte', 'permessi' => ['*'], 'attiva' => true]);
    }

    private function leggi(string $percorso, string $chiave = 'prova'): TestResponse
    {
        return $this->getJson('/api/v1/'.$percorso, ['X-API-Key' => $chiave]);
    }

    private function assertPdf(TestResponse $risposta, string $nome): void
    {
        $risposta->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')->assertDownload($nome);
        $this->assertStringStartsWith('%PDF-', (string) $risposta->getContent());
    }

    private function tessera(Associazione $associazione, string $numero = 'T/2026-1'): Tessera
    {
        return Tessera::factory()->create(['associazione_id' => $associazione->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $associazione->id])->id, 'numero_tessera' => $numero, 'anno_validita' => 2026]);
    }

    /** @param array<string, mixed> $dati */
    private function quota(array $dati = [], ?Associazione $associazione = null): Quota
    {
        $associazione ??= $this->associazione;
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'data_nascita' => '2016-05-01', 'codice_fiscale' => null, 'tutore_nome' => null, 'tutore_codice_fiscale' => null]);

        return Quota::factory()->create($dati + ['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'anno' => 2026, 'categoria' => Quota::CATEGORIA_CORSO, 'data_pagamento' => '2026-11-05', 'metodo_pagamento' => 'bonifico']);
    }

    public function test_pdf_della_tessera(): void
    {
        $tessera = $this->tessera($this->associazione);

        $this->assertPdf($this->leggi("tessere/{$tessera->id}/pdf"), 'tessera_T-2026-1_2026.pdf');
        $this->assertPdf($this->leggi("tessere/{$tessera->id}/pdf?formato=cr80"), 'tessera_T-2026-1_2026.pdf');
        foreach (['?formato=a3', '?formato[]=a4'] as $query) {
            $this->leggi("tessere/{$tessera->id}/pdf{$query}")->assertStatus(400)->assertJsonPath('code', 'invalid_formato');
        }

        $altrui = $this->tessera($this->altra, 'X9');
        $this->leggi("tessere/{$altrui->id}/pdf")->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->assertPdf($this->leggi("tessere/{$altrui->id}/pdf", 'globale'), 'tessera_X9_2026.pdf');

        $scarichi = Activity::query()->where('log_name', 'accessi')->where('event', 'scaricato')->get();
        $this->assertCount(3, $scarichi);
        $this->assertSame('Tessera scaricata via API (chiave API «n8n»)', $scarichi->first()->description);
    }

    public function test_leggere_gli_elenchi_non_basta_per_i_pdf(): void
    {
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'elenchi', 'nome' => 'Vecchia', 'permessi' => ['tessere:read', 'quote:read'], 'attiva' => true]);
        $tessera = $this->tessera($this->associazione);
        $quota = $this->quota();
        app(RicevutaService::class)->emettiPerQuota($quota);

        $this->leggi("tessere/{$tessera->id}", 'elenchi')->assertOk();
        $this->leggi("tessere/{$tessera->id}/pdf", 'elenchi')->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->leggi("quote/dettaglio/{$quota->id}/ricevuta.pdf", 'elenchi')->assertForbidden();
    }

    public function test_il_formato_di_base_e_quello_che_riceve_il_socio(): void
    {
        $tessera = $this->tessera($this->associazione);
        $this->assertSame(FormatoStampaTessera::A4, app(TesseraPdfRenderer::class)->formatoPerIlSocio($tessera));

        $disposizione = array_values(DisposizioniTessera::tutte())[0];
        TesseraTemplate::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Tessera', 'contenuto' => '', 'attivo' => true, 'disegno' => DisegnoTessera::valida(['fronte' => $disposizione['fronte'], 'retro' => null])]);
        $this->app->forgetInstance(TesseraPdfRenderer::class);
        $this->assertSame(FormatoStampaTessera::CR80, app(TesseraPdfRenderer::class)->formatoPerIlSocio($tessera->fresh()));
    }

    public function test_un_token_limitato_a_una_sede(): void
    {
        $mia = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Mia']);
        $altraSede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Altra']);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles(['operatore']);
        $operatore->sedi()->sync([$mia->id]);
        $operatore->forceFill(['limitato_sedi' => true])->save();
        $token = ['Authorization' => 'Bearer '.$operatore->createToken('Mio', ['tessere.pdf:read', 'quote.ricevute:read', 'moduli.risposte:read'])->plainTextToken];

        $vicina = $this->tessera($this->associazione, 'V1');
        $vicina->socio->update(['sede_id' => $mia->id]);
        $lontana = $this->tessera($this->associazione, 'L1');
        $lontana->socio->update(['sede_id' => $altraSede->id]);
        $quota = $this->quota();
        $quota->socio->update(['sede_id' => $altraSede->id]);
        app(RicevutaService::class)->emettiPerQuota($quota);

        $this->assertPdf($this->getJson("/api/v1/tessere/{$vicina->id}/pdf", $token), 'tessera_V1_2026.pdf');
        $this->assertSame($operatore->id, Activity::query()->where('event', 'scaricato')->sole()->causer_id);
        $this->getJson("/api/v1/tessere/{$lontana->id}/pdf", $token)->assertNotFound();
        $this->getJson("/api/v1/quote/dettaglio/{$quota->id}/ricevuta.pdf", $token)->assertNotFound();
        $risposta = $this->risposta();
        $this->getJson("/api/v1/moduli/{$risposta->modulo_id}/risposte/{$risposta->id}/allegati/1", $token)->assertForbidden();
    }

    public function test_ricevuta_solo_se_gia_emessa(): void
    {
        $quota = $this->quota();
        $url = "quote/dettaglio/{$quota->id}/ricevuta.pdf";

        // Il GET non consuma un numero
        $this->leggi($url)->assertStatus(409)->assertJsonPath('code', 'receipt_not_issued');
        $this->assertSame(0, Ricevuta::allTenants()->count());

        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota);
        $this->assertPdf($this->leggi($url), app(RicevutaService::class)->nomeFile($ricevuta));

        $daPagare = $this->quota(['data_pagamento' => null, 'metodo_pagamento' => null]);
        $this->leggi("quote/dettaglio/{$daPagare->id}/ricevuta.pdf")->assertStatus(409)->assertJsonPath('code', 'quota_not_paid');
        $altrui = $this->quota([], $this->altra);
        $this->leggi("quote/dettaglio/{$altrui->id}/ricevuta.pdf")->assertNotFound();
        $this->leggi("quote/dettaglio/{$altrui->id}/ricevuta.pdf", 'globale')->assertStatus(409);
    }

    public function test_ricevuta_a_cui_manca_il_codice_fiscale(): void
    {
        $this->attivaAsd($this->associazione);
        $this->associazione->asdFisco()->aggiorna(['detrazione_attiva' => true, 'detrazione_testo' => 'Per {codice_fiscale}, pagato da {codice_fiscale_pagante}.']);
        $quota = $this->quota();
        app(RicevutaService::class)->emettiPerQuota($quota, ['nome' => 'Rita Riservata', 'codice_fiscale' => null]);
        $url = "quote/dettaglio/{$quota->id}/ricevuta.pdf";

        $risposta = $this->leggi($url)->assertStatus(409)->assertJsonPath('code', 'missing_fiscal_data');
        $this->assertEqualsCanonicalizing(['codice_fiscale', 'codice_fiscale_pagante'], $risposta->json('mancanti'));
        $this->assertStringNotContainsString('Riservata', (string) $risposta->getContent());
        $this->assertStringStartsWith('%PDF-', (string) $this->leggi($url.'?senza_detrazione=1')->assertOk()->getContent());

        // Arrivati i dati, la nota si completa da sola
        $quota->socio->update(['codice_fiscale' => 'BNCLCU16E01H501L', 'tutore_nome' => 'Rita Riservata', 'tutore_codice_fiscale' => 'RSSMRA85T10A326S']);
        $this->leggi($url)->assertOk();
        $this->assertStringContainsString('BNCLCU16E01H501L', (string) Ricevuta::allTenants()->sole()->nota_fiscale);
    }

    /** @param array<string, mixed> $dati */
    private function risposta(array $dati = [], ?Associazione $associazione = null): RispostaModulo
    {
        $associazione ??= $this->associazione;
        $modulo = ModuloOnline::query()->withoutGlobalScopes()->create([
            'associazione_id' => $associazione->id, 'titolo' => 'Segnalazione', 'accesso' => 'invito', 'pubblicato' => true, 'informativa' => 'Per il parco', 'giorni_conservazione' => 30,
            'campi' => [['id' => 'c0000000a', 'etichetta' => 'Foto', 'tipo' => 'file', 'opzioni' => [], 'obbligatorio' => true, 'aiuto' => null]],
        ]);

        return RispostaModulo::query()->withoutGlobalScopes()->create($dati + [
            'associazione_id' => $associazione->id, 'modulo_id' => $modulo->id, 'informativa' => 'Per il parco', 'elimina_il' => now()->addDays(30),
            'dati' => ['c0000000a' => ['etichetta' => 'Foto', 'tipo' => 'file', 'valore' => 'albero.txt']],
        ]);
    }

    private function allega(RispostaModulo $risposta): int
    {
        return (int) $risposta->addMedia(UploadedFile::fake()->createWithContent('albero.txt', 'Un albero caduto'))
            ->withCustomProperties(['campo' => 'c0000000a', 'nome_originale' => 'albero caduto.txt'])->toMediaCollection(RispostaModulo::COLLEZIONE_ALLEGATI)->id;
    }

    public function test_file_di_una_risposta(): void
    {
        $risposta = $this->risposta();
        $id = $this->allega($risposta);
        $base = "moduli/{$risposta->modulo_id}/risposte/{$risposta->id}";

        $allegato = $this->leggi($base)->assertOk()->json('risposta.allegati.0');
        $this->assertSame(['id' => $id, 'campo' => 'c0000000a', 'nome' => 'albero caduto.txt', 'tipo' => 'text/plain', 'dimensione' => 16], $allegato);
        $file = $this->leggi("{$base}/allegati/{$id}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertDownload('albero caduto.txt');
        $this->assertSame('Un albero caduto', $file->streamedContent());

        // Un altro id, un'altra risposta, un altro modulo, un'altra associazione
        $altra = $this->risposta();
        $altrui = $this->risposta([], $this->altra);
        $suo = $this->allega($altrui);
        foreach (["{$base}/allegati/999999", "moduli/{$altra->modulo_id}/risposte/{$altra->id}/allegati/{$id}", "moduli/{$altra->modulo_id}/risposte/{$risposta->id}/allegati/{$id}", "{$base}/allegati/{$suo}", "moduli/{$altrui->modulo_id}/risposte/{$altrui->id}/allegati/{$suo}"] as $percorso) {
            $this->leggi($percorso)->assertNotFound()->assertJsonPath('code', 'not_found');
        }
        $this->leggi("moduli/{$altrui->modulo_id}/risposte/{$altrui->id}/allegati/{$suo}", 'globale')->assertOk();

        // Il file sul disco non c'è più: 404, non un file vuoto
        $media = $risposta->getMedia(RispostaModulo::COLLEZIONE_ALLEGATI)->sole();
        Storage::disk('media_private')->delete($media->getPathRelativeToRoot());
        $this->leggi("{$base}/allegati/{$id}")->assertNotFound();
    }

    public function test_risposta_oltre_il_termine_anche_se_accorciato_dopo(): void
    {
        $risposta = $this->risposta();
        $id = $this->allega($risposta);
        $modulo = ModuloOnline::allTenants()->findOrFail($risposta->modulo_id);
        $base = "moduli/{$modulo->id}/risposte";
        $this->travel(6)->days();
        $this->leggi("{$base}/{$risposta->id}/allegati/{$id}")->assertOk();
        $this->assertSame([1, 0], [$modulo->risposteConservate()->count(), $modulo->risposteScadute()->count()]);

        $modulo->update(['giorni_conservazione' => 5]);
        $this->assertSame([0, 1], [$modulo->risposteConservate()->count(), $modulo->risposteScadute()->count()]);
        $this->leggi("{$base}/{$risposta->id}/allegati/{$id}")->assertNotFound();
        $this->leggi("{$base}/{$risposta->id}")->assertNotFound();
        $this->leggi($base)->assertOk()->assertJsonPath('total', 0);
        $this->leggi('moduli')->assertJsonPath('moduli.0.risposte', 0);
        $this->artisan('moduli:cancella-risposte')->assertSuccessful();
        $this->assertSame(0, RispostaModulo::allTenants()->count());
    }
}
