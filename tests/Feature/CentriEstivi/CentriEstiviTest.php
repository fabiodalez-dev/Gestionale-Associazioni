<?php

namespace Tests\Feature\CentriEstivi;

use App\Models\Associazione;
use App\Models\CentroEstivo;
use App\Models\EstrattoContoRiga;
use App\Models\IscrizioneCentroEstivo;
use App\Models\Nucleo;
use App\Models\PeriodoCentroEstivo;
use App\Models\Quota;
use App\Models\ServizioCentroEstivo;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\CentriEstivi\IscrizioneCentroEstivoException;
use App\Services\CentriEstivi\IscrizioniCentroEstivo;
use App\Services\Pagamenti\PaymentService;
use App\Services\Rinnovi\RinnovoService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * #112 — Centri estivi: periodi con posti e prezzo, servizi opzionali per
 * periodo o una tantum, iscrizioni con il totale che diventa una quota non
 * associativa, posti, modifica e annullamento coerenti con la quota, elenco
 * e CSV degli iscritti, permessi centri_estivi.* e isolamento fra associazioni.
 */
class CentriEstiviTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    /**
     * @param  list<string>  $ruoli
     */
    private function staff(array $ruoli): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles($ruoli);

        return $utente;
    }

    private function centro(array $attributi = []): CentroEstivo
    {
        return CentroEstivo::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Estate ragazzi', 'anno' => 2027, ...$attributi]);
    }

    private function periodo(CentroEstivo $centro, string $nome, string $inizio, int $posti = 20, string $prezzo = '100.00'): PeriodoCentroEstivo
    {
        return PeriodoCentroEstivo::factory()->create([
            'centro_estivo_id' => $centro->id,
            'nome' => $nome,
            'data_inizio' => $inizio,
            'data_fine' => date('Y-m-d', strtotime($inizio.' +4 days')),
            'posti' => $posti,
            'prezzo' => $prezzo,
        ]);
    }

    private function servizio(CentroEstivo $centro, string $nome, string $prezzo, bool $perPeriodo = true): ServizioCentroEstivo
    {
        return ServizioCentroEstivo::factory()->create([
            'centro_estivo_id' => $centro->id,
            'nome' => $nome,
            'prezzo' => $prezzo,
            'per_periodo' => $perPeriodo,
        ]);
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, ...$attributi]);
    }

    public function test_crea_il_centro_con_periodi_e_servizi(): void
    {
        $this->actingAs($this->admin)
            ->post(route('centri-estivi.store'), ['nome' => 'Estate in città', 'anno' => 2027, 'descrizione' => 'Per i bambini dai 6 agli 11 anni', 'attivo' => '1'])
            ->assertSessionHasNoErrors();

        $centro = CentroEstivo::query()->sole();
        $this->assertSame(2027, $centro->anno);
        $this->assertTrue($centro->attivo);

        $this->post(route('centri-estivi.periodi.store', $centro), [
            '_form' => 'periodo-nuovo', 'nome' => 'Settimana 1', 'data_inizio' => '2027-06-14', 'data_fine' => '2027-06-18', 'posti' => '25', 'prezzo' => '95,50',
        ])->assertSessionHasNoErrors();
        $this->post(route('centri-estivi.periodi.store', $centro), [
            'nome' => 'Sbagliato', 'data_inizio' => '2027-06-18', 'data_fine' => '2027-06-14', 'posti' => '0', 'prezzo' => '-1',
        ])->assertSessionHasErrors(['data_fine', 'posti', 'prezzo']);
        $this->post(route('centri-estivi.servizi.store', $centro), [
            'nome' => 'Mensa', 'prezzo' => '30', 'per_periodo' => '1',
        ])->assertSessionHasNoErrors();
        $this->post(route('centri-estivi.servizi.store', $centro), [
            'nome' => 'Maglietta', 'prezzo' => '8', 'per_periodo' => '0',
        ])->assertSessionHasNoErrors();

        $periodo = PeriodoCentroEstivo::query()->sole();
        $this->assertSame('95.50', $periodo->prezzo);
        $this->assertSame(25, $periodo->posti);
        $this->assertSame([true, false], ServizioCentroEstivo::query()->orderBy('nome')->pluck('per_periodo')->reverse()->values()->all());

        $this->get(route('centri-estivi.index'))->assertOk()->assertSee('Estate in città');
        $this->get(route('centri-estivi.show', $centro))->assertOk()->assertSee('Settimana 1')->assertSee('Maglietta')->assertSee('una tantum');
        $this->get(route('centri-estivi.edit', $centro))->assertOk();
        $this->get(route('centri-estivi.iscrizioni.create', $centro))->assertOk()->assertSee('Settimana 1');
        $this->get(route('centri-estivi.iscritti', $centro))->assertOk();
    }

    public function test_iscrizione_calcola_il_totale_e_crea_una_quota_non_associativa(): void
    {
        $centro = $this->centro();
        $s1 = $this->periodo($centro, 'Settimana 1', '2027-06-14', prezzo: '100.00');
        $s2 = $this->periodo($centro, 'Settimana 2', '2027-06-21', prezzo: '90.00');
        $mensa = $this->servizio($centro, 'Mensa', '25.00');
        $maglietta = $this->servizio($centro, 'Maglietta', '8.00', perPeriodo: false);
        $bambino = $this->socio(['nome' => 'Luca', 'cognome' => 'Verdi']);

        $this->actingAs($this->admin)
            ->post(route('centri-estivi.iscrizioni.store', $centro), [
                'socio_id' => $bambino->id,
                'periodi' => [$s1->id, $s2->id],
                'servizi' => [$mensa->id, $maglietta->id],
                'note' => 'Allergia al lattosio',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('centri-estivi.show', $centro));

        // 100 + 90 + mensa 25 × 2 periodi + maglietta 8 una tantum
        $iscrizione = IscrizioneCentroEstivo::query()->sole();
        $this->assertSame('248.00', $iscrizione->totale);
        $this->assertSame('Allergia al lattosio', $iscrizione->note);
        $this->assertSame(['Maglietta' => 8.0, 'Mensa' => 50.0], $iscrizione->servizi->mapWithKeys(fn ($s) => [$s->nome => (float) $s->pivot->importo])->all());

        $quota = $iscrizione->quota;
        $this->assertNotNull($quota);
        $this->assertSame($bambino->id, $quota->socio_id);
        $this->assertSame('248.00', $quota->importo);
        $this->assertSame(2027, $quota->anno);
        $this->assertFalse($quota->associativa);
        $this->assertSame('Centro estivo Estate ragazzi', $quota->tipo);
        $this->assertSame('2027-06-14', $quota->data_scadenza->toDateString());
        $this->assertNull($quota->data_pagamento);
        $this->assertStringContainsString('Settimana 2', (string) $quota->note);

        // Il flusso esistente: la quota ha il suo addebito nell'estratto conto
        $this->assertSame('248.00', EstrattoContoRiga::query()->where('origine_id', $quota->id)->where('tipo', 'addebito')->sole()->importo);

        $this->get(route('centri-estivi.show', $centro))->assertOk()->assertSee('Verdi Luca')->assertSee('€ 248,00');
    }

    public function test_un_socio_non_si_iscrive_due_volte_e_periodi_e_servizi_devono_essere_del_centro(): void
    {
        $centro = $this->centro();
        $periodo = $this->periodo($centro, 'Settimana 1', '2027-06-14');
        $altroCentro = $this->centro(['nome' => 'Altro']);
        $periodoAltro = $this->periodo($altroCentro, 'Settimana X', '2027-07-05');
        $servizioAltro = $this->servizio($altroCentro, 'Trasporto', '10');
        $socio = $this->socio();

        $this->actingAs($this->admin);
        $this->post(route('centri-estivi.iscrizioni.store', $centro), ['socio_id' => $socio->id, 'periodi' => []])
            ->assertSessionHasErrors('periodi');
        $this->post(route('centri-estivi.iscrizioni.store', $centro), ['socio_id' => $socio->id, 'periodi' => [$periodoAltro->id]])
            ->assertSessionHas('error');
        $this->post(route('centri-estivi.iscrizioni.store', $centro), ['socio_id' => $socio->id, 'periodi' => [$periodo->id], 'servizi' => [$servizioAltro->id]])
            ->assertSessionHas('error');
        $this->assertSame(0, IscrizioneCentroEstivo::query()->count());

        $this->post(route('centri-estivi.iscrizioni.store', $centro), ['socio_id' => $socio->id, 'periodi' => [$periodo->id]])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->post(route('centri-estivi.iscrizioni.store', $centro), ['socio_id' => $socio->id, 'periodi' => [$periodo->id]])
            ->assertSessionHas('error');
        $this->assertSame(1, IscrizioneCentroEstivo::query()->count());
        $this->assertSame(1, Quota::query()->count());
    }

    public function test_i_posti_del_periodo_non_si_superano(): void
    {
        $centro = $this->centro();
        $periodo = $this->periodo($centro, 'Settimana 1', '2027-06-14', posti: 2);
        $servizio = app(IscrizioniCentroEstivo::class);

        $primo = $servizio->iscrivi($centro, $this->socio(), [$periodo->id], []);
        $servizio->iscrivi($centro, $this->socio(), [$periodo->id], []);

        try {
            $servizio->iscrivi($centro, $this->socio(), [$periodo->id], []);
            $this->fail('Il terzo iscritto non doveva entrare.');
        } catch (IscrizioneCentroEstivoException $e) {
            $this->assertStringContainsString('Posti esauriti', $e->getMessage());
        }

        // Dal form: messaggio e nessuna iscrizione in più
        $this->actingAs($this->admin)
            ->post(route('centri-estivi.iscrizioni.store', $centro), ['socio_id' => $this->socio()->id, 'periodi' => [$periodo->id]])
            ->assertSessionHas('error', 'Posti esauriti per il periodo '.$periodo->etichetta.'.');
        $this->assertSame(2, $periodo->postiOccupati());

        // I posti non scendono sotto gli iscritti
        $this->put(route('centri-estivi.periodi.update', [$centro, $periodo]), [
            'nome' => 'Settimana 1', 'data_inizio' => '2027-06-14', 'data_fine' => '2027-06-18', 'posti' => '1', 'prezzo' => '100',
        ])->assertSessionHasErrors('posti');

        // Un annullamento libera il posto
        $servizio->annulla($primo);
        $this->assertSame(1, $periodo->postiOccupati());
        $servizio->iscrivi($centro, $this->socio(), [$periodo->id], []);
        $this->assertSame(2, $periodo->postiOccupati());
    }

    public function test_modifica_con_quota_non_pagata_aggiorna_la_quota_e_conserva_i_prezzi_applicati(): void
    {
        $centro = $this->centro();
        $s1 = $this->periodo($centro, 'Settimana 1', '2027-06-14', prezzo: '100.00');
        $s2 = $this->periodo($centro, 'Settimana 2', '2027-06-21', prezzo: '100.00');
        $mensa = $this->servizio($centro, 'Mensa', '20.00');
        $iscrizione = app(IscrizioniCentroEstivo::class)->iscrivi($centro, $this->socio(), [$s1->id], [$mensa->id]);
        $this->assertSame('120.00', $iscrizione->totale);
        $quotaId = $iscrizione->quota_id;

        // Il listino cambia: la settimana già scelta tiene il suo prezzo
        $s1->update(['prezzo' => '150.00']);
        $mensa->update(['prezzo' => '30.00']);

        $this->actingAs($this->admin)
            ->put(route('centri-estivi.iscrizioni.update', [$centro, $iscrizione]), [
                'periodi' => [$s1->id, $s2->id],
                'servizi' => [$mensa->id],
                'note' => 'Aggiunta la seconda settimana',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('error');

        // 100 (prezzo applicato) + 100 + mensa 20 (prezzo applicato) × 2
        $iscrizione->refresh();
        $this->assertSame('240.00', $iscrizione->totale);
        $this->assertSame($quotaId, $iscrizione->quota_id);
        $this->assertSame('240.00', $iscrizione->quota->importo);

        // Estratto conto: addebito iniziale stornato e riaddebitato
        $righe = EstrattoContoRiga::query()->where('origine_id', $quotaId)->get();
        $this->assertEqualsWithDelta(240.0, $righe->sum(fn ($r) => (float) $r->importo), 0.001);

        $this->get(route('centri-estivi.iscrizioni.edit', [$centro, $iscrizione]))->assertOk()->assertSee('Settimana 2');
    }

    public function test_quota_pagata_la_modifica_non_cambia_il_totale_e_l_annullamento_la_lascia(): void
    {
        $centro = $this->centro();
        $s1 = $this->periodo($centro, 'Settimana 1', '2027-06-14', prezzo: '100.00');
        $s2 = $this->periodo($centro, 'Settimana 2', '2027-06-21', prezzo: '100.00');
        $s3 = $this->periodo($centro, 'Settimana 3', '2027-06-28', prezzo: '80.00');
        $iscrizione = app(IscrizioniCentroEstivo::class)->iscrivi($centro, $this->socio(), [$s1->id], []);
        $iscrizione->quota->update(['data_pagamento' => '2027-05-02', 'stato' => Quota::STATO_PAGATA, 'metodo_pagamento' => 'contanti']);

        $this->actingAs($this->admin);

        // Totale diverso: rifiutata, nulla cambia
        $this->put(route('centri-estivi.iscrizioni.update', [$centro, $iscrizione]), ['periodi' => [$s1->id, $s2->id]])
            ->assertSessionHas('error');
        $this->put(route('centri-estivi.iscrizioni.update', [$centro, $iscrizione]), ['periodi' => [$s3->id]])
            ->assertSessionHas('error');
        $this->assertSame([$s1->id], $iscrizione->periodi()->pluck('centri_estivi_periodi.id')->all());

        // Stesso totale: scambio di settimana ammesso, la quota pagata non cambia
        $this->put(route('centri-estivi.iscrizioni.update', [$centro, $iscrizione]), ['periodi' => [$s2->id]])
            ->assertSessionMissing('error');
        $this->assertSame([$s2->id], $iscrizione->periodi()->pluck('centri_estivi_periodi.id')->all());
        $this->assertSame('100.00', $iscrizione->quota()->sole()->importo);

        // Annullamento: posti liberi, quota pagata intatta
        $this->post(route('centri-estivi.iscrizioni.annulla', [$centro, $iscrizione]))
            ->assertSessionHas('warning');
        $iscrizione->refresh();
        $this->assertSame(IscrizioneCentroEstivo::STATO_ANNULLATA, $iscrizione->stato);
        $this->assertNotNull($iscrizione->annullata_il);
        $this->assertNotNull($iscrizione->quota);
        $this->assertTrue($iscrizione->quota->isPagata());
        $this->assertSame(0, $s2->postiOccupati());

        // Annullata: non si modifica più
        $this->put(route('centri-estivi.iscrizioni.update', [$centro, $iscrizione]), ['periodi' => [$s2->id]])
            ->assertSessionHas('error');
    }

    public function test_annullamento_con_quota_non_pagata_elimina_la_quota(): void
    {
        $centro = $this->centro();
        $periodo = $this->periodo($centro, 'Settimana 1', '2027-06-14');
        $iscrizione = app(IscrizioniCentroEstivo::class)->iscrivi($centro, $this->socio(), [$periodo->id], []);
        $quotaId = $iscrizione->quota_id;

        $this->actingAs($this->admin)
            ->post(route('centri-estivi.iscrizioni.annulla', [$centro, $iscrizione]))
            ->assertSessionHas('success');

        $iscrizione->refresh();
        $this->assertSame(IscrizioneCentroEstivo::STATO_ANNULLATA, $iscrizione->stato);
        $this->assertNull($iscrizione->quota_id);
        $this->assertNull(Quota::query()->find($quotaId));
        // Estratto conto in pari: addebito e storno
        $this->assertEqualsWithDelta(0.0, EstrattoContoRiga::query()->where('origine_id', $quotaId)->get()->sum(fn ($r) => (float) $r->importo), 0.001);

        // Il socio si può iscrivere di nuovo
        app(IscrizioniCentroEstivo::class)->iscrivi($centro, $iscrizione->socio, [$periodo->id], []);
        $this->assertSame(1, $periodo->postiOccupati());
    }

    public function test_iscrizione_gratuita_senza_quota(): void
    {
        $centro = $this->centro();
        $periodo = $this->periodo($centro, 'Open day', '2027-06-14', prezzo: '0');

        $iscrizione = app(IscrizioniCentroEstivo::class)->iscrivi($centro, $this->socio(), [$periodo->id], []);

        $this->assertSame('0.00', $iscrizione->totale);
        $this->assertNull($iscrizione->quota_id);
        $this->assertSame(0, Quota::query()->count());
    }

    public function test_la_quota_del_centro_estivo_non_vale_come_quota_associativa(): void
    {
        $centro = $this->centro(['anno' => (int) now()->year]);
        $periodo = $this->periodo($centro, 'Settimana 1', now()->addMonth()->toDateString());
        $socio = $this->socio(['stato' => Socio::STATO_ATTIVO]);
        $iscrizione = app(IscrizioniCentroEstivo::class)->iscrivi($centro, $socio, [$periodo->id], []);

        $rinnovo = app(RinnovoService::class);
        // Non pagata: il rinnovo non la usa come quota dell'anno
        $quotaRinnovo = $rinnovo->quotaPerRinnovo($socio, (int) now()->year);
        $this->assertNotNull($quotaRinnovo);
        $this->assertNotSame($iscrizione->quota_id, $quotaRinnovo->id);
        $this->assertTrue($quotaRinnovo->associativa);
        $quotaRinnovo->delete();

        // Pagata: non emette la tessera e non conta come quota dell'anno pagata
        app(PaymentService::class)->registerOfflinePayment($iscrizione->quota, 'contanti', now()->toDateString());
        $this->assertTrue($iscrizione->quota->fresh()->isPagata());
        $this->assertSame(0, Tessera::query()->where('socio_id', $socio->id)->count());
        $this->assertFalse($rinnovo->quotaAnnoPagata($socio, (int) now()->year));

        // Anche pagata online: nessuna tessera
        $altro = $this->socio(['stato' => Socio::STATO_ATTIVO]);
        $online = app(IscrizioniCentroEstivo::class)->iscrivi($centro, $altro, [$periodo->id], []);
        $this->assertTrue(app(PaymentService::class)->onPaymentCompleted($online->quota_id, $this->associazione->id, 'stripe', 'cs_test_centro'));
        $this->assertTrue($online->quota->fresh()->isPagata());
        $this->assertSame(0, Tessera::query()->where('socio_id', $altro->id)->count());

        // Controprova: la quota associativa dello stesso anno emette la tessera
        $associativa = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => (int) now()->year, 'data_pagamento' => null]);
        app(PaymentService::class)->registerOfflinePayment($associativa, 'contanti', now()->toDateString());
        $this->assertSame(1, Tessera::query()->where('socio_id', $socio->id)->count());
    }

    public function test_elenco_iscritti_per_periodo_ed_export_csv(): void
    {
        $centro = $this->centro();
        $s1 = $this->periodo($centro, 'Settimana 1', '2027-06-14');
        $s2 = $this->periodo($centro, 'Settimana 2', '2027-06-21');
        $mensa = $this->servizio($centro, 'Mensa', '20');
        $servizio = app(IscrizioniCentroEstivo::class);

        // Con il tutore nella scheda
        $giulia = $this->socio(['nome' => 'Giulia', 'cognome' => 'Bianchi', 'data_nascita' => '2018-07-01', 'tutore_nome' => 'Anna Bianchi', 'tutore_telefono' => '333 1112222', 'tutore_email' => 'anna@example.com']);
        $servizio->iscrivi($centro, $giulia, [$s1->id, $s2->id], [$mensa->id], 'Ritira la nonna');

        // Senza tutore, nel nucleo: il referente è il capofamiglia
        $padre = $this->socio(['nome' => 'Paolo', 'cognome' => 'Rossi', 'telefono' => '347 5556666', 'email' => 'paolo@example.com']);
        $nucleo = Nucleo::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Rossi', 'capofamiglia_id' => $padre->id]);
        $padre->update(['nucleo_id' => $nucleo->id]);
        $marco = $this->socio(['nome' => 'Marco', 'cognome' => '=Rossi', 'data_nascita' => '2016-06-20', 'nucleo_id' => $nucleo->id, 'tutore_nome' => null]);
        $servizio->iscrivi($centro, $marco, [$s2->id], []);

        // Annullato: non compare
        $annullato = $servizio->iscrivi($centro, $this->socio(['nome' => 'Ugo', 'cognome' => 'Annullato']), [$s1->id], []);
        $servizio->annulla($annullato);

        $this->actingAs($this->admin);
        $this->get(route('centri-estivi.iscritti', [$centro, 'periodo' => $s1->id]))
            ->assertOk()->assertSee('Bianchi Giulia')->assertDontSee('Marco')->assertDontSee('Annullato')->assertSee('Anna Bianchi');
        $this->get(route('centri-estivi.iscritti', [$centro, 'periodo' => $s2->id]))
            ->assertOk()->assertSee('Bianchi Giulia')->assertSee('Marco')->assertSee('Paolo Rossi');

        $risposta = $this->get(route('centri-estivi.iscritti.csv', [$centro, 'periodo' => $s2->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertDownload('iscritti-estate-ragazzi-2027-settimana-2.csv');

        $righe = array_map(fn ($r) => str_getcsv($r, ';', '"', ''), array_filter(explode("\n", ltrim($risposta->streamedContent(), "\xEF\xBB\xBF"))));
        $this->assertSame(['Cognome', 'Nome', 'Data di nascita', 'Età', 'Periodi', 'Servizi', 'Tutore o referente', 'Telefono', 'Email', 'Totale', 'Quota', 'Note'], $righe[0]);
        $this->assertCount(3, $righe);
        // Formula neutralizzata; età all'inizio del periodo (21/06/2027: ha compiuto 11 anni il 20/06)
        $this->assertSame(["'=Rossi", 'Marco', '20/06/2016', '11', 'Settimana 2', '', 'Paolo Rossi', '347 5556666', 'paolo@example.com', '100,00', Quota::STATO_DA_PAGARE, ''], $righe[1]);
        $this->assertSame(['Bianchi', 'Giulia', '01/07/2018', '8', 'Settimana 1, Settimana 2', 'Mensa', 'Anna Bianchi', '333 1112222', 'anna@example.com', '240,00', Quota::STATO_DA_PAGARE, 'Ritira la nonna'], $righe[2]);
    }

    public function test_periodi_servizi_e_centri_con_iscrizioni_non_si_eliminano(): void
    {
        $centro = $this->centro();
        $usato = $this->periodo($centro, 'Settimana 1', '2027-06-14');
        $libero = $this->periodo($centro, 'Settimana 2', '2027-06-21');
        $mensa = $this->servizio($centro, 'Mensa', '20');
        $trasporto = $this->servizio($centro, 'Trasporto', '15');
        $iscrizione = app(IscrizioniCentroEstivo::class)->iscrivi($centro, $this->socio(), [$usato->id], [$mensa->id]);
        app(IscrizioniCentroEstivo::class)->annulla($iscrizione);

        $this->actingAs($this->admin);
        $this->delete(route('centri-estivi.periodi.destroy', [$centro, $usato]))->assertSessionHas('error');
        $this->delete(route('centri-estivi.periodi.destroy', [$centro, $libero]))->assertSessionHas('success');
        $this->delete(route('centri-estivi.servizi.destroy', [$centro, $mensa]))->assertSessionHas('error');
        $this->delete(route('centri-estivi.servizi.destroy', [$centro, $trasporto]))->assertSessionHas('success');
        $this->delete(route('centri-estivi.destroy', $centro))->assertSessionHas('error');

        $this->assertNotNull($usato->fresh());
        $this->assertNull($libero->fresh());
        $this->assertNotNull($mensa->fresh());
        $this->assertNull($trasporto->fresh());
        $this->assertNotNull($centro->fresh());

        $vuoto = $this->centro(['nome' => 'Vuoto']);
        $this->delete(route('centri-estivi.destroy', $vuoto))->assertRedirect(route('centri-estivi.index'));
        $this->assertNull($vuoto->fresh());

        // Un periodo di un altro centro non passa dal percorso sbagliato
        $terzo = $this->centro(['nome' => 'Terzo']);
        $this->delete(route('centri-estivi.periodi.destroy', [$terzo, $usato]))->assertNotFound();
    }

    public function test_isolamento_fra_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $estraneo = CentroEstivo::factory()->create(['associazione_id' => $altra->id, 'nome' => 'Centro estraneo']);
        $periodoEstraneo = PeriodoCentroEstivo::factory()->create(['centro_estivo_id' => $estraneo->id]);
        $socioEstraneo = Socio::factory()->create(['associazione_id' => $altra->id, 'cognome' => 'Forestiero']);
        $this->centro(['nome' => 'Centro interno']);
        $centro = CentroEstivo::query()->where('nome', 'Centro interno')->sole();
        $periodo = $this->periodo($centro, 'Settimana 1', '2027-06-14');

        $this->actingAs($this->admin);
        $this->get(route('centri-estivi.index'))->assertOk()->assertSee('Centro interno')->assertDontSee('Centro estraneo');
        $this->get(route('centri-estivi.show', $estraneo))->assertNotFound();
        $this->get(route('centri-estivi.iscritti.csv', $estraneo))->assertNotFound();
        $this->post(route('centri-estivi.periodi.store', $estraneo), ['nome' => 'X', 'data_inizio' => '2027-06-14', 'data_fine' => '2027-06-18', 'posti' => 1, 'prezzo' => 1])->assertNotFound();
        $this->post(route('centri-estivi.iscrizioni.store', $estraneo), ['socio_id' => $this->socio()->id, 'periodi' => [$periodoEstraneo->id]])->assertNotFound();

        // Un socio di un'altra associazione non si iscrive, e non si trova
        $this->post(route('centri-estivi.iscrizioni.store', $centro), ['socio_id' => $socioEstraneo->id, 'periodi' => [$periodo->id]])
            ->assertSessionHasErrors('socio_id');
        $this->getJson(route('centri-estivi.cerca-soci', ['q' => 'Forestiero']))->assertOk()->assertExactJson([]);

        $this->assertSame(0, IscrizioneCentroEstivo::allTenants()->count());
        $this->assertSame(1, PeriodoCentroEstivo::allTenants()->where('centro_estivo_id', $estraneo->id)->count());
    }

    public function test_permessi_per_ruolo(): void
    {
        $centro = $this->centro();
        $periodo = $this->periodo($centro, 'Settimana 1', '2027-06-14');
        $iscrizione = app(IscrizioniCentroEstivo::class)->iscrivi($centro, $this->socio(), [$periodo->id], []);

        // L'operatore non ha il modulo: niente elenco, niente voce di menu
        $operatore = $this->staff(['operatore']);
        $this->actingAs($operatore)->get(route('centri-estivi.index'))->assertForbidden();
        $this->get(route('dashboard'))->assertDontSee(route('centri-estivi.index'), false);

        // Consigliere e tesoriere vedono, esportano, ma non iscrivono né modificano
        foreach (['consigliere', 'tesoriere'] as $ruolo) {
            $this->actingAs($this->staff([$ruolo]));
            $this->get(route('centri-estivi.show', $centro))->assertOk();
            $this->get(route('centri-estivi.iscritti.csv', $centro))->assertOk();
            $this->get(route('centri-estivi.iscrizioni.create', $centro))->assertForbidden();
            $this->post(route('centri-estivi.iscrizioni.store', $centro), ['socio_id' => $this->socio()->id, 'periodi' => [$periodo->id]])->assertForbidden();
            $this->post(route('centri-estivi.iscrizioni.annulla', [$centro, $iscrizione]))->assertForbidden();
            $this->getJson(route('centri-estivi.cerca-soci', ['q' => 'a']))->assertForbidden();
        }

        // Il segretario iscrive e modifica, ma non elimina
        $segretario = $this->staff(['segretario']);
        $this->actingAs($segretario)->get(route('dashboard'))->assertSee(route('centri-estivi.index'), false);
        $this->post(route('centri-estivi.iscrizioni.store', $centro), ['socio_id' => $this->socio()->id, 'periodi' => [$periodo->id]])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->put(route('centri-estivi.update', $centro), ['nome' => 'Estate 2027', 'anno' => 2027, 'attivo' => '1'])->assertRedirect();
        $this->delete(route('centri-estivi.periodi.destroy', [$centro, $periodo]))->assertForbidden();
        $this->delete(route('centri-estivi.destroy', $centro))->assertForbidden();
        $this->assertSame(2, $periodo->postiOccupati());
    }
}
