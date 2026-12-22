<?php

namespace Tests\Feature\Adempimenti;

use App\Models\Bando;
use App\Models\ContributoCinquePerMille;
use App\Models\Movimento;
use App\Models\PraticaRegistro;
use App\Models\RegistrazioneProtocollo;
use App\Models\TrattamentoDati;
use App\Models\ViolazioneDati;
use App\Models\VolontarioRegistro;
use App\Services\Economia\RendicontoCinquePerMille;
use App\Services\Privacy\DatiPersonali;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

class AdempimentiTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->travelTo('2026-12-22 10:00:00');
    }

    public function test_registro_volontari_e_polizze(): void
    {
        $socio = $this->creaSocio(['numero_socio' => 'S1', 'indirizzo' => 'Via Emilia 1', 'citta' => 'Bologna', 'codice_fiscale' => 'RSSMRA80A01H501U']);
        $this->post(route('registro-volontari.store'), ['sezione' => 'stabile', 'numero_socio' => 'S1', 'iniziato_il' => '2026-12-22'])->assertSessionHasNoErrors();
        // Chi non è socio: senza codice fiscale servono luogo e data di nascita
        $esterno = ['sezione' => 'occasionale', 'nome' => 'Ada', 'cognome' => 'Neri', 'residenza' => 'Via Roma 2, Modena', 'iniziato_il' => '2026-12-20'];
        $this->post(route('registro-volontari.store'), $esterno)->assertSessionHasErrors('codice_fiscale');
        $this->post(route('registro-volontari.store'), $esterno + ['nato_a' => 'Modena', 'nato_il' => '1990-05-05'])->assertSessionHasNoErrors();

        $this->assertSame([1, 2], VolontarioRegistro::query()->orderBy('numero')->pluck('numero')->all());
        $primo = VolontarioRegistro::query()->where('numero', 1)->firstOrFail();
        $this->assertSame([$socio->id, $socio->cognome], [$primo->socio_id, $primo->cognome]);
        $this->assertStringContainsString('Via Emilia 1', $primo->residenza);

        $this->get(route('registro-volontari.index'))->assertOk()->assertSee('Nessuna polizza valida oggi per: Non occasionali, Occasionali');
        $polizza = ['compagnia' => 'Assicura', 'numero' => '77', 'tipo' => 'collettiva', 'copertura' => 'stabile', 'dal' => '2026-01-01', 'al' => '2027-01-31'];
        $this->post(route('registro-volontari.polizze.store'), ['tipo' => 'numerica'] + $polizza)->assertSessionHasErrors('persone');
        $this->post(route('registro-volontari.polizze.store'), $polizza)->assertSessionHasNoErrors();
        $this->get(route('registro-volontari.index'))->assertSee('Nessuna polizza valida oggi per: Occasionali');
        $this->get(route('scadenzario.index', ['dal' => '2027-01-01', 'al' => '2027-02-28']))->assertSee('Scadenza della polizza dei volontari');

        $this->put(route('registro-volontari.update', $primo), ['cessato_il' => '2026-12-01'] + $primo->only('sezione', 'nome', 'cognome', 'codice_fiscale', 'residenza') + ['iniziato_il' => '2026-12-22'])->assertSessionHasErrors('cessato_il');
        $this->put(route('registro-volontari.update', $primo), ['cessato_il' => '2026-12-31'] + $primo->only('sezione', 'nome', 'cognome', 'codice_fiscale', 'residenza') + ['iniziato_il' => '2026-12-22'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Via Emilia', $this->get(route('registro-volontari.export'))->streamedContent());
        $this->get(route('registro-volontari.edit', $primo))->assertOk();
        $this->get(route('registro-volontari.pdf'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertCount(1, app(DatiPersonali::class)->socio($socio)['registro_volontari']);

        $this->actingAs($this->creaUtenteSenzaPermessi())->get(route('registro-volontari.index'))->assertForbidden();
    }

    public function test_protocollo_numera_per_anno_e_non_elimina(): void
    {
        $voce = ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-21', 'corrispondente' => 'Comune', 'oggetto' => 'Convocazione'];
        $this->post(route('protocollo.store'), $voce)->assertSessionHasNoErrors();
        $this->post(route('protocollo.store'), ['oggetto' => 'Risposta', 'verso' => 'uscita'] + $voce)->assertSessionHasNoErrors();
        $prima = RegistrazioneProtocollo::query()->where('numero', 1)->firstOrFail();
        $this->post(route('protocollo.annulla', $prima))->assertSessionHasErrors('motivo_annullo');
        $this->post(route('protocollo.annulla', $prima), ['motivo_annullo' => 'Doppione'])->assertSessionHasNoErrors();
        $this->travelTo('2027-01-02 10:00:00');
        $this->post(route('protocollo.store'), $voce)->assertSessionHasNoErrors();

        $this->assertSame(['0001/2026', '0002/2026', '0001/2027'], RegistrazioneProtocollo::query()->orderBy('anno')->orderBy('numero')->get()->map->numero_completo->all());
        $this->get(route('protocollo.index', ['anno' => 2026]))->assertOk()->assertSee('Annullata: Doppione');
        $this->get(route('protocollo.index', ['anno' => 2026, 'cerca' => 'Rispo']))->assertSee('0002/2026')->assertDontSee('0001/2026');
        $this->get(route('protocollo.pdf', ['anno' => 2026]))->assertOk();
        $this->get(route('allegati.index', ['protocollo', $prima]))->assertOk();
    }

    public function test_pratiche_con_termini_e_dati(): void
    {
        $this->post(route('pratiche.store'), ['tipo' => 'sport', 'evento_il' => '2026-12-31'])->assertSessionHasErrors('tipo');
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $termini = ['statuto' => '2027-01-14', 'bilancio' => '2027-06-13', 'numeri' => '2027-06-30', 'sport' => '2027-01-31', 'iscrizione' => null];
        foreach ($termini as $tipo => $entro) {
            $this->post(route('pratiche.store'), ['tipo' => $tipo, 'evento_il' => '2026-12-15'])->assertSessionHasNoErrors();
            $pratica = PraticaRegistro::query()->where('tipo', $tipo)->firstOrFail();
            $this->assertSame($entro, $pratica->entro()?->toDateString(), $tipo);
            $this->get(route('pratiche.show', $pratica))->assertOk()->assertSee($this->associazione->nome);
        }
        $this->get(route('pratiche.index'))->assertOk()->assertSee('14/01/2027');
        $this->get(route('scadenzario.index', ['dal' => '2027-01-01', 'al' => '2027-01-20']))->assertSee('RUNTS: Modifica dello statuto');

        $statuto = PraticaRegistro::query()->where('tipo', 'statuto')->firstOrFail();
        $this->put(route('pratiche.update', $statuto), ['documenti' => ['0'], 'inviata_il' => '2026-12-22', 'numero_pratica' => 'R1'])->assertSessionHasNoErrors();
        $this->assertSame([0], $statuto->fresh()->documenti);
        $this->get(route('scadenzario.index', ['dal' => '2027-01-01', 'al' => '2027-01-20']))->assertDontSee('RUNTS: Modifica dello statuto');
        $this->get(route('pratiche.export', $statuto))->assertNotFound();
        $this->get(route('pratiche.export', PraticaRegistro::query()->where('tipo', 'sport')->firstOrFail()))->assertOk();
        $this->delete(route('pratiche.destroy', $statuto))->assertSessionHasNoErrors();
    }

    public function test_registri_privacy(): void
    {
        $this->post(route('privacy-registri.tipici'))->assertSessionHasNoErrors();
        $this->post(route('privacy-registri.tipici'))->assertSessionHasNoErrors();
        $this->assertSame(count(TrattamentoDati::TIPICI), TrattamentoDati::query()->count());
        $trattamento = TrattamentoDati::query()->firstOrFail();
        $this->get(route('privacy-registri.edit', $trattamento))->assertOk();
        $this->put(route('privacy-registri.update', $trattamento), ['nome' => 'Soci'] + $trattamento->only('finalita', 'base_giuridica', 'interessati', 'dati', 'conservazione'))->assertSessionHasNoErrors();
        $this->get(route('privacy-registri.pdf'))->assertOk();

        $violazione = ['scoperta_il' => '2026-12-22T08:00', 'descrizione' => 'Email al destinatario sbagliato', 'dati_coinvolti' => 'Email', 'rischio' => 'improbabile'];
        $this->post(route('privacy-registri.violazioni.store'), $violazione)->assertSessionHasErrors('motivazione_rischio');
        $this->post(route('privacy-registri.violazioni.store'), ['rischio' => 'elevato'] + $violazione)->assertSessionHasNoErrors();
        $salvata = ViolazioneDati::query()->firstOrFail();
        $this->get(route('privacy-registri.index'))->assertSee('Entro il 25/12/2026 08:00')->assertSee('Avvisa le persone coinvolte');
        $this->get(route('scadenzario.index', ['dal' => '2026-12-22', 'al' => '2026-12-31']))->assertSee('Notifica al Garante');
        $this->get(route('privacy-registri.violazioni.edit', $salvata))->assertOk();
        $this->put(route('privacy-registri.violazioni.update', $salvata), ['rischio' => 'elevato', 'notificata_il' => '2026-12-22T09:00', 'interessati_avvisati_il' => '2026-12-22'] + $violazione)->assertSessionHasNoErrors();
        $this->get(route('privacy-registri.index'))->assertDontSee('Avvisa le persone coinvolte')->assertSee('Fatta il 22/12/2026 09:00');
        $this->delete(route('privacy-registri.destroy', $trattamento))->assertSessionHasNoErrors();
    }

    public function test_bando_dal_preventivo_al_rendiconto_senza_doppie_imputazioni(): void
    {
        $dati = ['titolo' => 'Quartiere', 'ente' => 'Comune', 'stato' => 'vinto', 'importo_assegnato' => '1000', 'spese_dal' => '2026-10-01', 'spese_al' => '2026-12-31', 'rendiconto_entro' => '2027-02-15', 'voci' => [['nome' => 'Materiali', 'importo' => '600'], ['nome' => '', 'importo' => '']]];
        $this->post(route('bandi.store'), $dati)->assertSessionHasNoErrors();
        $this->post(route('bandi.store'), ['titolo' => 'Secondo'] + $dati)->assertSessionHasNoErrors();
        [$bando, $secondo] = [Bando::query()->where('titolo', 'Quartiere')->firstOrFail(), Bando::query()->where('titolo', 'Secondo')->firstOrFail()];
        $this->assertCount(1, $bando->voci);

        $crea = fn (string $data, string $tipo = 'uscita') => Movimento::create(['associazione_id' => $this->associazione->id, 'tipo' => $tipo, 'importo' => 100, 'data' => $data, 'descrizione' => 'Vernice', 'metodo' => 'bonifico']);
        $spesa = $crea('2026-11-10');
        $imputa = fn (Bando $b, Movimento $m, ?string $importo = null) => $this->post(route('bandi.spese.store', $b), ['movimento_id' => $m->id, 'voce' => 'Materiali', 'importo' => $importo]);
        $imputa($bando, $crea('2026-09-10'))->assertSessionHasErrors('movimento_id');
        $imputa($bando, $crea('2026-11-10', 'entrata'))->assertSessionHasErrors('movimento_id');
        $imputa($bando, $spesa, '70')->assertSessionHasNoErrors();
        $imputa($secondo, $spesa, '40')->assertSessionHasErrors('importo');
        $imputa($secondo, $spesa, '30')->assertSessionHasNoErrors();

        // Rendicontata per intero sui bandi: non si offre più al cinque per mille
        $contributo = ContributoCinquePerMille::create(['associazione_id' => $this->associazione->id, 'anno_finanziario' => 2025, 'importo' => 500, 'data_percezione' => '2026-10-01']);
        $this->assertSame([], (new RendicontoCinquePerMille($contributo))->candidati());

        $this->get(route('bandi.show', $bando))->assertOk()->assertSee('530,00');
        $this->get(route('bandi.index'))->assertOk()->assertSee('70,00');
        $this->get(route('bandi.pdf', $bando))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('scadenzario.index', ['dal' => '2027-02-01', 'al' => '2027-02-28']))->assertSee('Rendiconto del bando Quartiere');
        // Chi segue i progetti ma non l'economia non vede i movimenti
        $progettista = $this->creaUtenteSenzaPermessi();
        $progettista->givePermissionTo(['progetti.view', 'progetti.update']);
        $this->actingAs($progettista)->get(route('bandi.show', $bando))->assertOk()->assertSee('530,00')->assertDontSee('Vernice');
        $this->get(route('bandi.pdf', $bando))->assertForbidden();
        $imputa($bando, $spesa)->assertForbidden();
        $this->actingAs($this->admin);
        $this->delete(route('bandi.spese.destroy', [$secondo, $bando->spese()->firstOrFail()]))->assertNotFound();
        $this->delete(route('bandi.spese.destroy', [$bando, $bando->spese()->firstOrFail()]))->assertSessionHasNoErrors();
        $this->delete(route('bandi.destroy', $secondo))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('movimenti', ['id' => $spesa->id]);
    }
}
