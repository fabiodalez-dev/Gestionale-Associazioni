<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\IscrizioneDaConfermare;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\AllegatiIscrizione;
use Database\Seeders\RolesSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use JsonException;
use Mockery;
use RuntimeException;
use Tests\Concerns\AllegatiModuloAsd;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 5: correzioni dalla revisione CodeRabbit di #91 (moduli
 * pubblici con firma e certificato).
 */
class ModuliPubbliciRevisioneTest extends TestCase
{
    use AllegatiModuloAsd;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->seed(RolesSeeder::class);
        Storage::fake('local');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_nascita' => '1990-05-01']);
    }

    public function test_verificare_un_certificato_gia_scaduto_non_lo_dichiara_valido(): void
    {
        $socio = $this->socio();
        $scaduto = $this->certificato($socio, ['data_scadenza' => '2026-12-09', 'verificato_at' => null]);
        $valido = $this->certificato($socio, ['data_scadenza' => '2027-12-01', 'verificato_at' => null]);

        $this->actingAs($this->admin)->post(route('certificati-medici.verifica', $scaduto))
            ->assertRedirect()
            ->assertSessionHas('warning', 'Certificato verificato, ma è scaduto il 09/12/2026: al check-in non vale.')
            ->assertSessionMissing('success');
        $this->assertNotNull($scaduto->fresh()->verificato_at, 'La verifica documentale resta registrata');

        // Scade oggi: vale ancora per oggi
        $oggi = $this->certificato($socio, ['data_scadenza' => '2026-12-10', 'verificato_at' => null]);
        $this->actingAs($this->admin)->post(route('certificati-medici.verifica', $oggi))
            ->assertSessionHas('success', 'Certificato verificato: ora vale per il controllo al check-in.');

        $this->actingAs($this->admin)->post(route('certificati-medici.verifica', $valido))
            ->assertSessionHas('success', 'Certificato verificato: ora vale per il controllo al check-in.');
    }

    public function test_il_nuovo_certificato_non_corrente_si_verifica_dalla_scheda_documenti(): void
    {
        $socio = $this->socio();
        // Rinnovo anticipato: il verificato precedente resta il corrente
        $this->certificato($socio, ['data_scadenza' => '2027-03-01']);
        $nuovo = $this->certificato($socio, ['data_scadenza' => '2027-12-01', 'verificato_at' => null]);
        $scaduto = $this->certificato($socio, ['data_scadenza' => '2026-01-01', 'verificato_at' => null]);

        $pagina = $this->actingAs($this->admin)->get(route('soci.show', [$socio, 'tab' => 'documenti']))->assertOk();
        $pagina->assertSee(route('certificati-medici.verifica', $nuovo), false)
            ->assertDontSee(route('certificati-medici.verifica', $scaduto), false);
        $this->assertSame(1, substr_count($pagina->getContent(), 'data-verifica-documento'));

        $this->actingAs($this->admin)->post(route('certificati-medici.verifica', $nuovo))->assertSessionHas('success');
        $this->assertNotNull($nuovo->fresh()->verificato_at);
        $this->actingAs($this->admin)->get(route('soci.show', [$socio, 'tab' => 'documenti']))
            ->assertDontSee('data-verifica-documento', false);

        // Chi non carica documenti non vede il pulsante; a modalità spenta nessuno
        $altro = $this->certificato($socio, ['data_scadenza' => '2027-11-01', 'verificato_at' => null]);
        $tesoriere = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $tesoriere->syncRoles(['tesoriere']);
        $this->actingAs($tesoriere)->get(route('soci.show', [$socio, 'tab' => 'documenti']))->assertOk()
            ->assertDontSee('data-verifica-documento', false);
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->actingAs($this->admin)->get(route('soci.show', [$socio, 'tab' => 'documenti']))->assertOk()
            ->assertDontSee(route('certificati-medici.verifica', $altro), false);
    }

    public function test_eliminata_l_associazione_si_svuota_il_parcheggio_solo_dopo_il_commit(): void
    {
        $disco = Storage::disk('local');
        $cartella = IscrizioneDaConfermare::CARTELLA_ALLEGATI.'/'.$this->associazione->id;
        $disco->put($cartella.'/abc/firma.png', 'png');
        $altra = Associazione::factory()->create();
        $disco->put(IscrizioneDaConfermare::CARTELLA_ALLEGATI.'/'.$altra->id.'/def/firma.png', 'png');

        // Rollback: i file restano
        try {
            DB::transaction(function (): void {
                $this->associazione->delete();
                throw new RuntimeException('annullata');
            });
        } catch (RuntimeException) {
        }
        $this->assertTrue($disco->exists($cartella.'/abc/firma.png'));
        $this->assertNotNull(Associazione::query()->find($this->associazione->id));

        // Il modello in memoria è segnato come eliminato: si rilegge
        DB::transaction(fn () => Associazione::query()->findOrFail($this->associazione->id)->delete());

        $this->assertFalse($disco->exists($cartella.'/abc/firma.png'));
        $this->assertTrue($disco->exists(IscrizioneDaConfermare::CARTELLA_ALLEGATI.'/'.$altra->id.'/def/firma.png'), 'Le altre associazioni non si toccano');
    }

    public function test_firma_non_scritta_sul_disco_interrompe_il_salvataggio(): void
    {
        $disco = Mockery::mock(Filesystem::class);
        $disco->shouldReceive('put')->andReturn(false);
        $disco->shouldReceive('deleteDirectory')->andReturn(true);
        Storage::set('local', $disco);

        $servizio = app(AllegatiIscrizione::class);
        $campi = ['firma_png' => $this->firmaPng(), 'firma_nome' => 'Giulia Neri', 'firma_in_qualita_di' => 'interessato'];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Firma non salvata.');
        $servizio->parcheggia($this->associazione, $servizio->cartellaTemporanea($this->associazione), $campi, ['nome' => 'Giulia'], '127.0.0.1', 'test');
    }

    public function test_dati_non_serializzabili_bloccano_l_impronta_invece_di_ometterli(): void
    {
        $servizio = app(AllegatiIscrizione::class);

        $this->assertNotSame(
            $servizio->impronta($this->associazione, ['nome' => 'Giulia']),
            $servizio->impronta($this->associazione, ['nome' => 'Giulio']),
        );

        $this->expectException(JsonException::class);
        $servizio->impronta($this->associazione, ['nome' => 'Giulia', 'custom_field' => ['x' => "\xFF"]]);
    }
}
