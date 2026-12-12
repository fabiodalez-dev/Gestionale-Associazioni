<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\CompensoIstruttore;
use App\Models\Corso;
use App\Models\Movimento;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CarnetService;
use App\Services\Asd\CorsiService;
use App\Services\Economia\PrimaNotaService;
use App\Settings\AsdFiscoSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 6 — natura fiscale (istituzionale o commerciale) di
 * categorie di prima nota, movimenti, corsi, piani e quote; divisione per
 * natura nel report economico. Con la modalità spenta prima nota e report
 * restano come prima.
 */
class NaturaMovimentiTest extends TestCase
{
    use DatiIstruttori;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->travelTo('2026-11-10 09:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);
    }

    private function come(): static
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function categoria(string $nome, string $tipo = CategoriaMovimento::TIPO_ENTRATA): CategoriaMovimento
    {
        return app(PrimaNotaService::class)->categoria($this->associazione->id, $nome, $tipo);
    }

    private function socio(): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, 'codice_fiscale' => null]);
    }

    public function test_categorie_seedate_e_create_automaticamente_sono_istituzionali(): void
    {
        app(PrimaNotaService::class)->seedCategorie($this->associazione->id);

        $nature = CategoriaMovimento::query()->withoutGlobalScopes()->where('associazione_id', $this->associazione->id)->pluck('natura')->unique()->values()->all();
        $this->assertSame([AsdFiscoSettings::NATURA_ISTITUZIONALE], $nature);

        $this->assertSame('istituzionale', $this->categoria(PrimaNotaService::CATEGORIA_CORSI)->fresh()->natura);
        $this->assertSame('istituzionale', $this->categoria(PrimaNotaService::CATEGORIA_COMPENSI, CategoriaMovimento::TIPO_USCITA)->fresh()->natura);
    }

    public function test_l_incasso_di_una_quota_porta_la_natura_della_quota(): void
    {
        $quota = Quota::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio()->id,
            'categoria' => Quota::CATEGORIA_CORSO,
            'natura' => AsdFiscoSettings::NATURA_COMMERCIALE,
            'data_pagamento' => '2026-11-01',
        ]);
        $associativa = Quota::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio()->id,
            'data_pagamento' => '2026-11-01',
        ]);

        $movimento = app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quota->id);
        $this->assertSame('commerciale', $movimento?->fresh()?->natura);

        $movimento = app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($associativa->id);
        // Senza natura, con la modalità attiva: istituzionale come sulla ricevuta
        $this->assertSame('istituzionale', $movimento?->fresh()?->natura);
        $this->assertSame('istituzionale', $movimento?->fresh()?->naturaEffettiva());
    }

    public function test_il_pagamento_di_un_compenso_prende_la_natura_della_categoria(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $compenso = function () use ($istruttore): CompensoIstruttore {
            return CompensoIstruttore::query()->withoutGlobalScopes()->create([
                'associazione_id' => $this->associazione->id,
                'istruttore_id' => $istruttore->id,
                'periodo_dal' => '2026-10-01',
                'periodo_al' => '2026-10-31',
                'ore_totali' => 10,
                'importo_ore' => 200,
                'importo_totale' => 200,
                'data_pagamento' => '2026-11-05',
                'metodo' => 'bonifico',
            ]);
        };

        $movimento = app(PrimaNotaService::class)->registraPagamentoCompenso($compenso());
        $this->assertSame('istituzionale', $movimento?->fresh()?->natura);

        $this->categoria(PrimaNotaService::CATEGORIA_COMPENSI, CategoriaMovimento::TIPO_USCITA)->forceFill(['natura' => 'commerciale'])->save();
        $movimento = app(PrimaNotaService::class)->registraPagamentoCompenso($compenso());
        $this->assertSame('commerciale', $movimento?->fresh()?->natura);
    }

    public function test_corso_e_piano_passano_la_natura_alle_quote(): void
    {
        $corso = $this->nuovoCorso($this->associazione, ['natura' => AsdFiscoSettings::NATURA_COMMERCIALE]);
        $piano = PianoAbbonamento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'corso_id' => $corso->id,
            'nome' => 'Mensile',
            'tipo' => PianoAbbonamento::TIPO_PERIODO,
            'durata_mesi' => 1,
            'prezzo' => 40,
        ]);
        $iscrizione = app(CorsiService::class)->iscrivi($corso, $this->socio(), $piano);
        $this->assertSame('commerciale', $iscrizione->quota?->natura);

        $piano->forceFill(['natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE])->save();
        $iscrizione = app(CorsiService::class)->iscrivi($corso, $this->socio(), $piano->fresh());
        $this->assertSame('istituzionale', $iscrizione->quota?->natura);

        $carnet = PianoAbbonamento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'corso_id' => $corso->id,
            'nome' => '10 ingressi',
            'tipo' => PianoAbbonamento::TIPO_CARNET,
            'ingressi' => 10,
            'prezzo' => 80,
        ]);
        $this->assertSame('commerciale', app(CarnetService::class)->acquista($this->socio(), $carnet)->quota?->natura);

        $generico = PianoAbbonamento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => '5 ingressi',
            'tipo' => PianoAbbonamento::TIPO_CARNET,
            'ingressi' => 5,
            'prezzo' => 40,
        ]);
        $this->assertNull(app(CarnetService::class)->acquista($this->socio(), $generico)->quota?->natura);
    }

    public function test_natura_nei_form_di_corso_e_piano(): void
    {
        $this->come()->get(route('corsi.create'))->assertOk()->assertSee('name="natura"', false)->assertSee('Da far verificare al consulente');

        $this->come()->post(route('corsi.store'), [
            'nome' => 'Pilates', 'tipo' => Corso::TIPO_CORSO, 'certificato_richiesto' => 'nessuno', 'stato' => 'attivo', 'natura' => 'commerciale',
        ])->assertSessionHasNoErrors();
        $corso = Corso::query()->withoutGlobalScopes()->where('nome', 'Pilates')->sole();
        $this->assertSame('commerciale', $corso->natura);

        // Form senza il campo (versione precedente): resta quella salvata; valore estraneo rifiutato
        $this->come()->put(route('corsi.update', $corso), [
            'nome' => 'Pilates base', 'tipo' => Corso::TIPO_CORSO, 'certificato_richiesto' => 'nessuno', 'stato' => 'attivo',
        ])->assertSessionHasNoErrors();
        $this->assertSame('commerciale', $corso->fresh()->natura);
        $this->come()->put(route('corsi.update', $corso), [
            'nome' => 'Pilates base', 'tipo' => Corso::TIPO_CORSO, 'certificato_richiesto' => 'nessuno', 'stato' => 'attivo', 'natura' => 'mista',
        ])->assertSessionHasErrors('natura');

        $this->come()->post(route('piani-abbonamento.store'), [
            'nome' => 'Trimestrale', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 3, 'prezzo' => 100, 'natura' => 'istituzionale',
        ])->assertSessionHasNoErrors();
        $this->come()->post(route('piani-abbonamento.store'), [
            'nome' => 'Annuale', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 12, 'prezzo' => 300, 'natura' => '',
        ])->assertSessionHasNoErrors();
        $this->assertSame('istituzionale', PianoAbbonamento::query()->withoutGlobalScopes()->where('nome', 'Trimestrale')->sole()->natura);
        $this->assertNull(PianoAbbonamento::query()->withoutGlobalScopes()->where('nome', 'Annuale')->sole()->natura);
        $this->come()->get(route('piani-abbonamento.index'))->assertOk()->assertSee('Come il corso');
    }

    public function test_prima_nota_con_natura_solo_con_la_modalita_attiva(): void
    {
        $categoria = $this->categoria('Altre entrate');

        $this->come()->get(route('prima-nota.index'))->assertOk()->assertSee('name="natura"', false);

        $this->come()->post(route('prima-nota.store'), [
            'tipo' => 'entrata', 'importo' => 50, 'data' => '2026-11-02', 'categoria_id' => $categoria->id, 'natura' => 'commerciale', 'descrizione' => 'Sponsor',
        ])->assertSessionHasNoErrors();
        $movimento = Movimento::query()->withoutGlobalScopes()->where('descrizione', 'Sponsor')->sole();
        $this->assertSame('commerciale', $movimento->natura);

        $this->come()->get(route('prima-nota.index'))->assertSee('data-natura-movimento', false)->assertSee('data-natura="commerciale"', false);

        // Aggiornamento senza il campo: la natura resta
        $this->come()->put(route('prima-nota.update', $movimento), [
            'tipo' => 'entrata', 'importo' => 60, 'data' => '2026-11-02', 'categoria_id' => $categoria->id, 'descrizione' => 'Sponsor',
        ])->assertSessionHasNoErrors();
        $this->assertSame('commerciale', $movimento->fresh()->natura);

        $this->come()->post(route('prima-nota.store'), [
            'tipo' => 'entrata', 'importo' => 50, 'data' => '2026-11-02', 'categoria_id' => $categoria->id, 'natura' => 'altro',
        ])->assertSessionHasErrors('natura');

        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->come()->get(route('prima-nota.index'))->assertOk()
            ->assertDontSee('name="natura"', false)
            ->assertDontSee('data-natura-movimento', false);
    }

    public function test_il_report_divide_per_natura_solo_con_la_modalita_attiva(): void
    {
        $istituzionale = $this->categoria('Quote associative');
        $commerciale = $this->categoria('Bar');
        $commerciale->forceFill(['natura' => 'commerciale'])->save();
        $uscite = $this->categoria('Utenze', CategoriaMovimento::TIPO_USCITA);

        $movimento = fn (CategoriaMovimento $categoria, string $tipo, float $importo, ?string $natura = null) => Movimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'tipo' => $tipo, 'importo' => $importo, 'data' => '2026-10-10',
            'categoria_id' => $categoria->id, 'natura' => $natura,
        ]);
        $movimento($istituzionale, 'entrata', 100);
        $movimento($commerciale, 'entrata', 40);
        $movimento($istituzionale, 'entrata', 15, 'commerciale');
        $movimento($uscite, 'uscita', 30);

        $this->come()->get(route('report-economico.index'))->assertOk()
            ->assertSee('data-report-natura', false)
            ->assertSeeInOrder(['data-natura="istituzionale"', '&euro; 100,00', '&euro; 30,00', '&euro; 70,00'], false)
            ->assertSeeInOrder(['data-natura="commerciale"', '&euro; 55,00', '&euro; 0,00', '&euro; 55,00'], false);

        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->come()->get(route('report-economico.index'))->assertOk()
            ->assertDontSee('data-report-natura', false)
            ->assertSee('&euro; 155,00', false);
    }

    public function test_le_impostazioni_fiscali_cambiano_la_natura_delle_sole_categorie_del_tenant(): void
    {
        $nostra = $this->categoria('Bar');
        $altra = app(PrimaNotaService::class)->categoria(Associazione::factory()->create()->id, 'Bar', CategoriaMovimento::TIPO_ENTRATA);

        $this->come()->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()
            ->assertSee('name="categorie_natura['.$nostra->id.']"', false)
            ->assertDontSee($altra->id);

        $this->come()->post(route('configurazioni.asd.fisco'), [
            'detrazione_eta_min' => 5,
            'detrazione_eta_max' => 18,
            'aliquota_iva_default' => 22,
            'categorie_natura' => [$nostra->id => 'commerciale', $altra->id => 'commerciale'],
        ])->assertSessionHasNoErrors();

        $this->assertSame('commerciale', $nostra->fresh()->natura);
        $this->assertSame('istituzionale', $altra->fresh()->natura);

        $this->come()->post(route('configurazioni.asd.fisco'), [
            'detrazione_eta_min' => 5, 'detrazione_eta_max' => 18, 'aliquota_iva_default' => 22,
            'categorie_natura' => [$nostra->id => 'mista'],
        ])->assertSessionHasErrors('categorie_natura.'.$nostra->id);
    }
}
