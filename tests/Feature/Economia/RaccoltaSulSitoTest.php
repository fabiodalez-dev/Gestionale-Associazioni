<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\Movimento;
use App\Models\RaccoltaFondi;
use App\Models\RigaBanca;
use App\Models\Sede;
use App\Models\Utente;
use App\Services\Economia\DonazioneService;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use App\Support\Media\RiduciImmagine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Spatie\Honeypot\ProtectAgainstSpam;
use Tests\TestCase;

/** Raccolta fondi con la sua pagina sul sito: obiettivo, totale, donazione diretta, date. */
class RaccoltaSulSitoTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private RaccoltaFondi $raccolta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-10 10:00:00');
        $this->configuraTenant();
        $this->associazione->forceFill(['slug' => 'dona-test', 'frontend_pubblico_attivo' => true])->save();
        $this->withoutMiddleware(ProtectAgainstSpam::class);
        Notification::fake();
        Storage::fake('media_private');
        $this->raccolta = $this->raccolta();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $dati */
    private function raccolta(array $dati = []): RaccoltaFondi
    {
        return RaccoltaFondi::create($dati + ['associazione_id' => $this->associazione->id, 'nome' => 'Un pulmino nuovo', 'dal' => '2027-03-01', 'al' => '2027-03-31', 'pubblica' => true, 'testo' => 'Serve per portare i ragazzi alle gare.', 'obiettivo' => 1000]);
    }

    private function pagina(?RaccoltaFondi $raccolta = null): string
    {
        return '/a/dona-test/raccolte/'.($raccolta ?? $this->raccolta)->id;
    }

    /** @param  array<string, mixed>  $dati */
    private function pagata(float $importo, array $dati = []): Donazione
    {
        return app(DonazioneService::class)->registraPagata($dati + ['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Mario Rossi', 'importo' => $importo, 'gateway' => 'bonifico', 'pagata_at' => '2027-03-05', 'raccolta_id' => $this->raccolta->id], false);
    }

    private function staff(): self
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    public function test_donazione_dal_sito_entra_nella_raccolta_e_nel_rendiconto(): void
    {
        $this->configuraStripe();
        $this->mock(StripeGatewayInterface::class, fn ($m) => $m->shouldReceive('createCheckoutSession')->once()->andReturn('https://checkout.stripe.com/x'));

        $this->get($this->pagina())->assertOk()->assertSee('Un pulmino nuovo')->assertSee('Serve per portare')->assertSee('raccolti su € 1.000')->assertSee('(0%)')
            ->assertSee('name="raccolta" value="'.$this->raccolta->id.'"', false)->assertDontSee('name="frequenza"', false);
        $this->post('/a/dona-test/dona', ['importo' => '250', 'donatore_nome' => 'Lucia Bianchi', 'donatore_email' => 'lucia@example.com', 'gateway' => 'stripe', 'raccolta' => $this->raccolta->id])
            ->assertVersoIlPagamento('https://checkout.stripe.com/x');
        $donazione = Donazione::allTenants()->sole();
        $this->assertSame($this->raccolta->id, $donazione->raccolta_id);
        // Finché il circuito non conferma non conta
        $this->assertSame(0.0, $this->raccolta->raccolto());

        app(DonazioneService::class)->onPagamentoCompletato($donazione->id, $this->associazione->id, 'stripe', 'pi_1');
        app(DonazioneService::class)->onPagamentoCompletato($donazione->id, $this->associazione->id, 'stripe', 'pi_1');
        $this->assertSame(250.0, $this->raccolta->raccolto());
        $this->assertSame($this->raccolta->id, Movimento::allTenants()->sole()->raccolta_id);
        $this->get($this->pagina())->assertSee('€ 250')->assertSee('(25%)')->assertDontSee('Lucia')->assertDontSee('lucia@example.com');
        $this->staff()->get(route('raccolte.show', $this->raccolta))->assertOk()->assertSee('250,00')->assertSee('dona-test/raccolte/'.$this->raccolta->id);
    }

    public function test_totale_con_donazioni_a_mano_incassi_e_spese(): void
    {
        $this->staff()->post(route('donazioni.store'), ['donatore_nome' => 'Mario Rossi', 'importo' => '100.50', 'pagata_at' => '2027-03-05', 'gateway' => 'contanti', 'raccolta_id' => $this->raccolta->id])->assertSessionHasNoErrors();
        $this->pagata(40, ['raccolta_id' => null]);
        // Il banchetto in piazza, e una spesa: la spesa non riduce il raccolto
        foreach (['entrata' => 60, 'uscita' => 30] as $tipo => $importo) {
            Movimento::create(['associazione_id' => $this->associazione->id, 'tipo' => $tipo, 'importo' => $importo, 'data' => '2027-03-06', 'descrizione' => 'Banchetto', 'raccolta_id' => $this->raccolta->id]);
        }
        $this->assertSame(160.5, $this->raccolta->raccolto());
        $this->get(route('raccolte.show', $this->raccolta))->assertSee('130,50')->assertSee('Raccolti € 160,50');
        $this->get($this->pagina())->assertSee('€ 160,50')->assertSee('(16%)');

        // Anche chi vede una sola sede legge il totale vero
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $limitato->assegnaSedi([Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord'])->id]);
        $this->actingAs($limitato->fresh())->get($this->pagina())->assertSee('€ 160,50');
    }

    public function test_dall_estratto_conto_e_raccolte_di_altre_associazioni(): void
    {
        $riga = RigaBanca::create(['associazione_id' => $this->associazione->id, 'data' => '2027-03-08', 'importo' => 75, 'descrizione' => 'Bonifico Verdi', 'impronta' => hash('sha256', 'a')]);
        $altra = $this->raccolta(['associazione_id' => Associazione::factory()->create()->id]);
        $dati = ['donatore_nome' => 'Ugo Verdi'];
        $this->staff()->get(route('banca.index'))->assertOk()->assertSee('Un pulmino nuovo');
        $this->post(route('banca.donazione', $riga), $dati + ['raccolta_id' => $altra->id])->assertSessionHasErrors('raccolta_id');
        $this->post(route('donazioni.store'), $dati + ['importo' => '5', 'pagata_at' => '2027-03-05', 'gateway' => 'contanti', 'raccolta_id' => $altra->id])->assertSessionHasErrors('raccolta_id');
        $this->post(route('banca.donazione', $riga), $dati + ['raccolta_id' => $this->raccolta->id])->assertSessionHasNoErrors();
        $this->assertSame(75.0, $this->raccolta->raccolto());
        $this->get(route('donazioni.index'))->assertOk()->assertSee('Un pulmino nuovo');

        $this->get($this->pagina($altra))->assertNotFound();
    }

    public function test_chi_lavora_in_un_altra_associazione_vede_la_pagina_giusta(): void
    {
        $this->configuraStripe();
        $this->mock(StripeGatewayInterface::class, fn ($m) => $m->shouldNotReceive('createCheckoutSession'));
        $this->pagata(300);
        $altra = Associazione::factory()->create();
        $loro = $this->raccolta(['associazione_id' => $altra->id, 'nome' => 'Raccolta di altri']);
        $collega = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);

        $this->actingAs($collega)->withSession(['associazione_id' => $altra->id]);
        $this->get($this->pagina())->assertOk()->assertSee('€ 300')->assertSee('(30%)');
        $this->get('/a/dona-test/dona')->assertSee('Un pulmino nuovo')->assertDontSee('Raccolta di altri');
        $this->get($this->pagina($loro))->assertNotFound();
        $this->post('/a/dona-test/dona', ['importo' => '10', 'anonimo' => 1, 'donatore_email' => 'x@example.com', 'gateway' => 'stripe', 'raccolta' => $loro->id])->assertNotFound();
        $this->assertSame(1, Donazione::allTenants()->count());
    }

    public function test_la_foto_perde_i_metadati_o_non_si_pubblica(): void
    {
        // Un PNG piccolo con un blocco di testo, come fanno le app che scrivono la posizione
        $png = UploadedFile::fake()->image('a.png', 40, 30)->getContent();
        $testo = "Comment\0lat 45.4";
        $blocco = pack('N', strlen($testo)).'tEXt'.$testo.pack('N', crc32('tEXt'.$testo));
        $conPosizione = substr($png, 0, 33).$blocco.substr($png, 33);
        $salva = fn (string $contenuto) => $this->staff()->put(route('raccolte.pagina', $this->raccolta), ['testo' => 'x', 'foto' => UploadedFile::fake()->createWithContent('a.png', $contenuto)]);
        $salva($conPosizione)->assertSessionHasNoErrors();
        $media = $this->raccolta->fresh()->getFirstMedia(RaccoltaFondi::COLLEZIONE_FOTO);
        $this->assertStringNotContainsString('lat 45.4', (string) file_get_contents($media->getPath()));

        // Troppi pixel dichiarati, oppure senza quello che serve a ricodificarla
        $enorme = substr($png, 0, 16).pack('NN', 20000, 20000).substr($png, 24);
        $salva($enorme)->assertSessionHasErrors('foto');
        $estensioni = RiduciImmagine::$estensioni;
        try {
            RiduciImmagine::$estensioni = ['estensione_che_manca'];
            $salva($conPosizione)->assertSessionHasErrors('foto');
        } finally {
            RiduciImmagine::$estensioni = $estensioni;
        }
        $this->assertSame($media->id, $this->raccolta->fresh()->getFirstMedia(RaccoltaFondi::COLLEZIONE_FOTO)->id);
    }

    public function test_rimborso_scala_dal_totale_e_resta_nel_rendiconto(): void
    {
        $this->pagata(200);
        $resa = $this->pagata(100);
        app(DonazioneService::class)->rimborsa($resa, '2027-03-09', $this->admin->id);

        $this->assertSame(200.0, $this->raccolta->raccolto());
        $uscita = Movimento::allTenants()->where('tipo', Movimento::TIPO_USCITA)->sole();
        $this->assertSame($this->raccolta->id, $uscita->raccolta_id);
        $this->staff()->get(route('raccolte.show', $this->raccolta))->assertSee('Entrate € 300,00, uscite € 100,00');

        // Se la segreteria ha tolto l'incasso dal rendiconto, il rimborso non ci entra
        $fuori = $this->pagata(50);
        $fuori->movimento()->sole()->update(['raccolta_id' => null]);
        app(DonazioneService::class)->rimborsa($fuori, '2027-03-09', $this->admin->id);
        $this->assertSame(3, Movimento::allTenants()->where('raccolta_id', $this->raccolta->id)->count());
    }

    public function test_si_dona_solo_nelle_date(): void
    {
        $this->configuraStripe();
        $this->mock(StripeGatewayInterface::class, fn ($m) => $m->shouldNotReceive('createCheckoutSession'));
        $dona = fn (RaccoltaFondi $r) => $this->post('/a/dona-test/dona', ['importo' => '10', 'anonimo' => 1, 'donatore_email' => 'x@example.com', 'gateway' => 'stripe', 'raccolta' => $r->id]);

        $futura = $this->raccolta(['nome' => 'Futura', 'dal' => '2027-04-01', 'al' => '2027-04-30']);
        $this->get($this->pagina($futura))->assertOk()->assertSee('dal 01/04/2027')->assertDontSee('name="importo"', false);
        $dona($futura)->assertRedirect(url($this->pagina($futura)))->assertSessionHas('checkout_error');

        $this->assertTrue($this->raccolta->aperta());
        // L'ultimo giorno vale fino a mezzanotte in Italia
        $this->travelTo('2027-03-31 21:30:00');
        $this->assertTrue($this->raccolta->aperta());
        $this->travelTo('2027-03-31 22:30:00');
        $this->assertFalse($this->raccolta->aperta());
        $this->get($this->pagina())->assertOk()->assertSee('Raccolta chiusa il 31/03/2027')->assertDontSee('name="importo"', false);
        $dona($this->raccolta)->assertSessionHas('checkout_error');
        $this->assertSame(0, Donazione::allTenants()->count());

        // Chi ha cominciato a pagare prima della chiusura conta lo stesso
        $iniziata = Donazione::create(['associazione_id' => $this->associazione->id, 'importo' => 20, 'raccolta_id' => $this->raccolta->id]);
        app(DonazioneService::class)->onPagamentoCompletato($iniziata->id, $this->associazione->id, 'stripe', 'pi_2');
        $this->assertSame(20.0, $this->raccolta->raccolto());
    }

    public function test_elenco_sitemap_e_pagine_nascoste(): void
    {
        $nascosta = $this->raccolta(['nome' => 'Segreta', 'pubblica' => false]);
        $chiusa = $this->raccolta(['nome' => 'Finita', 'dal' => '2027-01-01', 'al' => '2027-01-31']);
        $this->get('/a/dona-test/dona')->assertOk()->assertSee('Un pulmino nuovo')->assertSee('fino al 31/03/2027')->assertDontSee('Segreta')->assertDontSee('Finita');
        $this->get($this->pagina($nascosta))->assertNotFound();
        $this->get($this->pagina($nascosta).'/foto')->assertNotFound();
        $this->get('/a/dona-test/raccolte/non-un-id')->assertNotFound();
        $this->post('/a/dona-test/dona', ['importo' => '10', 'anonimo' => 1, 'donatore_email' => 'x@example.com', 'gateway' => 'stripe', 'raccolta' => $nascosta->id]);
        $this->assertSame(0, Donazione::allTenants()->count());

        $mappa = $this->get('/a/dona-test/sitemap.xml')->assertOk()->getContent();
        $this->assertStringContainsString($this->raccolta->id, $mappa);
        $this->assertStringNotContainsString($nascosta->id, $mappa);
        $this->assertStringNotContainsString($chiusa->id, $mappa);
    }

    public function test_la_segreteria_scrive_la_pagina(): void
    {
        $raccolta = $this->raccolta(['pubblica' => false, 'testo' => null, 'obiettivo' => null]);
        $salva = fn (array $dati) => $this->staff()->put(route('raccolte.pagina', $raccolta), $dati);
        $salva(['pubblica' => 1])->assertSessionHasErrors('testo');
        $salva(['obiettivo' => '0', 'foto' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])->assertSessionHasErrors(['obiettivo', 'foto']);
        $salva(['pubblica' => 1, 'testo' => "Riga <b>uno</b>\nRiga due", 'foto' => UploadedFile::fake()->image('pulmino.jpg', 3000, 1500)])->assertSessionHas('success', 'La pagina è sul sito.');

        // Senza obiettivo c'è il totale e non la barra
        $this->get($this->pagina($raccolta))->assertOk()->assertSee('Riga &lt;b&gt;uno', false)->assertSee('raccolti finora')->assertDontSee('role="progressbar"', false)->assertSee($this->pagina($raccolta).'/foto', false);
        $this->get($this->pagina($raccolta).'/foto')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertCount(1, $raccolta->fresh()->getMedia(RaccoltaFondi::COLLEZIONE_FOTO));
        // La foto non è un allegato del rendiconto
        $this->assertCount(0, $raccolta->fresh()->getMedia(RaccoltaFondi::COLLEZIONE_ALLEGATI));

        $salva(['testo' => 'Bozza', 'togli_foto' => 1])->assertSessionHas('success', 'Pagina salvata: non è sul sito.');
        $this->assertNull($raccolta->fresh()->getFirstMedia(RaccoltaFondi::COLLEZIONE_FOTO));
        $this->get($this->pagina($raccolta))->assertNotFound();

        $this->actingAs($this->creaUtenteSenzaPermessi())->put(route('raccolte.pagina', $raccolta), ['testo' => 'x'])->assertForbidden();
    }

    public function test_esito_e_oltre_l_obiettivo(): void
    {
        $this->pagata(1500);
        $this->get($this->pagina())->assertSee('(150%)')->assertSee('width: 100%', false);

        $donazione = Donazione::create(['associazione_id' => $this->associazione->id, 'importo' => 20, 'raccolta_id' => $this->raccolta->id]);
        $esito = fn () => $this->get(URL::signedRoute('pubblico.dona.esito', ['associazione' => 'dona-test', 'donazione' => $donazione->id, 'esito' => 'cancel']))->assertOk();
        $esito()->assertSee($this->pagina(), false);
        // Tolta la raccolta, la donazione resta e si riprova dalla pagina generale
        $this->raccolta->delete();
        $this->assertNull($donazione->fresh()->raccolta_id);
        $esito()->assertSee('/a/dona-test/dona"', false);
    }
}
