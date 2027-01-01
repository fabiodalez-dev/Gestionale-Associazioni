<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\IscrizioneCorsoPeriodo;
use App\Models\PeriodoCorso;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\ServizioCorso;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CarnetService;
use App\Services\Asd\CorsiService;
use App\Services\Asd\EsitoScalo;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\LockVisibili;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — centri estivi a periodi datati: settimane anche non
 * contigue, posti per periodo (vuoti = illimitati), scelta dei periodi
 * all'iscrizione con prezzi congelati, lista d'attesa per periodo, cambio
 * dei periodi solo a parità di totale una volta pagata.
 */
class CentriEstiviPeriodiTest extends TestCase
{
    use LockVisibili;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Corso $corso;

    private PeriodoCorso $s1;

    private PeriodoCorso $s2;

    private PeriodoCorso $s3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-05-10 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');

        $this->corso = Corso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Estate ragazzi',
            'tipo' => Corso::TIPO_CENTRO_ESTIVO,
            'stato' => Corso::STATO_ATTIVO,
            'data_inizio' => '2026-06-15',
            'data_fine' => '2026-07-10',
        ]);
        $this->s1 = $this->periodo('Settimana 1', '2026-06-15', '2026-06-19', 120, 2);
        $this->s2 = $this->periodo('Settimana 2', '2026-06-22', '2026-06-26', 120, null);
        // Dopo una settimana di pausa: periodi non contigui
        $this->s3 = $this->periodo('Settimana 4', '2026-07-06', '2026-07-10', 100, 1);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function periodo(string $nome, string $dal, string $al, float $prezzo, ?int $posti, ?Corso $corso = null): PeriodoCorso
    {
        return PeriodoCorso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'corso_id' => ($corso ?? $this->corso)->id,
            'nome' => $nome,
            'data_inizio' => $dal,
            'data_fine' => $al,
            'prezzo' => $prezzo,
            'posti' => $posti,
        ]);
    }

    private function socio(string $cognome): Socio
    {
        return Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Luca',
            'cognome' => $cognome,
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    /**
     * @param  list<PeriodoCorso>  $periodi
     * @param  list<ServizioCorso>  $servizi
     */
    private function iscrivi(Socio $socio, array $periodi, array $servizi = []): IscrizioneCorso
    {
        return app(CorsiService::class)->iscrivi($this->corso, $socio, servizi: $servizi, periodiScelti: $periodi);
    }

    /** @return Collection<int, Quota> */
    private function quoteDi(Socio $socio): Collection
    {
        return Quota::allTenants()->where('socio_id', $socio->id)->orderBy('data_scadenza')->get();
    }

    public function test_l_iscrizione_sceglie_periodi_non_contigui_con_prezzi_congelati(): void
    {
        $mensa = ServizioCorso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'corso_id' => $this->corso->id, 'nome' => 'Mensa', 'prezzo' => 15, 'per_periodo' => true,
        ]);
        $maglia = ServizioCorso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'corso_id' => $this->corso->id, 'nome' => 'Maglia', 'prezzo' => 10, 'per_periodo' => false,
        ]);
        $socio = $this->socio('Bianchi');

        $iscrizione = $this->iscrivi($socio, [$this->s3, $this->s1], [$mensa, $maglia]);

        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $iscrizione->stato);
        $this->assertSame('2026-06-15', $iscrizione->data_inizio->toDateString());
        $this->assertSame('2026-07-10', $iscrizione->data_fine->toDateString());
        $this->assertSame(2, $iscrizione->periodi);

        $quote = $this->quoteDi($socio);
        $this->assertCount(1, $quote);
        // 120 + 100 + mensa 2 × 15 + maglia 10
        $this->assertSame('260.00', (string) $quote[0]->importo);
        $this->assertSame(Quota::CATEGORIA_CENTRO_ESTIVO, $quote[0]->categoria);
        $this->assertSame('Centro estivo Estate ragazzi · Settimana 1, Settimana 4 + Maglia, Mensa', $quote[0]->tipo);
        // Entro 30 giorni, ma non dopo l'inizio della prima settimana
        $this->assertSame('2026-06-09', $quote[0]->data_scadenza->toDateString());

        // Prezzo congelato: il listino cambiato dopo non tocca l'iscrizione
        $this->s1->update(['prezzo' => 150]);
        $righe = IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()->where('iscrizione_id', $iscrizione->id)->orderBy('data_inizio')->get();
        $this->assertSame(['120.00', '100.00'], $righe->map(fn ($r) => (string) $r->prezzo)->all());
    }

    public function test_i_posti_si_contano_per_periodo_e_vuoti_sono_illimitati(): void
    {
        $this->iscrivi($this->socio('Uno'), [$this->s3]);
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $this->iscrivi($this->socio('Due'), [$this->s1, $this->s3])->stato);
        $this->assertCount(0, $this->quoteDi(Socio::query()->withoutGlobalScopes()->where('cognome', 'Due')->firstOrFail()));

        // La settimana 2 non ha limite; la 1 ne ha due
        foreach (['Tre', 'Quattro', 'Cinque'] as $cognome) {
            $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->iscrivi($this->socio($cognome), [$this->s2])->stato);
        }
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->iscrivi($this->socio('Sei'), [$this->s1])->stato);
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->iscrivi($this->socio('Sette'), [$this->s1])->stato);
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $this->iscrivi($this->socio('Otto'), [$this->s1])->stato);
    }

    public function test_il_ritiro_promuove_chi_ha_posto_in_tutti_i_suoi_periodi(): void
    {
        $primo = $this->iscrivi($this->socio('Primo'), [$this->s1, $this->s3]);
        $this->iscrivi($this->socio('Secondo'), [$this->s1]);
        // In lista d'attesa: uno per la settimana 4, uno per la 1 (piene)
        $attesaS3 = $this->iscrivi($this->socio('Attesa'), [$this->s3]);
        $attesaS1 = $this->iscrivi($this->socio('AttesaUno'), [$this->s1]);

        $promossa = app(CorsiService::class)->cambiaStato($primo, IscrizioneCorso::STATO_RITIRATA);

        // Il ritiro libera un posto nella 1 e nella 4: passano entrambe
        $this->assertSame($attesaS3->id, $promossa?->id);
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $attesaS3->fresh()->stato);
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $attesaS1->fresh()->stato);
        $this->assertSame('100.00', (string) $this->quoteDi(Socio::query()->withoutGlobalScopes()->where('cognome', 'Attesa')->firstOrFail())->first()?->importo);
    }

    public function test_il_posto_di_un_periodo_non_va_a_chi_non_e_stato_ammesso(): void
    {
        $primo = $this->iscrivi($this->socio('Primo'), [$this->s3]);
        $respinto = $this->socio('Respinto');
        $attesa = $this->iscrivi($respinto, [$this->s3]);
        $dopo = $this->iscrivi($this->socio('Dopo'), [$this->s3]);
        $respinto->forceFill(['stato' => Socio::STATO_NON_AMMESSO])->save();

        $promossa = app(CorsiService::class)->cambiaStato($primo, IscrizioneCorso::STATO_RITIRATA);

        $this->assertSame([$dopo->id, IscrizioneCorso::STATO_LISTA_ATTESA], [$promossa?->id, $attesa->fresh()->stato]);
        $this->assertCount(0, $this->quoteDi($respinto));
    }

    public function test_l_attivazione_manuale_rispetta_i_posti_del_periodo(): void
    {
        $this->iscrivi($this->socio('Uno'), [$this->s3]);
        $attesa = $this->iscrivi($this->socio('Due'), [$this->s3]);

        $this->expectException(ValidationException::class);
        app(CorsiService::class)->cambiaStato($attesa, IscrizioneCorso::STATO_ATTIVA);
    }

    public function test_periodi_obbligatori_senza_piano_e_solo_del_corso(): void
    {
        $socio = $this->socio('Rossi');
        $corsi = app(CorsiService::class);
        $altroCorso = Corso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'nome' => 'Altro', 'tipo' => Corso::TIPO_CENTRO_ESTIVO, 'stato' => Corso::STATO_ATTIVO,
        ]);
        $estraneo = $this->periodo('Altra settimana', '2026-06-15', '2026-06-19', 90, null, $altroCorso);
        $piano = PianoAbbonamento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'nome' => 'Settimana', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'validita_giorni' => 7, 'prezzo' => 100,
        ]);

        foreach ([
            'periodi' => fn () => $corsi->iscrivi($this->corso, $socio),
            'piano_id' => fn () => $corsi->iscrivi($this->corso, $socio, $piano, periodiScelti: [$this->s1]),
            'periodi ' => fn () => $corsi->iscrivi($this->corso, $socio, periodiScelti: [$estraneo]),
        ] as $campo => $iscrizione) {
            try {
                $iscrizione();
                $this->fail("Iscrizione accettata ({$campo}).");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey(trim($campo), $e->errors());
            }
        }
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->count());
    }

    public function test_cambio_dei_periodi_rifa_le_quote_se_nulla_e_pagato(): void
    {
        $socio = $this->socio('Verdi');
        $iscrizione = $this->iscrivi($socio, [$this->s1]);

        app(CorsiService::class)->modificaPeriodi($iscrizione, [$this->s1->id, $this->s3->id]);

        $quote = $this->quoteDi($socio);
        $this->assertCount(1, $quote);
        $this->assertSame('220.00', (string) $quote[0]->importo);
        $this->assertSame($quote[0]->id, $iscrizione->fresh()->quota_id);
        $this->assertSame('2026-07-10', $iscrizione->fresh()->data_fine->toDateString());
    }

    public function test_pagata_cambia_solo_a_parita_di_totale(): void
    {
        $socio = $this->socio('Neri');
        $iscrizione = $this->iscrivi($socio, [$this->s1]);
        $quota = $this->quoteDi($socio)->first();
        $quota?->forceFill(['stato' => Quota::STATO_PAGATA, 'data_pagamento' => OraItaliana::oggi()->toDateString()])->save();

        try {
            app(CorsiService::class)->modificaPeriodi($iscrizione, [$this->s3->id]);
            $this->fail('Cambio accettato con un totale diverso.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('parità di totale', $e->errors()['periodi'][0]);
        }

        // Settimana 1 → settimana 2: stesso prezzo, la quota pagata resta
        app(CorsiService::class)->modificaPeriodi($iscrizione, [$this->s2->id]);
        $this->assertSame([$this->s2->id], IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()->where('iscrizione_id', $iscrizione->id)->pluck('periodo_id')->all());
        $this->assertSame([$quota?->id], $this->quoteDi($socio)->pluck('id')->all());
    }

    public function test_con_la_quota_annullata_non_si_riaddebita(): void
    {
        $socio = $this->socio('Gialli');
        $iscrizione = $this->iscrivi($socio, [$this->s1]);
        $this->quoteDi($socio)->first()?->forceFill(['annullata_at' => now()])->save();

        try {
            app(CorsiService::class)->modificaPeriodi($iscrizione, [$this->s1->id, $this->s3->id]);
            $this->fail('Totale diverso accettato con la quota annullata.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('quota annullata', $e->errors()['periodi'][0]);
        }
        app(CorsiService::class)->modificaPeriodi($iscrizione, [$this->s2->id]);
        $this->assertSame([$this->s2->id], IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()->where('iscrizione_id', $iscrizione->id)->pluck('periodo_id')->all());
        $this->assertSame([0, 1], [Quota::ovunque()->where('socio_id', $socio->id)->count(), Quota::ovunque()->conAnnullate()->where('socio_id', $socio->id)->count()]);
    }

    public function test_un_periodo_aggiunto_deve_avere_posto(): void
    {
        $this->iscrivi($this->socio('Uno'), [$this->s3]);
        $iscrizione = $this->iscrivi($this->socio('Due'), [$this->s1]);

        $this->expectException(ValidationException::class);
        app(CorsiService::class)->modificaPeriodi($iscrizione, [$this->s1->id, $this->s3->id]);
    }

    public function test_le_lezioni_fuori_dai_periodi_scelti_scalano_il_carnet(): void
    {
        $socio = $this->socio('Gialli');
        $this->iscrivi($socio, [$this->s1, $this->s3]);
        Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'nome' => '10 ingressi',
            'ingressi_totali' => 10, 'ingressi_residui' => 10, 'data_acquisto' => '2026-05-01',
        ]);
        $lezione = fn (string $quando) => Evento::factory()->create([
            'associazione_id' => $this->associazione->id, 'corso_id' => $this->corso->id, 'data_evento' => $quando, 'solo_soci' => true,
        ]);

        $this->assertSame(EsitoScalo::NON_NECESSARIO, app(CarnetService::class)->scalaPerLezione($socio, $lezione('2026-06-16 09:00:00'))->esito);
        // Settimana di pausa tra i periodi scelti: non coperta
        $this->assertSame(EsitoScalo::SCALATO, app(CarnetService::class)->scalaPerLezione($socio, $lezione('2026-06-30 09:00:00'))->esito);
    }

    public function test_dalla_scheda_del_corso_e_del_socio(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->post(route('corsi.periodi.store', $this->corso), [
            'nome' => 'Settimana 5', 'data_inizio' => '2026-07-13', 'data_fine' => '2026-07-10', 'prezzo' => 100,
        ])->assertSessionHasErrors('data_fine');
        $this->post(route('corsi.periodi.store', $this->corso), [
            'nome' => 'Settimana 5', 'data_inizio' => '2026-07-13', 'data_fine' => '2026-07-17', 'prezzo' => 100, 'posti' => '',
        ])->assertSessionHasNoErrors();
        $s5 = PeriodoCorso::query()->where('nome', 'Settimana 5')->firstOrFail();
        $this->assertNull($s5->posti);

        $socio = $this->socio('Azzurri');
        $this->post(route('soci.iscrizioni-corso.store', $socio), [
            'corso_id' => $this->corso->id,
            'periodi_scelti' => [$this->s2->id, $s5->id],
            'genera_quota' => '1',
        ])->assertSessionHasNoErrors();
        $iscrizione = IscrizioneCorso::query()->where('socio_id', $socio->id)->firstOrFail();
        $this->assertSame('220.00', (string) $this->quoteDi($socio)->first()?->importo);

        $this->get(route('corsi.show', $this->corso))->assertOk()
            ->assertSee('Settimana 5')
            ->assertSee('Cambia periodi');

        $this->put(route('corsi.iscrizioni.periodi', [$this->corso, $iscrizione]), ['periodi_scelti' => [$this->s2->id]])
            ->assertRedirect(route('corsi.show', $this->corso))
            ->assertSessionHas('success');
        $this->assertSame('120.00', (string) $this->quoteDi($socio)->first()?->importo);

        // Un periodo scelto da un'iscrizione in corso non si elimina
        $this->delete(route('corsi.periodi.destroy', [$this->corso, $this->s2]))->assertSessionHas('error');
        $this->assertNotNull($this->s2->fresh());
        $this->delete(route('corsi.periodi.destroy', [$this->corso, $s5]))->assertSessionHas('success');
    }

    public function test_l_eliminazione_di_un_periodo_controlla_le_iscrizioni_sotto_il_lock_del_corso(): void
    {
        $this->mostraLock();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $query = $this->queryDi(fn () => $this->delete(route('corsi.periodi.destroy', [$this->corso, $this->s3]))->assertSessionHas('success'));

        $lock = array_key_first(array_filter($query, fn (string $q) => str_contains($q, 'from "corsi"') && str_contains($q, 'for update')));
        $controllo = array_key_first(array_filter($query, fn (string $q) => str_contains($q, 'from "iscrizioni_corso_periodi"')));
        $this->assertNotNull($lock, 'La riga del corso va letta con lockForUpdate.');
        $this->assertNotNull($controllo);
        $this->assertLessThan($controllo, $lock);
        $this->assertTrue($this->s3->fresh()?->trashed());
    }

    public function test_con_la_modalita_spenta_le_pagine_dei_periodi_non_rispondono(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => false]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('corsi.periodi.store', $this->corso), [
                'nome' => 'Settimana 5', 'data_inizio' => '2026-07-13', 'data_fine' => '2026-07-17', 'prezzo' => 100,
            ])->assertNotFound();
        $this->assertSame(3, PeriodoCorso::query()->withoutGlobalScopes()->count());
    }
}
