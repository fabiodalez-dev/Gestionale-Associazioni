<?php

namespace Tests\Feature\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\Cessazione;
use App\Models\PrestitoAttrezzatura;
use App\Models\Progetto;
use App\Models\RegolaConservazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\ViaggioMezzo;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Mezzi: targa, chilometri, fogli di viaggio e dati di chi guida. */
class MezziTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Attrezzatura $furgone;

    private Socio $anna;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        // In Italia sono le 10
        Carbon::setTestNow('2027-03-10 09:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->furgone = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Furgone', 'quantita' => 1, 'mezzo' => true, 'targa' => 'AB123CD', 'chilometri' => 50000]);
        $this->anna = $this->socio('Anna');
        $this->come($this->utente('admin_associazione'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function utente(string $ruolo, array $altro = []): Utente
    {
        $fabbrica = $ruolo === 'admin_associazione' ? Utente::factory()->adminAssociazione() : Utente::factory();
        $utente = $fabbrica->create($altro + ['associazione_id' => $this->associazione->id, 'ruolo' => $ruolo === 'admin_associazione' ? $ruolo : 'operatore']);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    /** @param  array<string, mixed>  $altro */
    private function socio(string $nome, array $altro = []): Socio
    {
        return Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Quagliotti', 'stato' => 'Attivo']);
    }

    /** @param  array<string, mixed>  $altro */
    private function parte(array $altro = []): TestResponse
    {
        return $this->post(route('mezzi.parte', $this->furgone), $altro + ['socio_id' => $this->anna->id, 'motivo' => 'Consegna pacchi', 'partito_il' => '2027-03-10T08:00', 'km_partenza' => 50000]);
    }

    private function rientra(int $km, string $quando = '2027-03-10T09:30'): TestResponse
    {
        return $this->put(route('mezzi.rientra', ViaggioMezzo::query()->whereNull('rientrato_il')->sole()), ['km_rientro' => $km, 'rientrato_il' => $quando]);
    }

    /** @param  array<string, mixed>  $altro */
    private function viaggio(array $altro = []): ViaggioMezzo
    {
        return $this->furgone->viaggi()->create($altro + ['associazione_id' => $this->associazione->id, 'socio_id' => $this->anna->id, 'motivo' => 'Consegna pacchi', 'partito_il' => '2027-03-01 08:00', 'km_partenza' => 49000, 'rientrato_il' => '2027-03-01 10:00', 'km_rientro' => 49100]);
    }

    public function test_un_bene_diventa_un_mezzo_e_fa_un_viaggio(): void
    {
        $bene = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Pulmino', 'quantita' => 1]);
        $this->get(route('mezzi.show', $bene))->assertNotFound();
        $this->put(route('mezzi.update', $bene), ['mezzo' => '1', 'targa' => 'ef 456 gh', 'chilometri' => 1200])->assertRedirect(route('attrezzature.show', $bene))->assertSessionHasNoErrors();
        $this->assertSame([true, 'EF456GH', 1200], [$bene->refresh()->mezzo, $bene->targa, $bene->chilometri]);
        $this->get(route('attrezzature.show', $bene))->assertOk()->assertSee('EF456GH')->assertSee(route('mezzi.show', $bene));

        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Spesa solidale', 'stato' => Progetto::STATO_ATTIVO]);
        $this->get(route('mezzi.show', $this->furgone))->assertOk()->assertSee('Quagliotti Anna')->assertSee('Spesa solidale')->assertSee('value="50000"', false);
        $this->parte(['progetto_id' => $progetto->id, 'km_partenza' => 50010])->assertRedirect(route('mezzi.show', $this->furgone))->assertSessionHasNoErrors();
        $this->assertSame(50010, $this->furgone->refresh()->chilometri);
        $this->get(route('mezzi.index'))->assertOk()->assertSee('In viaggio')->assertSee('10/03/2027 08:00')->assertSee('EF456GH')->assertSee('Libero');
        $this->get(route('mezzi.show', $this->furgone))->assertOk()->assertSee('Registra il rientro')->assertDontSee('Registra la partenza');

        $this->rientra(50085)->assertRedirect(route('mezzi.show', $this->furgone))->assertSessionHasNoErrors();
        $this->assertSame(50085, $this->furgone->refresh()->chilometri);
        $this->get(route('mezzi.show', $this->furgone))->assertSee('75 km')->assertSee('Spesa solidale')->assertSee('Registra la partenza');

        // Chi non è socio si scrive a mano
        $this->parte(['socio_id' => '', 'autista' => 'Bruno Esterno', 'partito_il' => '2027-03-10T09:45', 'km_partenza' => 50085])->assertSessionHasNoErrors();
        $this->get(route('mezzi.index'))->assertSee('Bruno Esterno');
    }

    public function test_i_chilometri_non_tornano_indietro(): void
    {
        $this->parte(['km_partenza' => 49999])->assertSessionHasErrors('km_partenza');
        $this->parte()->assertSessionHasNoErrors();
        $this->rientra(49999)->assertSessionHasErrors('km_rientro');
        $this->rientra(50020)->assertSessionHasNoErrors();
        $this->parte(['partito_il' => '2027-03-10T09:40', 'km_partenza' => 50019])->assertSessionHasErrors('km_partenza');
        $this->put(route('mezzi.update', $this->furgone), ['mezzo' => '1', 'chilometri' => 50019])->assertSessionHasErrors('chilometri');
        // Vuoto: restano quelli che ci sono
        $this->put(route('mezzi.update', $this->furgone), ['mezzo' => '1', 'targa' => 'AB123CD', 'chilometri' => ''])->assertSessionHasNoErrors();
        $this->assertSame(50020, $this->furgone->refresh()->chilometri);

        // Un errore si corregge eliminando l'ultimo viaggio, e solo quello
        $this->parte(['partito_il' => '2027-03-10T09:40', 'km_partenza' => 50020])->assertSessionHasNoErrors();
        $this->rientra(500400, '2027-03-10T09:50')->assertSessionHasNoErrors();
        [$ultimo, $primo] = $this->furgone->viaggi()->get()->all();
        $this->delete(route('mezzi.viaggi.destroy', $primo))->assertSessionHasErrors('viaggio');
        $this->delete(route('mezzi.viaggi.destroy', $ultimo))->assertSessionHasNoErrors();
        $this->assertSame(50020, $this->furgone->refresh()->chilometri);
        $this->assertSame([$primo->id], ViaggioMezzo::query()->pluck('id')->all());
    }

    public function test_annullando_una_partenza_sbagliata_tornano_i_chilometri_di_prima(): void
    {
        $this->parte(['km_partenza' => 500000])->assertSessionHasNoErrors();
        $this->delete(route('mezzi.viaggi.destroy', ViaggioMezzo::query()->sole()))->assertSessionHasNoErrors();
        $this->assertSame(50000, $this->furgone->refresh()->chilometri);
        $this->parte(['km_partenza' => 50000])->assertSessionHasNoErrors();
    }

    public function test_un_mezzo_e_in_prestito_o_in_viaggio(): void
    {
        $presta = fn (): TestResponse => $this->post(route('prestiti.store'), ['attrezzatura_id' => $this->furgone->id, 'socio_id' => $this->anna->id, 'quantita' => 1, 'dal' => '2027-03-10', 'restituzione_prevista' => '2027-03-12']);

        // Un prestito che comincia più avanti non ferma il mezzo oggi
        $presta()->assertSessionHasNoErrors();
        PrestitoAttrezzatura::query()->sole()->update(['dal' => '2027-03-11']);
        $this->get(route('mezzi.index'))->assertSee('Libero')->assertDontSee('In prestito');
        $this->get(route('mezzi.show', $this->furgone))->assertSee('Registra la partenza');
        $this->parte()->assertSessionHasNoErrors();
        $this->delete(route('mezzi.viaggi.destroy', ViaggioMezzo::query()->sole()))->assertSessionHasNoErrors();

        PrestitoAttrezzatura::query()->sole()->update(['dal' => '2027-03-10']);
        $this->get(route('mezzi.index'))->assertSee('In prestito')->assertDontSee('Libero');
        $this->get(route('mezzi.show', $this->furgone))->assertSee('Il mezzo è in prestito')->assertDontSee('Registra la partenza');
        $this->parte()->assertSessionHasErrors('partito_il');

        PrestitoAttrezzatura::query()->sole()->update(['restituito_at' => now()]);
        $this->parte()->assertSessionHasNoErrors();
        $this->assertSame(0, $this->furgone->refresh()->quantitaDisponibile());
        $this->get(route('prestiti.index'))->assertOk()->assertSee('Furgone (in viaggio)');
        $this->assertTrue((bool) $this->get(route('attrezzature.index'))->assertOk()->viewData('attrezzature')->firstWhere('nome', 'Furgone')->in_viaggio);
        $presta()->assertSessionHasErrors('quantita');
        $this->rientra(50010)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->furgone->refresh()->quantitaDisponibile());
    }

    public function test_la_targa_scritta_sulla_scheda_sbagliata_torna_libera(): void
    {
        $altro = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Pulmino', 'quantita' => 1]);
        $this->put(route('mezzi.update', $this->furgone), ['mezzo' => '0', 'targa' => 'AB123CD'])->assertSessionHasNoErrors();
        $this->put(route('mezzi.update', $altro), ['mezzo' => '1', 'targa' => 'AB123CD'])->assertSessionHasNoErrors();
        $this->assertSame([null, 'AB123CD'], [$this->furgone->refresh()->targa, $altro->refresh()->targa]);
    }

    public function test_l_ora_proposta_non_ha_un_limite_fermo_al_caricamento(): void
    {
        $this->parte()->assertSessionHasNoErrors();
        $html = (string) $this->get(route('mezzi.show', $this->furgone))->assertOk()->assertSee('data-adesso', false)->getContent();
        $this->assertSame(1, preg_match('/<input[^>]*name="rientrato_il"[^>]*>/', $html, $campo));
        $this->assertStringNotContainsString('max=', $campo[0]);
        $this->assertStringContainsString('value="2027-03-10T10:00"', $campo[0]);
    }

    public function test_un_viaggio_aperto_per_volta(): void
    {
        $this->parte()->assertSessionHasNoErrors();
        $this->parte()->assertSessionHasErrors('partito_il');
        $this->assertSame(1, ViaggioMezzo::query()->count());
        // Finché è in viaggio resta un mezzo
        $this->put(route('mezzi.update', $this->furgone), ['mezzo' => '0'])->assertSessionHasErrors('mezzo');

        $viaggio = ViaggioMezzo::query()->sole();
        $this->rientra(50010, '2027-03-10T07:59')->assertSessionHasErrors('rientrato_il');
        $this->rientra(50010, '2027-03-10T10:01')->assertSessionHasErrors('rientrato_il');
        $this->rientra(50010, '2027-03-10T10:00')->assertSessionHasNoErrors();
        // Doppio invio del rientro: vale il primo
        $this->put(route('mezzi.rientra', $viaggio), ['km_rientro' => 50099, 'rientrato_il' => '2027-03-10T10:00'])->assertSessionHasErrors('rientrato_il');
        $this->assertSame([50010, 50010], [$viaggio->refresh()->km_rientro, $this->furgone->refresh()->chilometri]);
        // Non si parte prima dell'ultimo rientro
        $this->parte(['partito_il' => '2027-03-10T09:59', 'km_partenza' => 50010])->assertSessionHasErrors('partito_il');
    }

    public function test_un_mezzo_fermo_non_parte_ma_rientra(): void
    {
        $this->parte()->assertSessionHasNoErrors();
        $this->furgone->update(['stato' => Attrezzatura::STATO_FUORI_USO]);
        $this->get(route('mezzi.show', $this->furgone))->assertSee('Il mezzo è fermo')->assertSee('Registra il rientro');
        $this->rientra(50030)->assertSessionHasNoErrors();
        $this->get(route('mezzi.show', $this->furgone))->assertDontSee('Registra la partenza');
        $this->parte(['partito_il' => '2027-03-10T09:40', 'km_partenza' => 50030])->assertSessionHasErrors('partito_il');
        $this->assertSame(1, ViaggioMezzo::query()->count());
    }

    public function test_dati_sbagliati_si_rifiutano(): void
    {
        $this->parte(['socio_id' => ''])->assertSessionHasErrors('autista');
        $this->parte(['motivo' => '', 'km_partenza' => 'molti', 'partito_il' => '2027-03-10T10:01'])->assertSessionHasErrors(['motivo', 'km_partenza', 'partito_il']);
        $this->parte(['socio_id' => $this->socio('Carla', ['stato' => 'Radiato'])->id])->assertSessionHasErrors('socio_id');
        $altra = Associazione::factory()->create();
        $this->parte(['socio_id' => Socio::factory()->create(['associazione_id' => $altra->id])->id])->assertSessionHasErrors('socio_id');
        $this->parte(['progetto_id' => Progetto::factory()->create(['associazione_id' => $altra->id])->id])->assertSessionHasErrors('progetto_id');

        $casse = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Casse', 'quantita' => 4]);
        $this->put(route('mezzi.update', $casse), ['mezzo' => '1'])->assertSessionHasErrors('mezzo');
        $this->put(route('mezzi.update', $casse), ['mezzo' => '1', 'targa' => 'ab 123 cd'])->assertSessionHasErrors('targa');
        $this->post(route('mezzi.parte', $casse), ['socio_id' => $this->anna->id, 'motivo' => 'Prova', 'partito_il' => '2027-03-10T08:00', 'km_partenza' => 1])->assertSessionHasErrors('partito_il');
        $this->put(route('attrezzature.update', $this->furgone), ['nome' => 'Furgone', 'quantita' => 2, 'stato' => Attrezzatura::STATO_BUONO])->assertSessionHasErrors('quantita');
        $this->assertSame(0, ViaggioMezzo::query()->count());

        // Con i fogli di viaggio il bene non si elimina
        $this->viaggio();
        $this->delete(route('attrezzature.destroy', $this->furgone))->assertSessionHas('error');
        $this->assertNotNull($this->furgone->fresh());
    }

    public function test_permessi_sedi_e_altre_associazioni(): void
    {
        $viaggio = $this->viaggio(['rientrato_il' => null, 'km_rientro' => null]);

        $this->come($this->utente('volontario'));
        $this->get(route('mezzi.show', $this->furgone))->assertOk()->assertDontSee('Registra il rientro')->assertDontSee('Annulla la partenza');
        $this->parte()->assertForbidden();
        $this->put(route('mezzi.rientra', $viaggio), ['km_rientro' => 50001, 'rientrato_il' => '2027-03-10T09:00'])->assertForbidden();
        $this->delete(route('mezzi.viaggi.destroy', $viaggio))->assertForbidden();
        $this->put(route('mezzi.update', $this->furgone), ['mezzo' => '0'])->assertForbidden();
        $this->come($this->utente('addetto_servizi'));
        $this->get(route('mezzi.index'))->assertForbidden();

        // Chi vede una sede sola non legge il nome dei soci delle altre
        $nord = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $this->anna->forceFill(['sede_id' => $sud->id])->save();
        $responsabile = $this->utente('responsabile_sede', ['limitato_sedi' => true]);
        $responsabile->sedi()->attach($nord->id);
        $this->come($responsabile);
        $this->get(route('mezzi.show', $this->furgone))->assertOk()->assertSee('Socio di un\'altra sede')->assertDontSee('Quagliotti');
        $this->put(route('mezzi.rientra', $viaggio), ['km_rientro' => 50001, 'rientrato_il' => '2027-03-10T09:00'])->assertSessionHasNoErrors();
        $this->parte(['partito_il' => '2027-03-10T09:30', 'km_partenza' => 50001])->assertSessionHasErrors('socio_id');

        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->syncRoles(['admin_associazione']);
        $this->come($estraneo);
        $this->get(route('mezzi.index'))->assertOk()->assertDontSee('Furgone');
        $this->get(route('mezzi.show', $this->furgone))->assertNotFound();
        $this->parte()->assertNotFound();
        $this->put(route('mezzi.update', $this->furgone), ['mezzo' => '0'])->assertNotFound();
        $this->put(route('mezzi.rientra', $viaggio), ['km_rientro' => 50002, 'rientrato_il' => '2027-03-10T09:00'])->assertNotFound();
        $this->delete(route('mezzi.viaggi.destroy', $viaggio))->assertNotFound();
    }

    public function test_chi_guida_esce_nei_suoi_dati_e_segue_l_unione_delle_schede(): void
    {
        $doppia = $this->socio('Anna Maria');
        $this->viaggio(['socio_id' => $doppia->id]);
        $this->viaggio(['socio_id' => null, 'autista' => 'Bruno Esterno', 'partito_il' => '2027-03-02 08:00', 'rientrato_il' => '2027-03-02 09:00']);
        $this->assertSame([], app(DatiPersonali::class)->socio($this->anna)['viaggi_con_i_mezzi']);

        app(MergeSociService::class)->merge($this->anna, $doppia);

        $this->assertSame([[
            'mezzo' => 'Furgone', 'targa' => 'AB123CD', 'motivo' => 'Consegna pacchi', 'progetto' => null,
            'partito_il' => '2027-03-01 08:00', 'km_partenza' => 49000, 'rientrato_il' => '2027-03-01 10:00', 'km_rientro' => 49100,
        ]], app(DatiPersonali::class)->socio($this->anna->refresh())['viaggi_con_i_mezzi']);
    }

    public function test_dopo_il_tempo_scelto_resta_il_viaggio_senza_chi_guidava(): void
    {
        $vecchio = $this->viaggio(['partito_il' => '2025-03-09 08:00', 'rientrato_il' => '2025-03-09 10:00']);
        $esterno = $this->viaggio(['socio_id' => null, 'autista' => 'Bruno Esterno', 'partito_il' => '2025-01-02 08:00', 'rientrato_il' => '2025-01-02 09:00']);
        $giusto = $this->viaggio(['partito_il' => '2025-03-10 08:00', 'rientrato_il' => '2025-03-10 10:00']);
        $aperto = $this->viaggio(['partito_il' => '2025-01-01 08:00', 'rientrato_il' => null, 'km_rientro' => null]);
        $servizio = app(Conservazione::class);
        $this->assertSame([], $servizio->anteprima($this->associazione->id));

        RegolaConservazione::query()->create(['categoria' => 'fogli_viaggio', 'mesi' => 24]);
        $this->get(route('privacy-registri.conservazione'))->assertOk()->assertSee('Fogli di viaggio dei mezzi: 2')->assertSee('Bruno Esterno, Furgone, viaggio del 02/01/2025');
        $this->post(route('privacy-registri.conservazione.applica'), ['conferma' => '1', 'impronta' => $servizio->impronta($servizio->anteprima($this->associazione->id))])->assertSessionHasNoErrors();

        foreach ([$vecchio, $esterno] as $viaggio) {
            $this->assertSame([null, null, null, 49100], array_values($viaggio->refresh()->only(['socio_id', 'autista', 'motivo', 'km_rientro'])));
        }
        $this->assertSame([$this->anna->id, $this->anna->id], [$giusto->refresh()->socio_id, $aperto->refresh()->socio_id]);
        $this->assertSame(0, $servizio->anteprima($this->associazione->id)['fogli_viaggio']['totale']);
        // Il nome non resta nemmeno nel registro delle modifiche
        $this->assertStringNotContainsString('Bruno Esterno', (string) DB::table('activity_log')->pluck('attribute_changes')->implode(' '));
        $this->get(route('mezzi.show', $this->furgone))->assertOk()->assertSee('Nome non più disponibile');
    }

    public function test_un_socio_cessato_e_ridotto_non_resta_nei_fogli(): void
    {
        $viaggio = $this->viaggio();
        $this->anna->update(['stato' => 'Radiato']);
        $this->anna->forceFill(['cessazione_da_registrare' => false])->save();
        Cessazione::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->anna->id, 'tipo' => 'dimissioni', 'data' => '2024-01-01']);
        RegolaConservazione::query()->create(['categoria' => 'soci_cessati', 'mesi' => 24]);
        $servizio = app(Conservazione::class);
        $this->assertSame(['soci_cessati' => 1], $servizio->applica($this->associazione->id, $servizio->anteprima($this->associazione->id)));
        $this->assertSame([null, 'Consegna pacchi'], [$viaggio->refresh()->socio_id, $viaggio->motivo]);

        // Lo stesso se la scheda si elimina per sempre
        $altro = $this->socio('Dario');
        $suo = $this->viaggio(['socio_id' => $altro->id]);
        $altro->delete();
        $this->assertSame($altro->nome_completo, $suo->refresh()->nomeAutista());
        $altro->forceDelete();
        $this->assertSame('Nome non più disponibile', $suo->refresh()->nomeAutista());
    }
}
