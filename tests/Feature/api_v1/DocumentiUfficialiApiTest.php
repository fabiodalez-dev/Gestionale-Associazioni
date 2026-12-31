<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\RegistrazioneProtocollo;
use App\Models\RegistroArchiviato;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Support\Media\CaricaAllegato;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DocumentazioneApi;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Verbali e registri archiviati letti da un archivio esterno (#413). */
class DocumentiUfficialiApiTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use DocumentazioneApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->travelTo('2026-01-10 10:00:00');
        Storage::fake('media_private');
        $this->configuraTenant();
        $this->chiave('tutto', ['*']);
    }

    /** @param  list<string>  $permessi */
    private function chiave(string $nome, array $permessi): void
    {
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => $nome, 'nome' => $nome, 'permessi' => $permessi, 'attiva' => true]);
    }

    private function leggi(string $percorso, string $chiave = 'tutto'): TestResponse
    {
        return $this->getJson('/api/v1/'.$percorso, ['X-API-Key' => $chiave]);
    }

    /** @param  array<string, mixed>  $dati */
    private function verbale(array $dati = []): Verbale
    {
        return Verbale::query()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => 'Seduta di dicembre', 'numero' => 3, 'anno' => 2025, 'data_riunione' => '2025-12-18',
            'tipo_riunione' => 'Consiglio Direttivo', 'deliberazioni' => 'Testo da non mostrare', 'approvato' => false]);
    }

    private function firmatario(Verbale $verbale, string $nome, ?string $firmato = null): VerbaleFirmatario
    {
        return $verbale->firmatari()->create(['associazione_id' => $verbale->associazione_id, 'nome' => $nome, 'firmato_at' => $firmato, 'metodo' => $firmato === null ? null : VerbaleFirmatario::SU_CARTA]);
    }

    private function archivia(string $registro, ?int $anno = null): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('registri-archiviati.store', $registro), ['anno' => $anno])->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function protocolla(string $oggetto): void
    {
        $this->travelTo('2025-11-20 09:00:00');
        DB::transaction(fn () => RegistrazioneProtocollo::registra($this->associazione->id, ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2025-11-20', 'corrispondente' => 'Comune', 'oggetto' => $oggetto]));
        $this->travelTo('2026-01-10 10:00:00');
    }

    public function test_elenco_e_filtri_dei_verbali_senza_il_testo(): void
    {
        $bozza = $this->verbale();
        $assemblea = $this->verbale(['titolo' => 'Assemblea', 'numero' => 1, 'anno' => 2026, 'data_riunione' => '2026-01-05', 'tipo_riunione' => 'Assemblea Ordinaria', 'approvato' => true, 'data_approvazione' => '2026-01-08']);
        // Quelli di una volta non hanno numero: conta la riunione
        $vecchio = $this->verbale(['titolo' => 'Vecchio', 'numero' => null, 'anno' => null, 'data_riunione' => '2019-05-02', 'approvato' => true]);
        $cestino = $this->verbale(['titolo' => 'Cestino', 'numero' => 4]);
        $cestino->delete();
        $altrui = $this->verbale(['associazione_id' => Associazione::factory()->create()->id]);
        $trova = fn (string $filtri): array => collect($this->leggi('verbali'.$filtri)->assertOk()->json('verbali'))->pluck('id')->sort()->values()->all();
        $ordina = fn (Verbale ...$v): array => collect($v)->pluck('id')->sort()->values()->all();

        $this->assertSame($ordina($bozza, $assemblea, $vecchio), $trova(''));
        $this->assertSame($ordina($assemblea, $vecchio), $trova('?approvato=1'));
        $this->assertSame($ordina($bozza), $trova('?approvato=0'));
        $this->assertSame($ordina($vecchio), $trova('?anno=2019'));
        $this->assertSame($ordina($assemblea), $trova('?tipo_riunione='.rawurlencode('Assemblea Ordinaria')));
        $this->leggi('verbali?tipo_riunione=Altro')->assertStatus(400)->assertJsonPath('code', 'invalid_filter');
        $this->leggi('verbali')->assertDontSee('Testo da non mostrare');
        foreach ([$cestino, $altrui] as $nascosto) {
            $this->leggi('verbali/'.$nascosto->id)->assertNotFound();
            $this->leggi('verbali/'.$nascosto->id.'/pdf')->assertNotFound();
        }
        $this->assertDocumentata('/verbali', 'verbali', (array) $this->leggi('verbali')->json(), ['anno', 'tipo_riunione', 'approvato', 'associazione_id', 'page', 'limit']);
        $this->postJson('/api/v1/verbali', [], ['X-API-Key' => 'tutto'])->assertStatus(405);
    }

    public function test_il_pdf_esce_solo_se_approvato_o_firmato_da_tutti(): void
    {
        $verbale = $this->verbale();
        CaricaAllegato::su($verbale, UploadedFile::fake()->createWithContent('bilancio.csv', "voce,euro\nQuote,100\n"));
        $allegato = $verbale->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI)->sole();
        $file = 'verbali/'.$verbale->id.'/allegati/'.$allegato->id;
        $scaricabile = function (bool $si) use ($verbale, $file): void {
            $this->leggi('verbali/'.$verbale->id)->assertOk()->assertJsonPath('verbale.pdf_disponibile', $si);
            foreach (['verbali/'.$verbale->id.'/pdf', $file] as $percorso) {
                $si ? $this->leggi($percorso)->assertOk() : $this->leggi($percorso)->assertStatus(409)->assertJsonPath('code', 'verbale_not_final');
            }
        };

        // Senza firmatari né approvazione è una bozza
        $scaricabile(false);
        $this->firmatario($verbale, 'Presidente', '2026-01-09 10:00:00');
        $manca = $this->firmatario($verbale, 'Segretario');
        $this->leggi('verbali/'.$verbale->id)->assertJsonPath('verbale.firme_previste', 2)->assertJsonPath('verbale.firme_raccolte', 1);
        $scaricabile(false);
        $manca->update(['firmato_at' => now(), 'metodo' => VerbaleFirmatario::SU_CARTA]);
        $scaricabile(true);

        $pdf = $this->leggi('verbali/'.$verbale->id.'/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('X-Document-Sha256');
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $dati = $this->leggi('verbali/'.$verbale->id)->json('verbale');
        $this->assertSame('bilancio.csv', $dati['allegati'][0]['nome']);
        $this->assertSame(hash('sha256', $this->leggi($file)->streamedContent()), $dati['allegati'][0]['sha256']);
        $this->assertDocumentata('/verbali/{id}', 'verbale', ['verbale' => $dati]);
        $this->assertTrue(Activity::query()->where('event', 'scaricato')->where('description', 'like', 'PDF del verbale scaricato via API%')->exists());

        // Basta l'approvazione, anche se nessuno deve firmare
        $approvato = $this->verbale(['numero' => 5, 'approvato' => true]);
        $this->leggi('verbali/'.$approvato->id.'/pdf')->assertOk();
        // L'allegato di un altro verbale non si prende da qui
        $this->leggi('verbali/'.$approvato->id.'/allegati/'.$allegato->id)->assertNotFound();
        Storage::disk($allegato->disk)->delete($allegato->getPathRelativeToRoot());
        $this->leggi($file)->assertNotFound();
    }

    public function test_registro_di_protocollo_con_impronta_e_copia_superata(): void
    {
        $this->protocolla('Prima');
        $this->archivia('protocollo', 2025);
        $vecchia = RegistroArchiviato::query()->sole();
        $this->protocolla('Seconda');
        $this->travelTo('2026-01-12 10:00:00');
        $this->archivia('protocollo', 2025);

        $registri = collect($this->leggi('registri/protocollo?anno=2025')->assertOk()->assertJsonPath('total', 2)->json('registri'));
        $this->assertNotNull($registri->firstWhere('id', $vecchia->id)['annullato_il']);
        $nuova = $registri->firstWhere('annullato_il', null);
        $this->assertSame(['protocollo', 2025, 1, 1, 2], [$nuova['tipo'], $nuova['anno'], $nuova['parte'], $nuova['parti'], $nuova['righe']]);
        $this->leggi('registri/protocollo?anno=2024')->assertOk()->assertJsonPath('total', 0);
        $this->assertDocumentata('/registri/protocollo', 'registri', ['registri' => $registri->all()], ['anno', 'tipo', 'associazione_id', 'page', 'limit']);
        $this->assertDocumentata('/registri/protocollo/{id}', 'registro', (array) $this->leggi('registri/protocollo/'.$nuova['id'])->assertOk()->json());

        $risposta = $this->leggi('registri/protocollo/'.$nuova['id'].'/pdf')->assertOk()->assertHeader('X-Document-Sha256', $nuova['sha256']);
        $percorso = $risposta->baseResponse->getFile()->getPathname();
        $this->assertSame($nuova['sha256'], hash_file('sha256', $percorso));

        // Un file cambiato non esce mai, nemmeno con un avviso
        file_put_contents($percorso, 'altro');
        $this->leggi('registri/protocollo/'.$nuova['id'].'/pdf')->assertStatus(409)->assertJsonPath('code', 'file_not_intact');
        unlink($percorso);
        $this->leggi('registri/protocollo/'.$nuova['id'].'/pdf')->assertStatus(409);
    }

    public function test_chi_legge_il_protocollo_non_legge_il_libro_soci(): void
    {
        $this->creaSocio(['data_iscrizione' => '2025-02-01']);
        $this->protocolla('Lettera');
        $this->archivia('protocollo', 2025);
        $this->archivia('libro_soci');
        $libro = RegistroArchiviato::query()->where('tipo', RegistroArchiviato::LIBRO_SOCI)->sole();
        $protocollo = RegistroArchiviato::query()->where('tipo', RegistroArchiviato::PROTOCOLLO)->sole();
        $this->chiave('posta', ['registri.protocollo:read']);
        $this->chiave('soci', ['registri.soci:read']);

        $this->leggi('registri/soci', 'soci')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('registri.0.tipo', 'libro_soci')->assertJsonPath('registri.0.anno', null);
        $this->leggi('registri/soci/'.$libro->id.'/pdf', 'soci')->assertOk();
        $this->leggi('registri/protocollo', 'soci')->assertForbidden();
        $this->leggi('registri/soci', 'posta')->assertForbidden();
        // Nemmeno passando dall'indirizzo per cui si ha il permesso
        foreach (['', '/pdf'] as $coda) {
            $this->leggi('registri/protocollo/'.$libro->id.$coda, 'posta')->assertNotFound();
            $this->leggi('registri/soci/'.$protocollo->id.$coda, 'soci')->assertNotFound();
        }
        $this->leggi('registri/protocollo?tipo=libro_soci', 'posta')->assertStatus(400);

        $altra = Associazione::factory()->create();
        ApiKey::create(['associazione_id' => $altra->id, 'api_key' => 'altra', 'nome' => 'Altra', 'permessi' => ['*'], 'attiva' => true]);
        $this->leggi('registri/soci', 'altra')->assertOk()->assertJsonPath('total', 0);
        $this->leggi('registri/soci/'.$libro->id.'/pdf', 'altra')->assertNotFound();
    }

    public function test_un_token_personale_segue_i_permessi_di_chi_lo_possiede(): void
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $token = ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['*'])->plainTextToken];
        $stato = function (array $permessi) use ($utente, $token): array {
            $utente->syncPermissions($permessi);
            $this->app['auth']->forgetGuards();

            return array_map(function (string $percorso) use ($token): int {
                $this->app['auth']->forgetGuards();

                return $this->getJson('/api/v1/'.$percorso, $token)->status();
            }, ['verbali', 'registri/protocollo', 'registri/soci']);
        };

        $this->assertSame([403, 403, 403], $stato([]));
        $this->assertSame([200, 403, 403], $stato(['verbali.view']));
        // Il protocollo chiede tutti e due, come nel gestionale
        $this->assertSame([403, 403, 403], $stato(['protocollo.view']));
        $this->assertSame([200, 200, 403], $stato(['protocollo.view', 'verbali.view']));
        $this->assertSame([403, 403, 200], $stato(['soci.view']));
    }
}
