<?php

namespace Tests\Feature\Adempimenti;

use App\Http\Controllers\AllegatiController;
use App\Models\Associazione;
use App\Models\Progetto;
use App\Models\RegistrazioneProtocollo;
use App\Models\Utente;
use App\Services\Economia\Scadenzario;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Termini di risposta, collegamenti e file .eml nel protocollo (#320). */
class ProtocolloTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->travelTo('2026-12-29 10:00:00');
        Storage::fake('media_private');
    }

    /** @param array<string, mixed> $dati */
    private function invia(array $dati = []): TestResponse
    {
        return $this->post(route('protocollo.store'), $dati + ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-21', 'corrispondente' => 'Comune', 'oggetto' => 'Convocazione']);
    }

    /** @param array<string, mixed> $dati */
    private function registra(array $dati = []): RegistrazioneProtocollo
    {
        $this->invia($dati)->assertSessionHasNoErrors();

        return RegistrazioneProtocollo::query()->orderByDesc('anno')->orderByDesc('numero')->firstOrFail();
    }

    /** @return list<string> */
    private function scadenze(?Utente $utente = null): array
    {
        return app(Scadenzario::class)->voci($utente ?? $this->admin, OraItaliana::giorno(), OraItaliana::giorno()->addYear(), 'protocollo')->pluck('titolo')->all();
    }

    private function eml(string $contenuto, string $nome = 'busta.eml'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nome, $contenuto);
    }

    public function test_il_termine_lo_chiude_solo_una_risposta(): void
    {
        $prima = $this->registra(['scadenza_il' => '2027-01-20']);
        $this->assertSame(['Risposta al protocollo 0001/2026'], $this->scadenze());
        $this->assertTrue($prima->isDaRiscontrare());

        // Un secondo messaggio dello stesso ente non è una risposta
        $this->registra(['precedente' => '1/2026']);
        $this->assertSame(['Risposta al protocollo 0001/2026'], $this->scadenze());

        $risposta = $this->registra(['verso' => 'uscita', 'precedente' => '0001/2026', 'oggetto' => 'Risposta']);
        $this->assertSame($prima->id, $risposta->precedente_id);
        $this->assertSame([], $this->scadenze());
        $this->assertFalse($prima->fresh()->isDaRiscontrare());

        // Annullata la risposta, il termine torna aperto
        $this->post(route('protocollo.annulla', $risposta), ['motivo_annullo' => 'Errore'])->assertSessionHasNoErrors();
        $this->assertSame(['Risposta al protocollo 0001/2026'], $this->scadenze());
        $this->assertTrue($prima->fresh()->isDaRiscontrare());

        $this->post(route('protocollo.annulla', $prima), ['motivo_annullo' => 'Errore'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->scadenze());
    }

    public function test_termine_e_collegamenti_si_cambiano_il_resto_no(): void
    {
        $prima = $this->registra();
        $registrazione = $this->registra(['oggetto' => 'Seconda']);
        $url = route('protocollo.collega', $registrazione);

        $this->put($url, ['scadenza_il' => '2027-01-20', 'precedente' => '1/2026', 'oggetto' => 'Cambiato', 'numero' => 9, 'corrispondente' => 'Altro'])->assertSessionHasNoErrors();
        $registrazione->refresh();
        $this->assertSame(['Seconda', 2, 'Comune', '2027-01-20', $prima->id], [$registrazione->oggetto, $registrazione->numero, $registrazione->corrispondente, $registrazione->scadenza_il?->toDateString(), $registrazione->precedente_id]);

        // «Non serve altro» chiude, ripeterlo non sposta la data, toglierlo riapre
        $this->put($url, ['scadenza_il' => '2027-01-20', 'evasa' => '1'])->assertSessionHasNoErrors();
        $evasa = $registrazione->fresh()->evasa_il;
        $this->assertSame([], $this->scadenze());
        $this->travel(1)->days();
        $this->put($url, ['scadenza_il' => '2027-01-20', 'evasa' => '1']);
        $this->assertEquals($evasa, $registrazione->fresh()->evasa_il);
        $this->put($url, ['scadenza_il' => '2027-01-20']);
        $this->assertCount(1, $this->scadenze());
        $this->assertNull($registrazione->fresh()->precedente_id);

        foreach (['9/2026', '2/2026', 'boh', '3/2025'] as $numero) {
            $this->put($url, ['precedente' => $numero])->assertSessionHasErrors('precedente');
        }
        $this->put(route('protocollo.collega', $prima), ['precedente' => '2/2026'])->assertSessionHasErrors('precedente');

        $this->post(route('protocollo.annulla', $registrazione), ['motivo_annullo' => 'x']);
        $this->put($url, ['scadenza_il' => '2027-01-20'])->assertStatus(409);
    }

    public function test_elenco_con_ritardi_rimandi_e_ricerca_per_numero(): void
    {
        $this->registra(['scadenza_il' => '2026-12-20', 'oggetto' => 'Diffida']);
        $this->registra(['verso' => 'entrata', 'precedente' => '1/2026', 'oggetto' => 'Sollecito']);
        $this->registra(['scadenza_il' => '2027-02-01', 'oggetto' => 'Istanza']);

        $this->get(route('protocollo.index'))->assertOk()->assertSee('In ritardo: risposta entro il 20/12/2026')->assertSee('Risposta entro il 01/02/2027')
            ->assertSee('Risponde a')->assertSee('Seguito da')->assertSee('Da riscontrare (2)');
        $this->get(route('protocollo.index', ['cerca' => '2/2026']))->assertSee('Sollecito')->assertDontSee('Istanza');
        // Anche l'anno dopo, partendo dalla pagina dell'anno nuovo
        $this->travelTo('2027-01-10 10:00:00');
        $this->get(route('protocollo.index', ['termini' => 1]))->assertSeeInOrder(['Diffida', 'Istanza'])->assertDontSee('Sollecito</td>', false);
        $this->get(route('protocollo.index'))->assertDontSee('Diffida');
        $this->get(route('protocollo.pdf', ['anno' => 2026]))->assertOk();
    }

    public function test_rispondi_compila_il_modulo(): void
    {
        $prima = $this->registra(['corrispondente' => 'Regione X']);

        $this->get(route('protocollo.index', ['rispondi' => $prima->id]))->assertOk()->assertSee('value="0001/2026"', false)->assertSee('value="Regione X"', false)
            ->assertSee('<option value="uscita" selected>', false);
        $this->get(route('protocollo.index', ['rispondi' => ['x']]))->assertOk();
        $this->get(route('protocollo.index', ['rispondi' => 'boh']))->assertOk()->assertDontSee('value="Regione X"', false);
    }

    public function test_progetto_solo_della_stessa_associazione_e_solo_a_chi_legge_la_posta(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Bosco']);
        $altrui = Progetto::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->invia(['progetto_id' => $altrui->id])->assertSessionHasErrors('progetto_id');

        $this->registra(['progetto_id' => $progetto->id, 'oggetto' => 'Osservazioni sul bosco']);
        $this->registra(['oggetto' => 'Altra posta']);
        $this->get(route('protocollo.index', ['progetto' => $progetto->id]))->assertSee('Osservazioni sul bosco')->assertDontSee('Altra posta');
        $this->get(route('progetti.show', $progetto))->assertOk()->assertSee('Osservazioni sul bosco');

        foreach (['progetti.view', 'verbali.view', 'protocollo.view'] as $permesso) {
            Permission::findOrCreate($permesso, 'web');
        }
        $solo = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $solo->syncRoles([]);
        $solo->syncPermissions(['progetti.view', 'verbali.view']);
        $this->actingAs($solo);
        $this->get(route('progetti.show', $progetto))->assertOk()->assertDontSee('Osservazioni sul bosco');
        $this->assertSame([], $this->scadenze($solo));
        $this->post(route('protocollo.leggi-email'), ['documento' => $this->eml('Subject: x')])->assertForbidden();
    }

    public function test_la_pec_compila_il_modulo_senza_prendere_un_numero(): void
    {
        $busta = LetturaEmailTest::busta(LetturaEmailTest::daticert());

        $risposta = $this->postJson(route('protocollo.leggi-email'), ['documento' => $this->eml($busta)])->assertOk()
            ->assertJsonPath('campi.corrispondente', 'ambiente@pec.comune.example.it')->assertJsonPath('campi.verso', 'entrata')->assertJsonCount(1, 'avvisi');
        $this->assertArrayNotHasKey('ricevuta', $risposta->json('campi'));
        $this->assertSame(0, RegistrazioneProtocollo::query()->count());

        // Il file si allega quando si assegna il numero
        $registrazione = $this->registra($risposta->json('campi') + ['documento' => $this->eml($busta)]);
        $allegato = $registrazione->getMedia('allegati')->sole();
        $this->assertSame(['busta.eml', $busta], [AllegatiController::nomeAllegato($allegato), stream_get_contents($allegato->stream())]);
        $this->assertStringEndsWith('.eml', $allegato->file_name);
        $this->get(route('allegati.download', ['protocollo', $registrazione, $allegato->id]))->assertOk()->assertDownload('busta.eml');

        // Lo stesso messaggio non prende due numeri, finché il primo vale
        $this->postJson(route('protocollo.leggi-email'), ['documento' => $this->eml($busta)])->assertJsonPath('avvisi.1', 'Questo messaggio è già registrato con il numero 0001/2026.');
        $this->invia(['identificativo_messaggio' => ' <'.$registrazione->identificativo_messaggio.'> '])->assertSessionHasErrors('identificativo_messaggio');
        $this->post(route('protocollo.annulla', $registrazione), ['motivo_annullo' => 'x']);
        $this->invia(['identificativo_messaggio' => $registrazione->identificativo_messaggio])->assertSessionHasNoErrors();
    }

    public function test_ricevute_e_file_che_non_sono_email(): void
    {
        $this->postJson(route('protocollo.leggi-email'), ['documento' => $this->eml(LetturaEmailTest::busta(LetturaEmailTest::daticert('accettazione')))])
            ->assertOk()->assertJsonPath('campi.verso', 'uscita')->assertJsonCount(2, 'avvisi');
        $this->postJson(route('protocollo.leggi-email'), ['documento' => $this->eml('%PDF-1.7', 'x.pdf')])->assertStatus(422)->assertJsonValidationErrors('documento');
        $this->postJson(route('protocollo.leggi-email'), [])->assertStatus(422);
        $this->invia(['documento' => UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload')])->assertSessionHasErrors('documento');
        $this->assertSame(0, RegistrazioneProtocollo::query()->count());
    }

    public function test_numeri_e_identificativi_scritti_in_modi_diversi(): void
    {
        $this->assertSame(['anno' => 2026, 'numero' => 12], RegistrazioneProtocollo::daNumero(' 0012 / 2026 '));
        foreach (['', '12', '12/26', '12/2026/3', 'a/2026', '-1/2026'] as $testo) {
            $this->assertNull(RegistrazioneProtocollo::daNumero($testo), $testo);
        }
        $this->assertSame('a@b', RegistrazioneProtocollo::identificativo(" <a@\r\n b> "));
        $this->assertNull(RegistrazioneProtocollo::identificativo(' <> '));
        $this->assertNull(RegistrazioneProtocollo::conIdentificativo(null));
    }
}
