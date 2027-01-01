<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\IscrizioneCorsoServizio;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\ServizioCorso;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Asd\CorsiService;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 7 — piani rateizzati e servizi opzionali dei corsi e dei
 * centri estivi: rate con importi e scadenze, servizi a prezzo fisso o per
 * periodo, listino dei servizi nella scheda del corso, eliminazione
 * bloccata da una rata, unione dei duplicati.
 */
class RateServiziCorsiTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-06-10 10:00:00');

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

    private function come(Utente $utente): self
    {
        $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id]);

        return $this;
    }

    private function socio(string $cognome = 'Rondinelli'): Socio
    {
        return Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Giada',
            'cognome' => $cognome,
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    private function corso(array $attributi = []): Corso
    {
        return Corso::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Nuoto agonistico',
            'stato' => Corso::STATO_ATTIVO,
        ]);
    }

    private function piano(array $attributi = []): PianoAbbonamento
    {
        return PianoAbbonamento::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Stagionale',
            'tipo' => PianoAbbonamento::TIPO_PERIODO,
            'durata_mesi' => 10,
            'prezzo' => 100,
        ]);
    }

    private function servizio(Corso $corso, string $nome, float $prezzo, bool $perPeriodo = true, bool $attivo = true): ServizioCorso
    {
        return ServizioCorso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'corso_id' => $corso->id,
            'nome' => $nome,
            'prezzo' => $prezzo,
            'per_periodo' => $perPeriodo,
            'attivo' => $attivo,
        ]);
    }

    /** @return Collection<int, Quota> */
    private function quoteDi(Socio $socio)
    {
        return Quota::allTenants()->where('socio_id', $socio->id)->orderBy('data_scadenza')->get();
    }

    public function test_un_piano_in_tre_rate_crea_tre_quote_con_importi_e_scadenze(): void
    {
        $corso = $this->corso(['data_inizio' => '2026-09-01']);
        $piano = $this->piano(['rate' => 3, 'rate_ogni_mesi' => 2]);
        $socio = $this->socio();

        $iscrizione = app(CorsiService::class)->iscrivi($corso, $socio, $piano);

        $quote = $this->quoteDi($socio);
        $this->assertCount(3, $quote);
        $this->assertSame(['33.33', '33.33', '33.34'], $quote->pluck('importo')->map(fn ($v) => (string) $v)->all());
        // Prima all'inizio del corso, poi ogni 2 mesi (1° novembre e 1°
        // gennaio sono festivi: la scadenza slitta al primo giorno aperto)
        $this->assertSame(['2026-09-01', '2026-11-02', '2027-01-02'], $quote->map(fn (Quota $q) => $q->data_scadenza->toDateString())->all());
        $this->assertSame('Corso Nuoto agonistico · Stagionale · rata 1/3', $quote[0]->tipo);
        $this->assertSame('Corso Nuoto agonistico · Stagionale · rata 3/3', $quote[2]->tipo);
        $this->assertSame($quote[0]->id, $iscrizione->fresh()->quota_id);
        $this->assertTrue($quote->every(fn (Quota $q) => $q->riferimento_id === $iscrizione->id && $q->categoria === Quota::CATEGORIA_CORSO));
        $this->assertSame(3, $iscrizione->quote()->count());
    }

    public function test_senza_rate_resta_la_quota_unica_di_prima(): void
    {
        $corso = $this->corso();
        $socio = $this->socio();

        app(CorsiService::class)->iscrivi($corso, $socio, $this->piano(['rate' => 1]), periodi: 2);

        $quote = $this->quoteDi($socio);
        $this->assertCount(1, $quote);
        $this->assertSame('200.00', (string) $quote[0]->importo);
        $this->assertSame('Corso Nuoto agonistico · Stagionale', $quote[0]->tipo);
        $this->assertSame('2026-07-10', $quote[0]->data_scadenza->toDateString());
    }

    public function test_rate_di_un_corso_gia_iniziato_restano_in_ordine(): void
    {
        $corso = $this->corso(['data_inizio' => '2026-01-01']);
        $socio = $this->socio();

        app(CorsiService::class)->iscrivi($corso, $socio, $this->piano(['rate' => 2]), Carbon::parse('2026-05-01'));

        // Inizio nel passato: le rate partono da oggi
        $this->assertSame(['2026-06-10', '2026-07-10'], $this->quoteDi($socio)->map(fn (Quota $q) => $q->data_scadenza->toDateString())->all());
    }

    public function test_dividi_in_rate_somma_sempre_il_totale(): void
    {
        $this->assertSame([50.0, 50.0], CorsiService::dividiInRate(100, 2));
        $this->assertSame([14.28, 14.28, 14.28, 14.28, 14.28, 14.28, 14.32], CorsiService::dividiInRate(100, 7));
        $this->assertSame([0.0, 0.0, 0.02], CorsiService::dividiInRate(0.02, 3));
        $this->assertEqualsWithDelta(1234.57, array_sum(CorsiService::dividiInRate(1234.57, 12)), 0.0001);
    }

    public function test_servizi_a_periodo_e_fissi_si_sommano_alla_quota(): void
    {
        $corso = $this->corso(['tipo' => Corso::TIPO_CENTRO_ESTIVO, 'nome' => 'Estate al lago']);
        $settimana = $this->piano(['nome' => 'Settimana', 'durata_mesi' => null, 'validita_giorni' => 7, 'prezzo' => 120]);
        $mensa = $this->servizio($corso, 'Mensa', 25);
        $trasporto = $this->servizio($corso, 'Trasporto', 40, perPeriodo: false);
        $this->servizio($corso, 'Pre-orario', 10);
        $socio = $this->socio();

        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $socio), [
            'corso_id' => $corso->id, 'piano_id' => $settimana->id, 'periodi' => 3,
            'servizi' => [$mensa->id, $trasporto->id],
        ])->assertSessionHasNoErrors();

        $quote = $this->quoteDi($socio);
        $this->assertCount(1, $quote);
        // 3 × 120 + 3 × 25 + 40
        $this->assertSame('475.00', (string) $quote[0]->importo);
        $this->assertSame(Quota::CATEGORIA_CENTRO_ESTIVO, $quote[0]->categoria);
        $this->assertSame('Centro estivo Estate al lago · Settimana + Mensa, Trasporto', $quote[0]->tipo);

        $iscrizione = IscrizioneCorso::query()->withoutGlobalScopes()->sole();
        $this->assertSame(['Mensa', 'Trasporto'], $iscrizione->servizi()->pluck('nome')->all());

        // Il cambio di listino non tocca l'iscrizione fatta
        $mensa->update(['prezzo' => 99, 'nome' => 'Pranzo']);
        $this->assertSame(['Mensa', 'Trasporto'], $iscrizione->servizi()->pluck('nome')->all());

        $this->get(route('soci.show', [$socio, 'tab' => 'sport']))->assertOk()->assertSee('+ Mensa, Trasporto');
        $this->get(route('corsi.show', $corso))->assertOk()->assertSee('+ Mensa, Trasporto');
    }

    public function test_servizi_con_le_rate_e_servizi_senza_piano(): void
    {
        $corso = $this->corso();
        $mensa = $this->servizio($corso, 'Mensa', 30, perPeriodo: false);
        $socio = $this->socio();

        app(CorsiService::class)->iscrivi($corso, $socio, $this->piano(['rate' => 2]), servizi: [$mensa->id]);
        $this->assertSame(['65.00', '65.00'], $this->quoteDi($socio)->pluck('importo')->map(fn ($v) => (string) $v)->all());

        // Senza piano il servizio scelto fa comunque la sua quota
        $altro = $this->socio('Valdemari');
        app(CorsiService::class)->iscrivi($corso, $altro, servizi: [$mensa]);
        $this->assertSame(['30.00'], $this->quoteDi($altro)->pluck('importo')->map(fn ($v) => (string) $v)->all());
        $this->assertSame('Corso Nuoto agonistico · Mensa', $this->quoteDi($altro)[0]->tipo);
    }

    public function test_un_carnet_con_servizi_ha_la_quota_dei_servizi_a_parte(): void
    {
        $corso = $this->corso();
        $carnet = $this->piano(['nome' => '10 ingressi', 'tipo' => PianoAbbonamento::TIPO_CARNET, 'durata_mesi' => null, 'ingressi' => 10, 'prezzo' => 80]);
        $mensa = $this->servizio($corso, 'Mensa', 15, perPeriodo: false);
        $socio = $this->socio();

        $iscrizione = app(CorsiService::class)->iscrivi($corso, $socio, $carnet, servizi: [$mensa->id]);

        $quote = $this->quoteDi($socio);
        $this->assertSame(['15.00', '80.00'], $quote->pluck('importo')->map(fn ($v) => (string) $v)->sort()->values()->all());
        $this->assertSame(1, Carnet::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->count());
        $quotaServizi = $quote->firstWhere('importo', '15.00');
        $this->assertSame($iscrizione->id, $quotaServizi->riferimento_id);
        $this->assertSame('Corso Nuoto agonistico · Mensa', $quotaServizi->tipo);

        // La scheda somma carnet e servizi: pagato il carnet, il servizio resta da pagare
        Quota::allTenants()->whereKey($iscrizione->quota_id)->update(['data_pagamento' => OraItaliana::giorno(), 'stato' => Quota::STATO_PAGATA]);
        $this->come($this->admin)->get(route('corsi.show', $corso))->assertOk()
            ->assertSee('€ 95,00')->assertSee('1/2 quote pagate')->assertDontSee('>Pagata<', false);
    }

    public function test_servizi_di_altri_corsi_o_tolti_dal_listino_non_valgono(): void
    {
        $corso = $this->corso();
        $altroCorso = $this->corso(['nome' => 'Tennis']);
        $diAltri = $this->servizio($altroCorso, 'Racchetta', 20, perPeriodo: false);
        $tolto = $this->servizio($corso, 'Navetta', 20, perPeriodo: false, attivo: false);
        $socio = $this->socio();

        try {
            app(CorsiService::class)->iscrivi($corso, $socio, servizi: [$tolto->id]);
            $this->fail('Un servizio tolto dal listino non va accettato.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('servizi', $e->errors());
        }
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->count());

        // Dal form: il servizio spuntato per un altro corso si ignora
        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $socio), [
            'corso_id' => $corso->id, 'piano_id' => $this->piano()->id, 'servizi' => [$diAltri->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, IscrizioneCorsoServizio::query()->withoutGlobalScopes()->count());
        $this->assertSame('100.00', (string) $this->quoteDi($socio)[0]->importo);
    }

    public function test_dalla_lista_d_attesa_le_rate_e_i_servizi_nascono_alla_promozione(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $piano = $this->piano(['rate' => 2]);
        $mensa = $this->servizio($corso, 'Mensa', 10, perPeriodo: false);
        $primo = $this->socio('Primavera');
        $secondo = $this->socio('Secondini');
        $servizio = app(CorsiService::class);

        $servizio->iscrivi($corso, $primo, $piano);
        $inAttesa = $servizio->iscrivi($corso, $secondo, $piano, servizi: [$mensa->id]);
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $inAttesa->stato);
        $this->assertCount(0, $this->quoteDi($secondo));

        $servizio->cambiaStato(IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $primo->id)->sole(), IscrizioneCorso::STATO_RITIRATA);

        $this->assertSame(['55.00', '55.00'], $this->quoteDi($secondo)->pluck('importo')->map(fn ($v) => (string) $v)->all());
    }

    public function test_un_iscrizione_con_una_rata_non_si_elimina(): void
    {
        $corso = $this->corso();
        $socio = $this->socio();
        $iscrizione = app(CorsiService::class)->iscrivi($corso, $socio, $this->piano(['rate' => 2]));

        // Anche eliminata la prima rata (quella collegata), la seconda blocca
        Quota::allTenants()->whereKey($iscrizione->fresh()->quota_id)->delete();

        $this->come($this->admin)->delete(route('corsi.iscrizioni.destroy', [$corso, $iscrizione]))->assertSessionHasErrors('iscrizione');
        $this->assertNotNull($iscrizione->fresh());

        // La scheda mostra la rata rimasta, non "—"
        $this->assertNull($iscrizione->fresh()->quota_id);
        $this->get(route('corsi.show', $corso))->assertOk()->assertSee('€ 50,00')->assertSee('Da pagare');
    }

    public function test_la_scheda_mostra_le_rate_pagate(): void
    {
        $corso = $this->corso();
        $socio = $this->socio();
        $iscrizione = app(CorsiService::class)->iscrivi($corso, $socio, $this->piano(['rate' => 3]));
        $iscrizione->quote()->first()->forceFill(['data_pagamento' => OraItaliana::giorno(), 'stato' => Quota::STATO_PAGATA])->save();

        $this->come($this->admin)->get(route('corsi.show', $corso))->assertOk()->assertSee('1/3 rate pagate')->assertSee('€ 100,00');
        $this->get(route('soci.show', [$socio, 'tab' => 'sport']))->assertOk()->assertSee('1/3 rate pagate');
    }

    public function test_piano_rateizzato_dal_form_e_carnet_senza_rate(): void
    {
        $this->come($this->admin)->post(route('piani-abbonamento.store'), [
            'nome' => 'Annuale a rate', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 10, 'prezzo' => 300,
            'rate' => 3, 'rate_ogni_mesi' => 3,
        ])->assertSessionHasNoErrors();
        $piano = PianoAbbonamento::query()->withoutGlobalScopes()->where('nome', 'Annuale a rate')->sole();
        $this->assertSame(3, $piano->rate);
        $this->assertSame(3, $piano->rate_ogni_mesi);
        $this->assertSame('in 3 rate, ogni 3 mesi', $piano->descrizioneRate());
        $this->get(route('piani-abbonamento.index'))->assertOk()->assertSee('in 3 rate, ogni 3 mesi');

        // Rata unica: l'intervallo non si salva
        $this->post(route('piani-abbonamento.store'), [
            'nome' => 'Mensile', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 1, 'prezzo' => 40, 'rate' => 1, 'rate_ogni_mesi' => 2,
        ])->assertSessionHasNoErrors();
        $mensile = PianoAbbonamento::query()->withoutGlobalScopes()->where('nome', 'Mensile')->sole();
        $this->assertNull($mensile->rate);
        $this->assertNull($mensile->rate_ogni_mesi);

        $this->post(route('piani-abbonamento.store'), [
            'nome' => 'Carnet a rate', 'tipo' => PianoAbbonamento::TIPO_CARNET, 'ingressi' => 10, 'prezzo' => 80, 'rate' => 2,
        ])->assertSessionHasErrors('rate');
        $this->post(route('piani-abbonamento.store'), [
            'nome' => 'Troppe rate', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 12, 'prezzo' => 80, 'rate' => 13,
        ])->assertSessionHasErrors('rate');
    }

    public function test_listino_dei_servizi_dalla_scheda_del_corso(): void
    {
        $corso = $this->corso();

        $this->come($this->admin)->post(route('corsi.servizi.store', $corso), [
            'nome' => 'Pre-orario 7:30', 'prezzo' => '12.50', 'per_periodo' => '1',
        ])->assertRedirect(route('corsi.show', $corso));
        $servizio = ServizioCorso::query()->withoutGlobalScopes()->sole();
        $this->assertSame('12.50', (string) $servizio->prezzo);
        $this->assertTrue($servizio->per_periodo);
        $this->assertTrue($servizio->attivo);
        $this->assertSame($this->associazione->id, $servizio->associazione_id);

        $this->get(route('corsi.show', $corso))->assertOk()->assertSee('Pre-orario 7:30')->assertSee('€ 12,50 a periodo');

        $this->put(route('corsi.servizi.update', [$corso, $servizio]), [
            'nome' => 'Pre-orario 7:30', 'prezzo' => '12.50', 'per_periodo' => '1', 'attivo' => '0',
        ])->assertSessionHasNoErrors();
        $this->assertFalse($servizio->fresh()->attivo);

        $this->delete(route('corsi.servizi.destroy', [$corso, $servizio]))->assertRedirect(route('corsi.show', $corso));
        $this->assertSoftDeleted($servizio);

        $this->post(route('corsi.servizi.store', $corso), ['nome' => '', 'prezzo' => '-1', '_form' => 'servizio'])
            ->assertSessionHasErrors(['nome', 'prezzo']);
    }

    public function test_servizi_di_un_altro_corso_o_senza_permesso(): void
    {
        $corso = $this->corso();
        $altro = $this->corso(['nome' => 'Tennis']);
        $servizio = $this->servizio($altro, 'Racchetta', 5);

        $this->come($this->admin)->delete(route('corsi.servizi.destroy', [$corso, $servizio]))->assertNotFound();
        $this->assertNotSoftDeleted($servizio);

        $segreteria = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->come($segreteria)->post(route('corsi.servizi.store', $corso), ['nome' => 'Mensa', 'prezzo' => 5])->assertForbidden();

        // Un servizio di un'altra associazione non si raggiunge
        $estranea = Associazione::factory()->create();
        $corsoEstraneo = Corso::query()->withoutGlobalScopes()->create(['associazione_id' => $estranea->id, 'nome' => 'Altro', 'stato' => Corso::STATO_ATTIVO]);
        $this->come($this->admin)->post(route('corsi.servizi.store', $corsoEstraneo), ['nome' => 'Mensa', 'prezzo' => 5])->assertNotFound();
    }

    public function test_unione_dei_duplicati_porta_i_servizi_sull_iscrizione_tenuta(): void
    {
        $corso = $this->corso();
        $mensa = $this->servizio($corso, 'Mensa', 10);
        $principale = $this->socio('Principali');
        $duplicato = $this->socio('Duplicati');
        $servizio = app(CorsiService::class);
        $servizio->iscrivi($corso, $principale);
        $servizio->iscrivi($corso, $duplicato, servizi: [$mensa->id]);

        app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        $tenuta = IscrizioneCorso::query()->withoutGlobalScopes()->where('corso_id', $corso->id)->sole();
        $this->assertSame($principale->id, $tenuta->socio_id);
        $this->assertSame(['Mensa'], $tenuta->servizi()->pluck('nome')->all());
    }

    public function test_unione_dei_duplicati_con_lo_stesso_servizio_non_lo_raddoppia(): void
    {
        $corso = $this->corso();
        $mensa = $this->servizio($corso, 'Mensa', 10);
        $trasporto = $this->servizio($corso, 'Trasporto', 5);
        $principale = $this->socio('Principali');
        $duplicato = $this->socio('Duplicati');
        $servizio = app(CorsiService::class);
        $servizio->iscrivi($corso, $principale, servizi: [$mensa->id]);
        $servizio->iscrivi($corso, $duplicato, servizi: [$mensa->id, $trasporto->id]);
        // Un servizio poi eliminato dal listino resta come istantanea senza servizio_id
        $trasporto->forceDelete();

        app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        // Entrambe le iscrizioni hanno addebitato la mensa: restano due
        // istantanee, una come storico (senza servizio_id) della quota unita
        $tenuta = IscrizioneCorso::query()->withoutGlobalScopes()->where('corso_id', $corso->id)->sole();
        $this->assertSame(['Mensa', 'Mensa', 'Trasporto'], $tenuta->servizi()->pluck('nome')->sort()->values()->all());
        $this->assertSame(1, $tenuta->servizi()->where('nome', 'Mensa')->whereNotNull('servizio_id')->count());
        $this->assertSame(2, Quota::allTenants()->where('socio_id', $principale->id)->count());
    }

    public function test_unione_con_servizi_mai_addebitati_li_scrive_nelle_note(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $mensa = $this->servizio($corso, 'Mensa', 10);
        $principale = $this->socio('Principali');
        $duplicato = $this->socio('Duplicati');
        $servizio = app(CorsiService::class);
        $servizio->iscrivi($corso, $principale, $this->piano());
        // Il duplicato è in lista d'attesa: la mensa non è mai stata addebitata
        $servizio->iscrivi($corso, $duplicato, $this->piano(), servizi: [$mensa->id]);

        app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        $tenuta = IscrizioneCorso::query()->withoutGlobalScopes()->where('corso_id', $corso->id)->sole();
        $this->assertSame(0, $tenuta->servizi()->count());
        $this->assertStringContainsString('servizi scelti nell\'altra iscrizione, mai addebitati: Mensa (€ 10,00 a periodo)', (string) $tenuta->note);
        $this->assertSame(1, Quota::allTenants()->where('socio_id', $principale->id)->count());
    }

    public function test_tenuta_mai_addebitata_segna_i_suoi_servizi_nelle_note(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $mensa = $this->servizio($corso, 'Mensa', 10);
        $altro = $this->socio('Altri');
        $principale = $this->socio('Principali');
        $duplicato = $this->socio('Duplicati');
        $servizio = app(CorsiService::class);
        // Il duplicato ha avuto il posto e poi si è ritirato; il principale
        // aspetta in lista con la mensa, mai addebitata
        $delDuplicato = $servizio->iscrivi($corso, $duplicato, $this->piano());
        // Quota pagata: il ritiro la tiene e l'iscrizione resta addebitata
        Quota::allTenants()->whereKey($delDuplicato->fresh()->quota_id)->update(['stato' => Quota::STATO_PAGATA, 'data_pagamento' => OraItaliana::oggi()->toDateString()]);
        $servizio->iscrivi($corso, $altro, $this->piano());
        $servizio->cambiaStato($delDuplicato, IscrizioneCorso::STATO_RITIRATA);
        $servizio->iscrivi($corso, $principale, $this->piano(), servizi: [$mensa->id]);

        app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        $tenuta = IscrizioneCorso::query()->withoutGlobalScopes()->where('corso_id', $corso->id)->where('socio_id', $principale->id)->sole();
        $this->assertNotNull($tenuta->attivata_at);
        $this->assertStringContainsString('servizi scelti in questa iscrizione, mai addebitati: Mensa', (string) $tenuta->note);
    }

    public function test_unione_con_la_modalita_spenta_non_promuove_dalla_lista(): void
    {
        foreach ([true, false] as $attiva) {
            $corso = $this->corso(['capienza' => 2, 'nome' => $attiva ? 'Acceso' : 'Spento']);
            $principale = $this->socio('Principali');
            $duplicato = $this->socio('Duplicati');
            $inAttesa = $this->socio('Attese');
            $servizio = app(CorsiService::class);
            $servizio->iscrivi($corso, $principale, $this->piano());
            $servizio->iscrivi($corso, $duplicato, $this->piano());
            $attesa = $servizio->iscrivi($corso, $inAttesa, $this->piano());
            $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $attesa->stato);

            $this->associazione->asd()->aggiorna(['attiva' => $attiva]);
            app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

            $this->assertSame($attiva ? IscrizioneCorso::STATO_ATTIVA : IscrizioneCorso::STATO_LISTA_ATTESA, $attesa->fresh()->stato);
            $this->assertCount($attiva ? 1 : 0, $this->quoteDi($inAttesa));
        }
    }

    public function test_l_unione_blocca_i_corsi_prima_di_raccogliere_le_quote(): void
    {
        $corso = $this->corso();
        $principale = $this->socio('Principali');
        $duplicato = $this->socio('Duplicati');
        app(CorsiService::class)->iscrivi($corso, $duplicato, $this->piano());

        $query = [];
        DB::listen(function ($evento) use (&$query): void {
            $query[] = $evento->sql;
        });
        app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        $primaSuiCorsi = collect($query)->search(fn (string $sql): bool => str_contains($sql, 'from "corsi"'));
        $primaSulleQuote = collect($query)->search(fn (string $sql): bool => str_contains($sql, 'from "quote"'));
        $this->assertIsInt($primaSuiCorsi);
        $this->assertIsInt($primaSulleQuote);
        $this->assertLessThan($primaSulleQuote, $primaSuiCorsi);
    }

    public function test_servizio_eliminato_dal_listino_non_si_registra(): void
    {
        $corso = $this->corso();
        $mensa = $this->servizio($corso, 'Mensa', 10);
        $mensa->delete();

        try {
            app(CorsiService::class)->iscrivi($corso, $this->socio(), servizi: [$mensa->id]);
            $this->fail('Un servizio eliminato dal listino non va accettato.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('servizi', $e->errors());
        }
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->count());
    }

    public function test_importo_oltre_il_massimo_di_una_quota_si_rifiuta_all_iscrizione(): void
    {
        $corso = $this->corso();
        $piano = $this->piano(['prezzo' => 2_000_000]);
        $socio = $this->socio();

        try {
            app(CorsiService::class)->iscrivi($corso, $socio, $piano, periodi: 52);
            $this->fail('Un importo oltre il massimo di una quota va rifiutato.');
        } catch (ValidationException $e) {
            $this->assertSame(['L\'importo dell\'iscrizione supera quello massimo di una quota (99.999.999,99 €): riduci i periodi o i servizi.'], $e->errors()['servizi']);
        }
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->count());

        // Al limite passa
        app(CorsiService::class)->iscrivi($corso, $socio, $piano, periodi: 49);
        $this->assertSame('98000000.00', (string) $this->quoteDi($socio)->sole()->importo);
    }

    public function test_senza_piani_la_scheda_ricorda_i_servizi_da_pagare(): void
    {
        $corso = $this->corso();

        $this->come($this->admin)->get(route('corsi.show', $corso))->assertOk()
            ->assertSee('senza piano l\'iscrizione non addebita un abbonamento (restano da pagare gli eventuali servizi scelti) e le lezioni scalano i carnet', false);
    }

    public function test_servizi_spuntati_per_altri_corsi_non_bloccano_l_iscrizione(): void
    {
        $corso = $this->corso();
        $mensa = $this->servizio($corso, 'Mensa', 10);
        $altri = collect(range(1, 31))->map(fn ($i) => $this->servizio($this->corso(['nome' => "Altro {$i}"]), 'Extra', 1)->id);
        $socio = $this->socio();

        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $socio), [
            'corso_id' => $corso->id, 'piano_id' => $this->piano()->id, 'servizi' => $altri->push($mensa->id)->all(),
        ])->assertSessionHasNoErrors();

        $iscrizione = IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->sole();
        $this->assertSame(['Mensa'], $iscrizione->servizi()->pluck('nome')->all());
    }

    public function test_tabelle_dello_schema_dell_installer(): void
    {
        $schema = (string) file_get_contents(database_path('installer/schema.sql'));

        $this->assertStringContainsString('CREATE TABLE `servizi_corso`', $schema);
        $this->assertStringContainsString('CREATE TABLE `iscrizioni_corso_servizi`', $schema);
        $this->assertStringContainsString('`rate_ogni_mesi` tinyint unsigned DEFAULT NULL', $schema);
        $this->assertStringContainsString("('2026_12_15_100000_add_rate_e_servizi_corsi', 1)", $schema);
    }
}
