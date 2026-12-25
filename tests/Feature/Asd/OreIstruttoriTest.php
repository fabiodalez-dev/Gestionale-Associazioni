<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\CompensoIstruttore;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\OraIstruttore;
use App\Models\Utente;
use App\Services\Asd\OreIstruttoriService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 4 — ore degli istruttori: lezioni svolte proposte e
 * registrate (una volta sola), ore manuali, importo per tipo di compenso
 * e tariffa del corso, modifica ed eliminazione solo delle ore non
 * liquidate (la modifica conserva la tariffa applicata).
 */
class OreIstruttoriTest extends TestCase
{
    use DatiIstruttori;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $tesoriere;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-20 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->tesoriere = $this->utenteCon('tesoriere', $this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_propone_solo_le_lezioni_svolte_dei_suoi_corsi_non_registrate(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $collega = $this->nuovoIstruttore($this->associazione, ['nome' => 'Ugo', 'cognome' => 'Collega']);
        $corso = $this->nuovoCorso($this->associazione);
        $altroCorso = $this->nuovoCorso($this->associazione, ['nome' => 'Basket']);
        $this->assegna($istruttore, $corso);
        $this->assegna($collega, $corso);

        $senzaIstruttore = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'));
        $sua = $this->lezione($corso, Carbon::parse('2026-11-12 18:00'), 60, $istruttore);
        $delCollega = $this->lezione($corso, Carbon::parse('2026-11-13 18:00'), 60, $collega);
        $futura = $this->lezione($corso, Carbon::parse('2026-11-25 18:00'));
        // In Italia sono le 11
        $inCorso = $this->lezione($corso, Carbon::parse('2026-11-20 10:30'), 90);
        $bozza = $this->lezione($corso, Carbon::parse('2026-11-11 18:00'), 60, null, Evento::STATO_BOZZA);
        $altroCorsoLezione = $this->lezione($altroCorso, Carbon::parse('2026-11-10 18:00'));
        $troppoVecchia = $this->lezione($corso, Carbon::parse('2025-10-01 18:00'));
        $eliminata = $this->lezione($corso, Carbon::parse('2026-11-14 18:00'));
        $eliminata->delete();

        $proposte = app(OreIstruttoriService::class)->lezioniDaRegistrare($istruttore)->pluck('id')->all();

        $this->assertSame([$senzaIstruttore->id, $sua->id], $proposte);
        foreach ([$delCollega, $futura, $inCorso, $bozza, $altroCorsoLezione, $troppoVecchia] as $esclusa) {
            $this->assertNotContains($esclusa->id, $proposte);
        }

        // La lezione senza istruttore conta anche per il collega
        $this->assertSame([$senzaIstruttore->id, $delCollega->id], app(OreIstruttoriService::class)->lezioniDaRegistrare($collega)->pluck('id')->all());
    }

    public function test_registra_le_lezioni_con_durata_e_tariffa_una_volta_sola(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 20]);
        $corso = $this->nuovoCorso($this->associazione);
        $corsoAgonisti = $this->nuovoCorso($this->associazione, ['nome' => 'Agonisti']);
        $this->assegna($istruttore, $corso);
        $this->assegna($istruttore, $corsoAgonisti, ['tariffa_oraria' => 30]);
        $base = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'), 90);
        $agonisti = $this->lezione($corsoAgonisti, Carbon::parse('2026-11-11 18:00'), 120);
        $altrui = $this->lezione($this->nuovoCorso($this->associazione, ['nome' => 'Non suo']), Carbon::parse('2026-11-11 18:00'));

        $this->entraCome($this->tesoriere)->get(route('istruttori.show', $istruttore))->assertOk()
            ->assertSee('Lezioni svolte da registrare')
            ->assertSee('value="'.$base->id.'"', false);

        $this->post(route('istruttori.ore.lezioni', $istruttore), ['lezioni' => [$base->id, $agonisti->id, $altrui->id]])
            ->assertRedirect(route('istruttori.show', $istruttore))
            ->assertSessionHas('success', 'Registrate 2 lezioni.');

