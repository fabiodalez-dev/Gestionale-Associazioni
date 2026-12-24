<?php

namespace Tests\Feature\Adempimenti;

use App\Models\Associazione;
use App\Models\PolizzaVolontari;
use App\Models\RegistrazioneProtocollo;
use App\Models\Sinistro;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Privacy\DatiPersonali;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Registro degli infortuni: termine, cifratura, permesso, protocollo, conservazione. */
class InfortuniTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private PolizzaVolontari $polizza;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2027-03-10 09:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->polizza = PolizzaVolontari::query()->create(['associazione_id' => $this->associazione->id, 'compagnia' => 'Assicura', 'numero' => 'P1', 'dal' => '2027-01-01', 'al' => '2027-12-31', 'giorni_denuncia' => 3]);
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Anna', 'cognome' => 'Rossi', 'data_nascita' => '1990-05-05']);
        $this->come('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function come(string $ruolo, ?Associazione $associazione = null): Utente
    {
        $associazione ??= $this->associazione;
        $admin = $ruolo === 'admin_associazione';
        $utente = ($admin ? Utente::factory()->adminAssociazione() : Utente::factory())->create(['associazione_id' => $associazione->id] + ($admin ? [] : ['ruolo' => 'operatore']));
        $utente->syncRoles([$ruolo]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $associazione->id]);

        return $utente;
    }

    /**
     * @param  array<string, mixed>  $altro
     * @return array<string, mixed>
     */
    private function dati(array $altro = []): array
    {
        return $altro + ['accaduto_il' => '2027-03-09T18:30', 'numero_socio' => $this->socio->numero_socio, 'ruolo' => 'volontario', 'luogo' => 'Cucina della sagra', 'descrizione' => 'Scottatura alla mano', 'testimoni' => 'Luca Verdi', 'polizza_id' => $this->polizza->id];
    }

    private function registra(array $altro = []): Sinistro
    {
        $this->post(route('infortuni.store'), $this->dati($altro))->assertSessionHasNoErrors();

        return Sinistro::query()->latest('created_at')->orderByDesc('id')->firstOrFail();
    }

    public function test_il_termine_si_calcola_dalla_polizza_e_va_nello_scadenzario(): void
    {
        $sinistro = $this->registra();
        $this->assertSame('2027-03-12', $sinistro->denuncia_entro->toDateString());
        $this->assertSame(['Anna Rossi', '1990-05-05'], [$sinistro->dati['persona'], $sinistro->dati['nato_il']]);
        $this->get(route('scadenzario.index', ['tipo' => 'infortunio']))->assertOk()->assertSee('Fatto del 09/03/2027')->assertDontSee('Anna Rossi');

        // Corretto il giorno del fatto, il termine segue; scritto a mano, resta
        $this->put(route('infortuni.update', $sinistro), $this->dati(['accaduto_il' => '2027-03-08T10:00', 'denuncia_entro' => '2027-03-12']))->assertSessionHasNoErrors();
        $this->assertSame('2027-03-11', $sinistro->fresh()->denuncia_entro->toDateString());
        $this->put(route('infortuni.update', $sinistro), $this->dati(['accaduto_il' => '2027-03-08T10:00', 'denuncia_entro' => '2027-03-20', 'denunciato_il' => '2027-03-10']))->assertSessionHasNoErrors();
        $this->assertSame('2027-03-20', $sinistro->fresh()->denuncia_entro->toDateString());
        $this->get(route('scadenzario.index', ['tipo' => 'infortunio']))->assertDontSee('Fatto del');

        $this->post(route('infortuni.store'), $this->dati(['accaduto_il' => '2027-03-11T10:00']))->assertSessionHasErrors('accaduto_il');
        $this->post(route('infortuni.store'), $this->dati(['denunciato_il' => '2027-03-01']))->assertSessionHasErrors('denunciato_il');
        $this->post(route('infortuni.store'), $this->dati(['numero_socio' => 'inesistente']))->assertSessionHasErrors('numero_socio');
        $this->put(route('registro-volontari.polizze.update', $this->polizza), ['giorni_denuncia' => 5])->assertSessionHasNoErrors();
        $this->assertSame(5, $this->polizza->fresh()->giorni_denuncia);
    }

    public function test_un_termine_scritto_a_mano_e_il_socio_giusto_restano_dopo_le_correzioni(): void
    {
        $sinistro = $this->registra(['denuncia_entro' => '2027-03-25', 'recapito' => '3331112222']);
        $pagina = ['denuncia_entro' => '2027-03-25', 'persona' => 'Anna Rossi', 'nato_il' => '1990-05-05', 'recapito' => '3331112222'];
        $this->put(route('infortuni.update', $sinistro), $this->dati(['accaduto_il' => '2027-03-08T10:00'] + $pagina))->assertSessionHasNoErrors();
        $this->assertSame('2027-03-25', $sinistro->refresh()->denuncia_entro->toDateString());

        // Numero socio sbagliato: con quello giusto cambiano anche i dati presi dall'anagrafica
        $bea = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Bea', 'cognome' => 'Neri', 'data_nascita' => '1985-01-02', 'telefono' => '3339998888']);
        $this->put(route('infortuni.update', $sinistro), $this->dati(['numero_socio' => $bea->numero_socio] + $pagina))->assertSessionHasNoErrors();
        $dati = $sinistro->refresh()->dati;
        $this->assertSame([$bea->id, 'Bea Neri', '1985-01-02', '3339998888'], [$sinistro->socio_id, $dati['persona'], $dati['nato_il'], $dati['recapito']]);

        // Nel cestino resta collegato
        $bea->delete();
        $this->get(route('infortuni.edit', $sinistro))->assertOk()->assertSee('value="'.$bea->numero_socio.'"', false);
        $this->put(route('infortuni.update', $sinistro), $this->dati(['numero_socio' => $bea->numero_socio, 'persona' => 'Bea Neri']))->assertSessionHasNoErrors();
        $this->assertSame($bea->id, $sinistro->refresh()->socio_id);

        // Senza una polizza con i giorni il termine calcolato cade, e si dice
        $altro = $this->registra();
        $this->put(route('infortuni.update', $altro), $this->dati(['polizza_id' => null, 'copertura' => 'Altra', 'denuncia_entro' => '2027-03-12']))
            ->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'Manca il termine'));
        $this->assertNull($altro->refresh()->denuncia_entro);
    }

    public function test_i_dati_sono_cifrati_e_fuori_dal_registro_delle_modifiche(): void
    {
        $sinistro = $this->registra();
        $this->assertStringNotContainsString('Scottatura', (string) DB::table('sinistri')->value('dati'));
        $this->get(route('infortuni.edit', $sinistro))->assertOk()->assertSee('Scottatura alla mano');
        $this->get(route('infortuni.edit', $sinistro))->assertOk();
        $this->get(route('infortuni.index'))->assertOk()->assertSee('Anna Rossi');
        $this->assertSame(1, Activity::query()->where('event', 'consultato')->where('subject_id', $sinistro->id)->count());
        $registro = (string) json_encode(Activity::query()->get()->map->getAttributes());
        $this->assertStringNotContainsString('Scottatura', $registro);
        $this->assertStringNotContainsString('Cucina', $registro);

        // La persona ha diritto ai suoi dati, non al nome dei testimoni
        $dati = (string) json_encode(app(DatiPersonali::class)->socio($this->socio));
        $this->assertStringContainsString('Scottatura', $dati);
        $this->assertStringNotContainsString('Luca Verdi', $dati);
        // Chi non ha il permesso, o l'esportazione fatta dal socio, riceve solo l'avviso
        $this->come('operatore');
        $dati = (string) json_encode(app(DatiPersonali::class)->socio($this->socio));
        $this->assertStringNotContainsString('Scottatura', $dati);
        $this->assertStringContainsString('scheda riservata su un infortunio', $dati);
    }

    public function test_solo_chi_ha_il_permesso_vede_il_registro(): void
    {
        Storage::fake('media_private');
        $sinistro = $this->registra();
        $this->post(route('allegati.store', ['sinistri', $sinistro->id]), ['file' => UploadedFile::fake()->create('referto.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        foreach (['operatore', 'presidente'] as $ruolo) {
            $utente = $this->come($ruolo);
            $this->get(route('infortuni.index'))->assertForbidden();
            $this->get(route('infortuni.edit', $sinistro))->assertForbidden();
            $this->get(route('infortuni.denuncia', $sinistro))->assertForbidden();
            $this->get(route('allegati.index', ['sinistri', $sinistro->id]))->assertForbidden();
            $this->get(route('scadenzario.index'))->assertDontSee('infortunio all');
        }
        $utente->givePermissionTo('sinistri.gestire');
        $this->get(route('infortuni.index'))->assertOk();
        $this->get(route('allegati.download', ['sinistri', $sinistro->id, $sinistro->getFirstMedia('allegati')->id]))->assertOk();
        $this->assertSame(1, Activity::query()->where('description', 'Allegato di un infortunio scaricato')->where('causer_id', $utente->id)->count());

        $this->come('admin_associazione', Associazione::factory()->create());
        $this->get(route('infortuni.index'))->assertOk()->assertDontSee('Anna Rossi');
        $this->get(route('infortuni.edit', $sinistro))->assertNotFound();
        $this->post(route('infortuni.store'), $this->dati(['numero_socio' => null, 'persona' => 'Altri']))->assertSessionHasErrors('polizza_id');
    }

    public function test_chi_non_vede_i_soci_non_li_cerca_per_numero(): void
    {
        $sinistro = $this->registra();
        Role::findOrCreate('solo_infortuni', 'web')->syncPermissions(['sinistri.gestire']);
        $this->come('solo_infortuni');
        $altro = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        foreach ([route('infortuni.store') => 'post', route('infortuni.update', $sinistro) => 'put'] as $url => $metodo) {
            $this->{$metodo}($url, $this->dati(['numero_socio' => $altro->numero_socio]))->assertSessionHasErrors(['numero_socio' => 'Per collegare un socio serve il permesso di vedere i soci. Puoi scrivere nome e dati a mano.']);
        }
        $this->get(route('infortuni.edit', $sinistro))->assertOk()->assertSee('serve il permesso di vedere i soci');
        // Salva la scheda senza perdere il socio già collegato
        $this->put(route('infortuni.update', $sinistro), $this->dati(['esito' => 'Guarito']))->assertSessionHasNoErrors();
        $this->assertSame([$this->socio->id, 'Anna Rossi', 'Guarito'], [$sinistro->fresh()->socio_id, $sinistro->fresh()->dati['persona'], $sinistro->fresh()->dati['esito']]);
        $this->come('admin_associazione');
        $this->put(route('infortuni.update', $sinistro), $this->dati(['numero_socio' => null, 'persona' => 'Un altro']))->assertSessionHasNoErrors();
        $this->assertNull($sinistro->fresh()->socio_id);
    }

    public function test_protocollo_e_pdf(): void
    {
        $sinistro = $this->registra();
        $this->post(route('infortuni.protocollo', $sinistro), ['mezzo' => 'pec'])->assertSessionHasNoErrors();
        $numero = RegistrazioneProtocollo::query()->sole();
        $this->assertSame(['Assicura', 'Denuncia di sinistro del 09/03/2027', 1], [$numero->corrispondente, $numero->oggetto, $numero->numero]);
        $this->assertSame('2027-03-10', $sinistro->fresh()->denunciato_il->toDateString());
        $this->post(route('infortuni.protocollo', $sinistro), ['mezzo' => 'pec'])->assertSessionHasErrors('mezzo');
        $this->get(route('infortuni.denuncia', $sinistro))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('infortuni.registro', ['anno' => 2027]))->assertOk()->assertHeader('content-type', 'application/pdf');

        $vista = view('adempimenti.pdf.infortunio', ['sinistro' => $sinistro->fresh(), 'associazione' => $this->associazione, 'logoImg' => ''])->render();
        $this->assertStringContainsString('Spettabile Assicura, polizza P1', $vista);
        $this->assertStringContainsString('0001/2027', $vista);

        // Annullato il numero, la denuncia ne prende un altro
        $this->post(route('protocollo.annulla', $numero), ['motivo_annullo' => 'Errore'])->assertSessionHasNoErrors();
        $this->assertNotNull($numero->refresh()->annullata_il);
        $this->post(route('infortuni.protocollo', $sinistro), ['mezzo' => 'pec'])->assertSessionHasNoErrors();
        $this->assertSame(2, $sinistro->fresh()->protocolloValido()?->numero);

        // La polizza di un infortunio non si elimina
        $this->delete(route('registro-volontari.polizze.destroy', $this->polizza))->assertSessionHas('error');
        $this->assertModelExists($this->polizza);
    }

    public function test_dopo_dieci_anni_dalla_chiusura_la_scheda_e_i_file_si_cancellano(): void
    {
        Storage::fake('media_private');
        $aperto = $this->registra();
        $vecchio = $this->registra(['chiuso_il' => '2027-03-10']);
        $this->post(route('allegati.store', ['sinistri', $vecchio->id]), ['file' => UploadedFile::fake()->create('referto.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        $file = $vecchio->getFirstMedia('allegati');

        Carbon::setTestNow('2037-03-10 09:00:00');
        $this->artisan('infortuni:cancella-vecchi')->assertSuccessful();
        $this->assertModelExists($vecchio);
        Carbon::setTestNow('2037-03-11 09:00:00');
        $this->artisan('infortuni:cancella-vecchi')->assertSuccessful();
        $this->assertModelMissing($vecchio);
        $this->assertModelMissing($file);
        $this->assertModelExists($aperto);

        // Eliminato il socio, il fatto resta
        $this->socio->forceDelete();
        $this->assertNull($aperto->fresh()->socio_id);
        $this->assertSame('Anna Rossi', $aperto->fresh()->dati['persona']);
    }
}
