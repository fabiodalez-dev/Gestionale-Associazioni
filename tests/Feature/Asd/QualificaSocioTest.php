<?php

namespace Tests\Feature\Asd;

use App\Models\AdesioneProposta;
use App\Models\Associazione;
use App\Models\Elezione;
use App\Models\Proposta;
use App\Models\Quota;
use App\Models\Riunione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Registro\LibroSociService;
use App\Services\Soci\SociFilter;
use App\Services\Struttura\AssembleaService;
use App\Services\Struttura\ElezioneNonValidaException;
use App\Services\Struttura\ElezioniService;
use App\Services\Struttura\PropostaNonValidaException;
use App\Services\Struttura\ProposteService;
use App\Settings\PartecipazioneSettings;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 2 — qualifica del socio: il solo tesserato sportivo
 * (atleta) non ha diritti associativi. Resta fuori da libro soci, aventi
 * diritto dell'assemblea, elettorato e candidature, proposte e soglia delle
 * proposte; il socio tesserato e il socio restano dentro.
 */
class QualificaSocioTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);
    }

    private function socio(string $qualifica, array $attributi = []): Socio
    {
        return Socio::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
            'qualifica' => $qualifica,
            'data_iscrizione' => OraItaliana::giorno()->subYears(2)->toDateString(),
            'data_nascita' => OraItaliana::giorno()->subYears(30)->toDateString(),
        ], $attributi));
    }

    public function test_default_socio_e_scope_soci_effettivi(): void
    {
        $nuovo = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->assertSame(Socio::QUALIFICA_SOCIO, $nuovo->fresh()->qualifica);

        $atleta = $this->socio(Socio::QUALIFICA_TESSERATO);
        $entrambi = $this->socio(Socio::QUALIFICA_SOCIO_TESSERATO);

        $ids = Socio::query()->withoutGlobalScopes()->sociEffettivi()->pluck('id')->all();
        $this->assertContains($nuovo->id, $ids);
        $this->assertContains($entrambi->id, $ids);
        $this->assertNotContains($atleta->id, $ids);
        $this->assertFalse($atleta->isSocioEffettivo());
    }

    public function test_libro_soci_esclude_il_solo_tesserato(): void
    {
        $socio = $this->socio(Socio::QUALIFICA_SOCIO);
        $atleta = $this->socio(Socio::QUALIFICA_TESSERATO);
        $entrambi = $this->socio(Socio::QUALIFICA_SOCIO_TESSERATO);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $ids = collect(app(LibroSociService::class)->righe())->map(fn (array $r) => $r['socio']->id)->all();

        $this->assertContains($socio->id, $ids);
        $this->assertContains($entrambi->id, $ids);
        $this->assertNotContains($atleta->id, $ids);
        $this->assertSame(2, array_sum(app(LibroSociService::class)->totaliPerAnno()));
    }

    public function test_assemblea_esclude_il_solo_tesserato_e_usa_l_anno_sociale(): void
    {
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => 'stagione']);
        // Assemblea a marzo 2027: stagione 2026/27, quota dell'anno 2026
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => Carbon::create(2027, 3, 15, 18),
            'requisito_quota_pagata' => true,
        ]);
        $socio = $this->socio(Socio::QUALIFICA_SOCIO);
        $entrambi = $this->socio(Socio::QUALIFICA_SOCIO_TESSERATO);
        $atleta = $this->socio(Socio::QUALIFICA_TESSERATO);
        $quotaSolare = $this->socio(Socio::QUALIFICA_SOCIO);
        foreach ([$socio, $entrambi, $atleta] as $s) {
            Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $s->id, 'anno' => 2026, 'stato' => Quota::STATO_PAGATA, 'data_pagamento' => '2026-10-01']);
        }
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $quotaSolare->id, 'anno' => 2027, 'stato' => Quota::STATO_PAGATA, 'data_pagamento' => '2027-01-10']);

        app(AssembleaService::class)->generaAventiDiritto($riunione);

        $ids = $riunione->partecipanti()->pluck('socio_id')->all();
        $this->assertEqualsCanonicalizing([$socio->id, $entrambi->id], $ids);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('riunioni.show', $riunione))
            ->assertOk()
            ->assertSee('con la quota 2026/27 pagata');
    }

    public function test_elezioni_escludono_il_solo_tesserato_da_elettorato_e_candidature(): void
    {
        $elezione = $this->elezione($this->associazione);
        $socio = $this->socio(Socio::QUALIFICA_SOCIO);
        $entrambi = $this->socio(Socio::QUALIFICA_SOCIO_TESSERATO);
        $atleta = $this->socio(Socio::QUALIFICA_TESSERATO);

        $service = app(ElezioniService::class);
        $elettori = $service->elettori($elezione)->pluck('id')->all();
        $this->assertContains($socio->id, $elettori);
        $this->assertContains($entrambi->id, $elettori);
        $this->assertNotContains($atleta->id, $elettori);

        $service->candida($elezione, $socio, 'segreteria');
        $service->candida($elezione, $entrambi, 'segreteria');

        try {
            $service->candida($elezione, $atleta, 'segreteria');
            $this->fail('Il solo tesserato non può candidarsi.');
        } catch (ElezioneNonValidaException $e) {
            $this->assertStringContainsString('solo tesserato sportivo', $e->getMessage());
        }
        $this->assertSame(2, $elezione->candidature()->count());
    }

    public function test_proposte_e_soglia_escludono_il_solo_tesserato(): void
    {
        $this->associazione->impostazioni(PartecipazioneSettings::class)->aggiorna([
            'proposte_soglia' => 50,
            'proposte_soglia_percentuale' => true,
            'proposte_moderazione' => false,
        ]);
        $this->socio(Socio::QUALIFICA_SOCIO);
        $entrambi = $this->socio(Socio::QUALIFICA_SOCIO_TESSERATO);
        $atleta = $this->socio(Socio::QUALIFICA_TESSERATO);
        $this->socio(Socio::QUALIFICA_TESSERATO);
        $this->socio(Socio::QUALIFICA_TESSERATO);
        $this->socio(Socio::QUALIFICA_TESSERATO);

        $service = app(ProposteService::class);
        // 50% dei 2 soci effettivi = 1 (con i 4 atleti sarebbe 3)
        $this->assertSame(1, $service->soglia($this->associazione));

        // Il socio tesserato presenta, l'atleta non presenta e non aderisce
        $proposta = $service->presenta($entrambi, ['titolo' => 'Nuova palestra', 'testo' => 'Testo', 'categoria' => 'altro', 'destinatario' => 'direttivo']);

        try {
            $service->presenta($atleta, ['titolo' => 'Altra', 'testo' => 'Testo', 'categoria' => 'altro', 'destinatario' => 'direttivo']);
            $this->fail('Il solo tesserato non presenta proposte.');
        } catch (PropostaNonValidaException $e) {
            $this->assertStringContainsString('tesserati sportivi', $e->getMessage());
        }

        $proposta->forceFill(['stato' => Proposta::STATO_PUBBLICATA])->save();
        try {
            $service->aderisci($proposta->fresh(), $atleta);
            $this->fail('Il solo tesserato non aderisce.');
        } catch (PropostaNonValidaException $e) {
            $this->assertStringContainsString('tesserati sportivi', $e->getMessage());
        }
        $this->assertSame(1, AdesioneProposta::query()->withoutGlobalScopes()->where('proposta_id', $proposta->id)->count());
    }

    /**
     * Quota richiesta dall'assemblea: anno sociale della riunione (stagione
     * da settembre per l'ASD a stagione), anno solare per gli altri.
     *
     * @return array<string, array{0: string, 1: bool, 2: string, 3: int}>
     */
    public static function anniQuotaAssemblea(): array
    {
        return [
            'stagione, marzo 2027' => ['stagione', true, '2027-03-15', 2026],
            'stagione, ottobre 2026' => ['stagione', true, '2026-10-01', 2026],
            'stagione, 1 settembre 2027' => ['stagione', true, '2027-09-01', 2027],
            'stagione, 31 agosto 2027' => ['stagione', true, '2027-08-31', 2026],
            'anno solare con ASD' => ['solare', true, '2027-03-15', 2027],
            'ASD spenta (stagione salvata)' => ['stagione', false, '2027-03-15', 2027],
            'ASD spenta, ottobre' => ['solare', false, '2026-10-01', 2026],
        ];
    }

    #[DataProvider('anniQuotaAssemblea')]
    public function test_quota_dell_assemblea_nell_anno_sociale(string $tipoScadenza, bool $asd, string $data, int $annoAtteso): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true, 'mese_inizio_stagione' => 9]);
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => $tipoScadenza]);
        $this->associazione->asd()->aggiorna(['attiva' => $asd]);

        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => Carbon::parse($data.' 18:00'),
            'requisito_quota_pagata' => true,
        ]);
        $giusto = $this->socio(Socio::QUALIFICA_SOCIO);
        $sbagliato = $this->socio(Socio::QUALIFICA_SOCIO);
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $giusto->id, 'anno' => $annoAtteso, 'stato' => Quota::STATO_PAGATA, 'data_pagamento' => '2026-09-10']);
        $altroAnno = $annoAtteso === 2026 ? 2027 : 2026;
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $sbagliato->id, 'anno' => $altroAnno, 'stato' => Quota::STATO_PAGATA, 'data_pagamento' => '2026-09-10']);

        app(AssembleaService::class)->generaAventiDiritto($riunione);

        $this->assertSame([$giusto->id], $riunione->partecipanti()->pluck('socio_id')->all());
    }

    public function test_associazione_senza_modalita_asd_invariata(): void
    {
        $altra = Associazione::factory()->create();
        $soci = Socio::factory()->count(2)->create([
            'associazione_id' => $altra->id,
            'stato' => Socio::STATO_ATTIVO,
            'data_iscrizione' => OraItaliana::giorno()->subYear()->toDateString(),
            'data_nascita' => OraItaliana::giorno()->subYears(30)->toDateString(),
        ]);
        foreach ($soci as $s) {
            $this->assertSame(Socio::QUALIFICA_SOCIO, $s->fresh()->qualifica);
        }

        // Libro soci (senza tenant in sessione: tutte le associazioni)
        $ids = collect(app(LibroSociService::class)->righe())->map(fn (array $r) => $r['socio']->id)->all();
        foreach ($soci as $s) {
            $this->assertContains($s->id, $ids);
        }

        // Assemblea ed elezioni
        $riunione = Riunione::factory()->assemblea()->create(['associazione_id' => $altra->id, 'data_ora' => now()->addWeek()]);
        app(AssembleaService::class)->generaAventiDiritto($riunione);
        $this->assertEqualsCanonicalizing($soci->pluck('id')->all(), $riunione->partecipanti()->pluck('socio_id')->all());
        $elezione = $this->elezione($altra);
        $this->assertCount(2, app(ElezioniService::class)->elettori($elezione));

        // Soglia delle proposte
        $altra->impostazioni(PartecipazioneSettings::class)->aggiorna(['proposte_soglia' => 100, 'proposte_soglia_percentuale' => true]);
        $this->assertSame(2, app(ProposteService::class)->soglia($altra));
    }

    public function test_qualifica_dei_soci_senza_rileggere_l_associazione_per_ogni_socio(): void
    {
        foreach (range(1, 10) as $n) {
            $this->socio(Socio::QUALIFICA_TESSERATO);
        }
        $soci = Socio::query()->withoutGlobalScopes()->where('associazione_id', $this->associazione->id)->get();
        app()->forgetScopedInstances();

        DB::enableQueryLog();
        $effettivi = $soci->filter(fn (Socio $s) => $s->isSocioEffettivo())->count();
        $scope = Socio::query()->withoutGlobalScopes()->sociEffettivi($this->associazione->id)->count();
        $query = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame(0, $effettivi);
        $this->assertSame(0, $scope);
        $this->assertSame(1, $query->filter(fn ($q) => str_contains($q, 'from "associazioni"'))->count(), 'Associazione letta una volta sola');
        $this->assertLessThanOrEqual(3, $query->count());

        // Spegnendo la modalità il valore non resta quello memorizzato
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->assertTrue($soci->first()->isSocioEffettivo());
        $this->assertSame(10, Socio::query()->withoutGlobalScopes()->sociEffettivi($this->associazione->id)->count());

        // Con l'associazione già caricata nessuna query
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $caricati = Socio::query()->withoutGlobalScopes()->with('associazione')->where('associazione_id', $this->associazione->id)->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertFalse($caricati->contains(fn (Socio $s) => $s->isSocioEffettivo()));
        $this->assertCount(1, DB::getQueryLog(), 'Impostazioni lette una volta sul modello caricato');
        DB::disableQueryLog();
    }

    private function elezione(Associazione $associazione): Elezione
    {
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $associazione->id,
            'data_ora' => now()->addWeek()->setTime(18, 0),
            'voto_online' => true,
        ]);

        return Elezione::create([
            'associazione_id' => $associazione->id,
            'riunione_id' => $riunione->id,
            'organo' => 'direttivo',
            'posti' => 2,
            'max_preferenze' => 2,
            'durata_mandato_mesi' => 36,
            'candidature_dal' => OraItaliana::giorno()->subDay()->toDateString(),
            'candidature_al' => OraItaliana::giorno()->addDays(3)->toDateString(),
            'regola_parita' => 'anzianita_iscrizione',
        ]);
    }

    public function test_filtro_qualifica_dell_elenco_soci(): void
    {
        $socio = $this->socio(Socio::QUALIFICA_SOCIO);
        $atleta = $this->socio(Socio::QUALIFICA_TESSERATO);
        $entrambi = $this->socio(Socio::QUALIFICA_SOCIO_TESSERATO);
        $filtro = fn (array $p) => (new SociFilter($p + ['tessera_stato' => 'all'], $this->associazione))->build()->pluck('soci.id')->all();

        $this->assertSame([$atleta->id], $filtro(['qualifica' => 'tesserato']));
        $this->assertSame([$entrambi->id], $filtro(['qualifica' => 'socio_tesserato']));
        $this->assertSame([$socio->id], $filtro(['qualifica' => 'socio']));
        $this->assertCount(3, $filtro(['qualifica' => 'all']));
        $this->assertCount(3, $filtro(['qualifica' => 'inventata']));
        $this->assertCount(3, $filtro([]));
    }

    public function test_qualifica_dal_form_solo_con_la_modalita_attiva(): void
    {
        $socio = $this->socio(Socio::QUALIFICA_SOCIO);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->get(route('soci.edit', $socio))->assertOk()->assertSee('name="qualifica"', false)->assertSee('Solo tesserato (atleta)');
        $this->put(route('soci.update', $socio), $this->datiForm($socio, ['qualifica' => 'tesserato']))->assertSessionHasNoErrors();
        $this->assertSame('tesserato', $socio->fresh()->qualifica);

        $this->put(route('soci.update', $socio), $this->datiForm($socio, ['qualifica' => 'presidente']))->assertSessionHasErrors('qualifica');

        // Filtro dell'elenco
        $this->get(route('soci.index', ['qualifica' => 'tesserato', 'tessera_stato' => 'all']))->assertOk()->assertSee($socio->email);
        $this->get(route('soci.index', ['qualifica' => 'socio', 'tessera_stato' => 'all']))->assertOk()->assertDontSee($socio->email);

        // Spenta: il campo sparisce e la qualifica salvata resta com'è anche se arriva nel POST
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->get(route('soci.edit', $socio))->assertOk()->assertDontSee('name="qualifica"', false);
        $this->put(route('soci.update', $socio), $this->datiForm($socio, ['qualifica' => 'socio']))->assertSessionHasNoErrors();
        $this->assertSame('tesserato', $socio->fresh()->qualifica);
        $this->put(route('soci.update', $socio), $this->datiForm($socio))->assertSessionHasNoErrors();
        $this->assertSame('tesserato', $socio->fresh()->qualifica);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function datiForm(Socio $socio, array $extra = []): array
    {
        return array_merge([
            'numero_socio' => $socio->numero_socio,
            'nome' => $socio->nome,
            'cognome' => $socio->cognome,
            'email' => $socio->email,
            'data_nascita' => $socio->data_nascita?->toDateString(),
            'data_iscrizione' => $socio->data_iscrizione->toDateString(),
            'stato' => $socio->stato,
            'privacy_consenso' => '1',
        ], $extra);
    }
}