        $ore = OraIstruttore::query()->orderBy('data')->get();
        $this->assertCount(2, $ore);
        $this->assertSame([1.5, 2.0], $ore->map(fn (OraIstruttore $o) => (float) $o->ore)->all());
        $this->assertSame([20.0, 30.0], $ore->map(fn (OraIstruttore $o) => (float) $o->tariffa_applicata)->all());
        $this->assertSame([30.0, 60.0], $ore->map(fn (OraIstruttore $o) => (float) $o->importo)->all());
        $this->assertSame([OraIstruttore::ORIGINE_LEZIONE], $ore->pluck('origine')->unique()->values()->all());
        $this->assertSame($this->tesoriere->id, $ore->first()->registrato_da);

        // Secondo invio: niente doppioni
        $this->post(route('istruttori.ore.lezioni', $istruttore), ['lezioni' => [$base->id]])
            ->assertSessionHas('success', 'Nessuna lezione registrata: erano già registrate o non sono dell\'istruttore.');
        $this->assertSame(2, OraIstruttore::query()->count());
        $this->get(route('istruttori.show', $istruttore))->assertOk()->assertDontSee('Lezioni svolte da registrare');
    }

    public function test_compenso_fisso_a_lezione_e_a_percentuale(): void
    {
        $fisso = $this->nuovoIstruttore($this->associazione, ['tipo_compenso' => Istruttore::COMPENSO_FISSO_LEZIONE, 'tariffa_oraria' => 25]);
        $percentuale = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Percento', 'tipo_compenso' => Istruttore::COMPENSO_PERCENTUALE, 'tariffa_oraria' => null, 'percentuale' => 10]);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($fisso, $corso);
        $this->assegna($percentuale, $corso);
        $lezione = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'), 120);

        $servizio = app(OreIstruttoriService::class);
        $this->assertSame(1, $servizio->registraLezioni($fisso, [$lezione->id]));
        $this->assertSame(1, $servizio->registraLezioni($percentuale, [$lezione->id]));

        $this->assertSame(25.0, (float) OraIstruttore::query()->where('istruttore_id', $fisso->id)->value('importo'));
        $this->assertSame(0.0, (float) OraIstruttore::query()->where('istruttore_id', $percentuale->id)->value('importo'));
        $this->assertSame(2.0, (float) OraIstruttore::query()->where('istruttore_id', $percentuale->id)->value('ore'));
    }

    public function test_ore_manuali_con_importo_calcolato_o_indicato(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 18]);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($istruttore, $corso);
        $nonAssegnato = $this->nuovoCorso($this->associazione, ['nome' => 'Non assegnato']);

        $this->entraCome($this->tesoriere)->post(route('istruttori.ore.store', $istruttore), [
            'data' => '2026-11-15', 'ore' => '2.5', 'corso_id' => $corso->id, 'note' => 'Torneo',
        ])->assertRedirect(route('istruttori.show', $istruttore));
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-11-16', 'ore' => '1', 'importo' => '50'])
            ->assertSessionHasNoErrors();
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-11-16', 'ore' => '1', 'corso_id' => $nonAssegnato->id])
            ->assertSessionHasErrors(['corso_id' => 'Il corso scelto non è assegnato all\'istruttore.']);
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-11-16', 'ore' => '30'])
            ->assertSessionHasErrors('ore');

        $ore = OraIstruttore::query()->orderBy('data')->get();
        $this->assertCount(2, $ore);
        $this->assertSame(45.0, (float) $ore[0]->importo);
        $this->assertSame(OraIstruttore::ORIGINE_MANUALE, $ore[0]->origine);
        $this->assertSame('Torneo', $ore[0]->note);
        $this->assertSame(50.0, (float) $ore[1]->importo);
        $this->get(route('istruttori.show', $istruttore))->assertOk()->assertSee('Torneo')->assertSee('3,50 da liquidare');
    }

    public function test_si_eliminano_solo_le_ore_non_liquidate(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $libera = app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-01'), 1);
        $liquidata = app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-02'), 1);
        $compenso = CompensoIstruttore::query()->create([
            'associazione_id' => $this->associazione->id, 'istruttore_id' => $istruttore->id,
            'periodo_dal' => '2026-11-01', 'periodo_al' => '2026-11-02', 'importo_totale' => 20,
        ]);
        $liquidata->forceFill(['compenso_id' => $compenso->id])->save();

        $this->entraCome($this->tesoriere)->delete(route('istruttori.ore.destroy', [$istruttore, $liquidata]))
            ->assertSessionHasErrors(['ora' => 'Ore già liquidate: elimina prima il compenso.']);
        $this->delete(route('istruttori.ore.destroy', [$istruttore, $libera]))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('ore_istruttori', ['id' => $libera->id]);
        $this->assertDatabaseHas('ore_istruttori', ['id' => $liquidata->id]);

        // Ore di un altro istruttore dalla rotta sbagliata: 404
        $altro = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Altro']);
        $this->delete(route('istruttori.ore.destroy', [$altro, $liquidata]))->assertNotFound();
    }

    public function test_isolamento_tra_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $this->attivaAsd($altra);
        $estraneo = $this->nuovoIstruttore($altra);

        $this->entraCome($this->tesoriere)->get(route('istruttori.show', $estraneo))->assertNotFound();
        $this->post(route('istruttori.ore.store', $estraneo), ['data' => '2026-11-15', 'ore' => 1])->assertNotFound();
        $this->get(route('istruttori.index'))->assertOk()->assertDontSee($estraneo->cognome);
        $this->assertSame(0, OraIstruttore::query()->withoutGlobalScopes()->count());
    }

    public function test_le_ore_da_liquidare_si_modificano_con_la_tariffa_registrata(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 20]);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($istruttore, $corso);
        $nonAssegnato = $this->nuovoCorso($this->associazione, ['nome' => 'Non assegnato']);
        $ora = app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-10'), 2, $corso->id);
        $this->assertSame(40.0, (float) $ora->importo);

        // La tariffa dell'istruttore cambia dopo la registrazione
        $istruttore->update(['tariffa_oraria' => 50]);

        $this->entraCome($this->tesoriere)->get(route('istruttori.show', $istruttore))->assertOk()
            ->assertSee('data-modifica-ore="'.$ora->id.'"', false)
            ->assertSee(route('istruttori.ore.update', [$istruttore, $ora]), false);

        $this->put(route('istruttori.ore.update', [$istruttore, $ora]), [
            '_riga' => $ora->id, 'data' => '2026-11-11', 'ore' => '3', 'corso_id' => '', 'note' => 'Recupero',
        ])->assertRedirect(route('istruttori.show', $istruttore))->assertSessionHas('success', 'Ore aggiornate.');

        $ora->refresh();
        $this->assertSame('2026-11-11', $ora->data->toDateString());
        $this->assertSame(3.0, (float) $ora->ore);
        $this->assertNull($ora->corso_id);
        $this->assertSame('Recupero', $ora->note);
        // 3 ore × 20 €, la tariffa registrata, non i 50 € di oggi
        $this->assertSame(20.0, (float) $ora->tariffa_applicata);
        $this->assertSame(60.0, (float) $ora->importo);

        // Importo indicato a mano
        $this->put(route('istruttori.ore.update', [$istruttore, $ora]), ['data' => '2026-11-11', 'ore' => '3', 'importo' => '75'])
            ->assertSessionHasNoErrors();
        $this->assertSame(75.0, (float) $ora->fresh()->importo);

        // Corso non assegnato e ore fuori intervallo: errori, nulla cambia
        $this->put(route('istruttori.ore.update', [$istruttore, $ora]), ['data' => '2026-11-11', 'ore' => '1', 'corso_id' => $nonAssegnato->id])
            ->assertSessionHasErrors(['corso_id' => 'Il corso scelto non è assegnato all\'istruttore.']);
        $this->put(route('istruttori.ore.update', [$istruttore, $ora]), ['_riga' => $ora->id, 'data' => '2026-11-11', 'ore' => '30'])
            ->assertSessionHasErrors('ore');
        $this->assertSame(3.0, (float) $ora->fresh()->ore);
        // Il modulo respinto si riapre sulla sua riga, non su "Aggiungi ore"
        $this->get(route('istruttori.show', $istruttore))->assertOk()
            ->assertSee('class="collapse show" id="modifica-ore-'.$ora->id.'"', false)
            ->assertDontSee('class="collapse show mb-3" id="ore-manuali"', false);

        // Ore di un altro istruttore dalla rotta sbagliata: 404
        $altro = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Altro']);
        $this->put(route('istruttori.ore.update', [$altro, $ora]), ['data' => '2026-11-11', 'ore' => '1'])->assertNotFound();
    }

    public function test_le_ore_di_una_lezione_restano_legate_alla_lezione(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 20]);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($istruttore, $corso);
        $lezione = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'), 90);
        app(OreIstruttoriService::class)->registraLezioni($istruttore, [$lezione->id]);
        $ora = OraIstruttore::query()->sole();

        $this->entraCome($this->tesoriere)->put(route('istruttori.ore.update', [$istruttore, $ora]), [
            'data' => '2026-11-01', 'ore' => '2', 'corso_id' => '',
        ])->assertSessionHasNoErrors();

        $ora->refresh();
        $this->assertSame('2026-11-10', $ora->data->toDateString());
        $this->assertSame($corso->id, $ora->corso_id);
        $this->assertSame($lezione->id, $ora->evento_id);
        $this->assertSame([2.0, 40.0], [(float) $ora->ore, (float) $ora->importo]);
    }

    public function test_le_ore_liquidate_non_si_modificano(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 20]);
        $ora = app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-02'), 1);
        $compenso = CompensoIstruttore::query()->create([
            'associazione_id' => $this->associazione->id, 'istruttore_id' => $istruttore->id,
            'periodo_dal' => '2026-11-01', 'periodo_al' => '2026-11-02', 'importo_totale' => 20,
            'data_pagamento' => '2026-11-05', 'metodo' => 'bonifico',
        ]);
        $ora->forceFill(['compenso_id' => $compenso->id])->save();

        $this->entraCome($this->tesoriere)->get(route('istruttori.show', $istruttore))->assertOk()
            ->assertDontSee('data-modifica-ore="'.$ora->id.'"', false);
        $this->put(route('istruttori.ore.update', [$istruttore, $ora]), ['data' => '2026-11-02', 'ore' => '5'])
            ->assertSessionHasErrors(['ora' => 'Ore già liquidate: non si modificano più.']);
        $this->assertSame([1.0, 20.0], [(float) $ora->fresh()->ore, (float) $ora->fresh()->importo]);

        // Senza istruttori.update (consigliere in sola lettura): vietato
        $consigliere = $this->utenteCon('consigliere', $this->associazione);
        $libera = app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-03'), 1);
        $this->entraCome($consigliere)->put(route('istruttori.ore.update', [$istruttore, $libera]), ['data' => '2026-11-03', 'ore' => '5'])
            ->assertForbidden();
    }

    public function test_una_lezione_breve_si_corregge_con_la_sua_durata(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['tariffa_oraria' => 30]);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($istruttore, $corso);
        $lezione = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'), 10);
        app(OreIstruttoriService::class)->registraLezioni($istruttore, [$lezione->id]);
        $ora = OraIstruttore::query()->sole();
        $this->assertSame(0.17, (float) $ora->ore);

        // Solo le note: la durata registrata (0,17 ore) resta valida
        $this->entraCome($this->tesoriere)->get(route('istruttori.show', $istruttore))->assertOk()
            ->assertSee('id="modifica-ore-ore-'.$ora->id.'" name="ore" min="0.01" max="24" step="0.01"', false);
        $this->put(route('istruttori.ore.update', [$istruttore, $ora]), ['ore' => '0.17', 'note' => 'Riscaldamento'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Riscaldamento', $ora->fresh()->note);

        // 50 minuti = 0,83 ore
        $this->put(route('istruttori.ore.update', [$istruttore, $ora]), ['ore' => '0.83'])->assertSessionHasNoErrors();
        $this->assertSame([0.83, 24.9], [(float) $ora->fresh()->ore, (float) $ora->fresh()->importo]);

        // Le ore manuali restano da 0,25
        $manuale = app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-12'), 1);
        $this->put(route('istruttori.ore.update', [$istruttore, $manuale]), ['data' => '2026-11-12', 'ore' => '0.17'])
            ->assertSessionHasErrors('ore');
    }
}
