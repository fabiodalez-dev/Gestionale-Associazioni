<?php

namespace Tests\Feature\AnagraficaPro;

use App\Models\ArticoloMateriale;
use App\Models\Associazione;
use App\Models\ConsegnaMateriale;
use App\Models\DocumentoSocio;
use App\Models\EstrattoContoRiga;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\FirmaDocumento;
use App\Models\MandatoSepa;
use App\Models\PagamentoDaVerificare;
use App\Models\PresenzaSede;
use App\Models\Quota;
use App\Models\RichiestaFirma;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Economia\EstrattoContoService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * f.24 PIANO-VITA-SOCIALE: pagina "Possibili duplicati" (match
 * email/CF/nome+cognome+nascita normalizzati) e merge assistito.
 */
class DuplicatiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
    }

    private function socio(array $override = []): Socio
    {
        return Socio::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
        ], $override));
    }

    public function test_rileva_duplicati_per_email_cf_e_anagrafica_normalizzati(): void
    {
        // Email uguale a meno di maiuscole/spazi
        $this->socio(['email' => 'mario.rossi@example.com', 'nome' => 'Mario', 'cognome' => 'Rossi']);
        $this->socio(['email' => '  MARIO.ROSSI@example.com ', 'nome' => 'M.', 'cognome' => 'Rossi']);

        // Codice fiscale uguale (case-insensitive)
        $this->socio(['codice_fiscale' => 'RSSMRA80A01H501U', 'email' => 'a@example.com']);
        $this->socio(['codice_fiscale' => 'rssmra80a01h501u', 'email' => 'b@example.com']);

        // Nome+cognome+data nascita (spazi e maiuscole diversi)
        $this->socio(['nome' => 'Anna  Maria', 'cognome' => 'Verdi', 'data_nascita' => '1990-05-01', 'email' => 'c@example.com']);
        $this->socio(['nome' => 'anna maria', 'cognome' => 'VERDI', 'data_nascita' => '1990-05-01', 'email' => 'd@example.com']);

        // Socio senza duplicati
        $this->socio(['email' => 'unico@example.com']);

        $response = $this->actingAs($this->admin)->get('/soci-duplicati');

        $response->assertOk();
        $response->assertSee('Stessa email');
        $response->assertSee('Stesso codice fiscale');
        $response->assertSee('Stessi nome, cognome e data di nascita');
        $response->assertSee('mario.rossi@example.com');
        $response->assertSee('RSSMRA80A01H501U');
        $response->assertDontSee('unico@example.com');
    }

    public function test_i_duplicati_di_altri_tenant_non_compaiono(): void
    {
        $altra = Associazione::factory()->create();
        // Stessa email normalizzata (l'unique per tenant è case-sensitive sul raw)
        Socio::factory()->create(['associazione_id' => $altra->id, 'email' => 'estraneo@example.com']);
        Socio::factory()->create(['associazione_id' => $altra->id, 'email' => 'ESTRANEO@example.com']);

        $response = $this->actingAs($this->admin)->get('/soci-duplicati');

        $response->assertOk();
        $response->assertDontSee('estraneo@example.com');
        $response->assertSee('Nessun possibile duplicato rilevato');
    }

    public function test_merge_sposta_dati_e_soft_elimina_il_duplicato(): void
    {
        $principale = $this->socio(['email' => 'doppio@example.com', 'telefono' => null, 'codice_fiscale' => null]);
        $duplicato = $this->socio(['email' => 'doppio2@example.com', 'telefono' => '3331112223', 'codice_fiscale' => 'RSSMRA80A01H501U']);

        $tessera = Tessera::factory()->create(['socio_id' => $duplicato->id, 'associazione_id' => $this->associazione->id]);
        $quota = Quota::factory()->create(['socio_id' => $duplicato->id, 'associazione_id' => $this->associazione->id]);
        $documento = DocumentoSocio::create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $duplicato->id,
            'nome_file' => 'doc.pdf',
            'percorso_file' => 'documenti-soci/test/doc.pdf',
        ]);
        $storico = StoricoAttivitaSocio::create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $duplicato->id,
            'tipo_attivita' => 'Iscrizione',
            'descrizione' => 'Iscrizione iniziale',
            'data_attivita' => now(),
        ]);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $partecipazione = EventoPartecipante::create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $evento->id,
            'socio_id' => $duplicato->id,
            'stato_partecipazione' => 'Confermato',
        ]);

        $response = $this->actingAs($this->admin)->post('/soci-duplicati/unisci', [
            'principale_id' => $principale->id,
            'duplicato_id' => $duplicato->id,
        ]);

        $response->assertRedirect(route('soci-duplicati.index'));
        $response->assertSessionHas('success');

        $this->assertSame($principale->id, $tessera->refresh()->socio_id);
        $this->assertSame($principale->id, $quota->refresh()->socio_id);
        $this->assertSame($principale->id, $documento->refresh()->socio_id);
        $this->assertSame($principale->id, $storico->refresh()->socio_id);
        $this->assertSame($principale->id, $partecipazione->refresh()->socio_id);

        // Campi mancanti completati dal duplicato
        $principale->refresh();
        $this->assertSame('3331112223', $principale->telefono);
        $this->assertSame('RSSMRA80A01H501U', $principale->codice_fiscale);

        // Duplicato nel cestino (soft delete), principale vivo
        $this->assertSoftDeleted('soci', ['id' => $duplicato->id]);
        $this->assertNull($principale->deleted_at);

        // L'unione è tracciata nello storico del principale
        $this->assertDatabaseHas('storico_attivita_socio', [
            'socio_id' => $principale->id,
            'tipo_attivita' => 'Unione duplicati',
        ]);
    }

    public function test_merge_sposta_l_estratto_conto_delle_quote(): void
    {
        $principale = $this->socio(['email' => 'conto@example.com']);
        $duplicato = $this->socio(['email' => 'conto2@example.com']);
        Quota::factory()->create(['socio_id' => $duplicato->id, 'associazione_id' => $this->associazione->id, 'importo' => 50, 'anno' => 2025]);
        $pagata = Quota::factory()->create(['socio_id' => $duplicato->id, 'associazione_id' => $this->associazione->id, 'importo' => 30, 'anno' => 2024]);
        $pagata->forceFill(['data_pagamento' => OraItaliana::oggi()->toDateString(), 'metodo_pagamento' => 'contanti'])->save();
        $estrattoConto = app(EstrattoContoService::class);
        $this->assertSame(50.0, $estrattoConto->saldo($duplicato));

        app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        $this->assertSame(50.0, $estrattoConto->saldo($principale));
        $this->assertSame(0.0, $estrattoConto->saldo($duplicato));
        // Sul principale: addebiti di entrambe le quote e il pagamento
        $this->assertSame(3, EstrattoContoRiga::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->count());
    }

    /**
     * Presenze in sede e pagamenti da verificare del duplicato passano al
     * principale prima del delete: le presenze non vengono anonimizzate
     * dall'hook deleted e il credito resta nell'estratto conto del principale.
     */
    public function test_merge_sposta_presenze_in_sede_pagamenti_da_verificare_e_credito(): void
    {
        $principale = $this->socio(['email' => 'pres@example.com']);
        $duplicato = $this->socio(['email' => 'pres2@example.com']);
        $presenza = PresenzaSede::withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $duplicato->id,
            'metodo' => PresenzaSede::METODO_NOME,
            'entrata_at' => now()->subDay(),
        ]);
        $quota = Quota::factory()->create(['socio_id' => $duplicato->id, 'associazione_id' => $this->associazione->id, 'importo' => 40, 'anno' => 2025]);
        $credito = PagamentoDaVerificare::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'quota_id' => $quota->id,
            'socio_id' => $duplicato->id,
            'gateway' => 'stripe',
            'transaction_id' => 'pi_doppio_1',
            'importo' => 40,
            'ricevuto_il' => now(),
            'stato' => PagamentoDaVerificare::STATO_CREDITO,
        ]);
        $estrattoConto = app(EstrattoContoService::class);
        $estrattoConto->sincronizzaCredito($credito);
        $this->assertSame(0.0, $estrattoConto->saldo($duplicato));

        app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        $presenza->refresh();
        $this->assertSame($principale->id, $presenza->socio_id);
        $this->assertNull($presenza->anonimizzata_at);
        $this->assertSame($principale->id, $credito->fresh()->socio_id);
        // Addebito della quota e credito del pagamento doppio sul principale
        $this->assertSame(0.0, $estrattoConto->saldo($principale));
        $this->assertSame(0.0, $estrattoConto->saldo($duplicato));
        $this->assertSame(1, EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('socio_id', $principale->id)
            ->where('origine_type', $credito->getMorphClass())
            ->where('origine_id', $credito->id)
            ->attive()
            ->count());
    }

    public function test_merge_sposta_registro_volontari_mandati_e_rimborsi(): void
    {
        [$principale, $duplicato] = [$this->socio(), $this->socio()];
        foreach ([$principale, $duplicato] as $n => $socio) {
            $base = ['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id];
            VolontarioRegistro::create($base + ['numero' => $n + 1, 'sezione' => 'stabile', 'nome' => 'A', 'cognome' => 'B', 'residenza' => 'C', 'iniziato_il' => OraItaliana::giorno()]);
            MandatoSepa::create($base + ['intestatario' => 'A', 'iban' => 'IT60X0542811101000000123456', 'riferimento' => 'M'.$n, 'firmato_il' => OraItaliana::giorno()]);
            RimborsoSpese::create($base + ['descrizione' => 'Viaggio', 'voci' => [], 'totale' => 10]);
        }

        $esito = app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        foreach ([VolontarioRegistro::class, MandatoSepa::class, RimborsoSpese::class] as $modello) {
            $this->assertSame(2, $modello::allTenants()->where('socio_id', $principale->id)->count(), $modello);
        }
        $this->assertStringContainsString('2 mandati SEPA attivi', implode(' ', $esito['avvisi']));
        $this->assertStringContainsString('2 iscrizioni attive nel registro dei volontari', implode(' ', $esito['avvisi']));
    }

    public function test_merge_tiene_la_firma_gia_fatta_e_sposta_materiale_e_dispositivi(): void
    {
        [$principale, $duplicato] = [$this->socio(), $this->socio()];
        $assoc = ['associazione_id' => $this->associazione->id];
        $firma = fn (string $titolo, Socio $socio, bool $firmata) => FirmaDocumento::create($assoc + [
            'richiesta_id' => RichiestaFirma::query()->withoutGlobalScopes()->firstOrCreate(['titolo' => $titolo], $assoc + ['impronta' => str_repeat('0', 64), 'scade_il' => OraItaliana::giorno()->addDay()])->id,
            'socio_id' => $socio->id, 'firmato_il' => $firmata ? now() : null,
        ]);
        $firma('Statuto', $principale, false);
        $fatta = $firma('Statuto', $duplicato, true);
        $firma('Regolamento', $principale, true);
        $doppia = $firma('Regolamento', $duplicato, true);
        $sola = $firma('Privacy', $duplicato, false);
        $articolo = ArticoloMateriale::create($assoc + ['nome' => 'Maglia']);
        $consegna = ConsegnaMateriale::create($assoc + ['articolo_id' => $articolo->id, 'socio_id' => $duplicato->id]);

        $esito = app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        $this->assertSame([$principale->id, $duplicato->id, $principale->id, $principale->id], [$fatta->fresh()->socio_id, $doppia->fresh()->socio_id, $sola->fresh()->socio_id, $consegna->fresh()->socio_id]);
        $this->assertSame(3, FirmaDocumento::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->count());
        $this->assertStringContainsString('Entrambi avevano firmato', implode(' ', $esito['avvisi']));
    }

    public function test_merge_non_sposta_partecipazioni_in_conflitto(): void
    {
        $principale = $this->socio(['email' => 'p@example.com']);
        $duplicato = $this->socio(['email' => 'd@example.com']);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        foreach ([$principale, $duplicato] as $socio) {
            EventoPartecipante::create([
                'associazione_id' => $this->associazione->id,
                'evento_id' => $evento->id,
                'socio_id' => $socio->id,
                'stato_partecipazione' => 'Confermato',
            ]);
        }

        $this->actingAs($this->admin)->post('/soci-duplicati/unisci', [
            'principale_id' => $principale->id,
            'duplicato_id' => $duplicato->id,
        ])->assertRedirect(route('soci-duplicati.index'));

        // La partecipazione del duplicato resta sul duplicato (conflitto unique)
        $this->assertDatabaseHas('eventi_partecipanti', [
            'evento_id' => $evento->id,
            'socio_id' => $duplicato->id,
        ]);
        $this->assertSame(
            1,
            EventoPartecipante::allTenants()->where('socio_id', $principale->id)->count()
        );
    }

    public function test_merge_con_socio_di_altro_tenant_restituisce_404(): void
    {
        $principale = $this->socio();
        $altra = Associazione::factory()->create();
        $estraneo = Socio::factory()->create(['associazione_id' => $altra->id]);

        $this->actingAs($this->admin)->post('/soci-duplicati/unisci', [
            'principale_id' => $principale->id,
            'duplicato_id' => $estraneo->id,
        ])->assertNotFound();

        $this->assertNull($estraneo->refresh()->deleted_at);
    }

    public function test_merge_dello_stesso_socio_viene_rifiutato(): void
    {
        $socio = $this->socio();

        $this->actingAs($this->admin)->post('/soci-duplicati/unisci', [
            'principale_id' => $socio->id,
            'duplicato_id' => $socio->id,
        ])->assertSessionHasErrors('principale_id');

        $this->assertNull($socio->refresh()->deleted_at);
    }

    public function test_pagina_duplicati_richiede_login(): void
    {
        $this->get('/soci-duplicati')->assertRedirect();
        $this->post('/soci-duplicati/unisci', [])->assertRedirect();
    }

    public function test_merge_sposta_come_annullate_le_tessere_dello_stesso_anno_del_principale(): void
    {
        $principale = $this->socio(['email' => 'p@example.com']);
        $duplicato = $this->socio(['email' => 'd@example.com']);
        $anno = (int) OraItaliana::oggi()->year;
        $base = ['associazione_id' => $this->associazione->id, 'stato' => Tessera::STATO_ATTIVA];

        Tessera::factory()->create($base + ['socio_id' => $principale->id, 'anno_validita' => $anno]);
        $inConflitto = Tessera::factory()->create($base + ['socio_id' => $duplicato->id, 'anno_validita' => $anno]);
        $altroAnno = Tessera::factory()->create($base + ['socio_id' => $duplicato->id, 'anno_validita' => $anno - 1]);
        $annullata = Tessera::factory()->create(['socio_id' => $duplicato->id, 'anno_validita' => $anno, 'stato' => Tessera::STATO_ANNULLATA] + $base);

        // Senza il filtro il vincolo unique socio/anno (issue #21) farebbe
        // fallire l'intera unione
        $this->actingAs($this->admin)->post('/soci-duplicati/unisci', [
            'principale_id' => $principale->id,
            'duplicato_id' => $duplicato->id,
        ])
            ->assertRedirect(route('soci-duplicati.index'))
            ->assertSessionHas('success')
            ->assertSessionHas('warning', fn (string $avviso): bool => str_contains($avviso, '1 tessere spostate come annullate'));

        // Il doppione resta conservato sul principale, annullato e fuori dal
        // vincolo: lo svuotamento del cestino non lo cancella con il duplicato
        $inConflitto->refresh();
        $this->assertSame($principale->id, $inConflitto->socio_id);
        $this->assertSame(Tessera::STATO_ANNULLATA, $inConflitto->stato);
        $this->assertNull($inConflitto->getAttribute('anno_non_annullata'));
        $this->assertSame(0, Tessera::allTenants()->where('socio_id', $duplicato->id)->count());
        $this->assertSame($principale->id, $altroAnno->refresh()->socio_id);
        $this->assertSame($principale->id, $annullata->refresh()->socio_id);
        $this->assertSoftDeleted('soci', ['id' => $duplicato->id]);
    }
}
