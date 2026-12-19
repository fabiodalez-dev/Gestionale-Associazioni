<?php

namespace Tests\Feature\Istruttori;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\OreIstruttore;
use App\Models\Socio;
use App\Models\Utente;
use App\Settings\CompensiIstruttoriSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * #103 — Istruttori: anagrafica, registro ore con tariffa conservata sulla
 * riga, riepilogo dei compensi con soglie annue ed export CSV; permessi
 * istruttori.* e isolamento fra associazioni.
 */
class IstruttoriTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->asd()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    /**
     * @param  list<string>  $ruoli
     */
    private function staff(array $ruoli, ?Associazione $associazione = null): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => ($associazione ?? $this->associazione)->id]);
        $utente->syncRoles($ruoli);

        return $utente;
    }

    private function istruttore(array $attributi = []): Istruttore
    {
        return Istruttore::factory()->create(['associazione_id' => $this->associazione->id, ...$attributi]);
    }

    private function ore(Istruttore $istruttore, string $data, string $ore, string $tariffa): OreIstruttore
    {
        return OreIstruttore::factory()->create([
            'associazione_id' => $istruttore->associazione_id,
            'istruttore_id' => $istruttore->id,
            'data' => $data,
            'ore' => $ore,
            'tariffa_oraria' => $tariffa,
        ]);
    }

    public function test_crea_istruttore_e_lo_mostra_in_elenco(): void
    {
        $this->actingAs($this->admin)
            ->post(route('istruttori.store'), [
                'nome' => 'Giulia',
                'cognome' => 'Neri',
                'codice_fiscale' => 'nrigli80a41h501u',
                'qualifica' => 'Istruttrice',
                'disciplina' => 'Nuoto',
                'tariffa_oraria' => '18,50',
                'attivo' => '1',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $istruttore = Istruttore::query()->sole();
        $this->assertSame('Neri Giulia', $istruttore->nome_completo);
        $this->assertSame('NRIGLI80A41H501U', $istruttore->codice_fiscale);
        $this->assertSame('18.50', $istruttore->tariffa_oraria);
        $this->assertTrue($istruttore->attivo);

        $this->get(route('istruttori.index'))->assertOk()->assertSee('Neri Giulia')->assertSee('Nuoto');
        $this->get(route('istruttori.show', $istruttore))->assertOk()->assertSee('Registro ore');
        $this->get(route('istruttori.create'))->assertOk();
        $this->get(route('istruttori.edit', $istruttore))->assertOk();
    }

    public function test_con_un_socio_collegato_nome_e_codice_fiscale_vengono_dal_socio(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Marco',
            'cognome' => 'Bianchi',
            'codice_fiscale' => 'BNCMRC85M01F205Z',
        ]);

        $this->actingAs($this->admin)
            ->post(route('istruttori.store'), ['socio_id' => $socio->id, 'tariffa_oraria' => '20'])
            ->assertSessionHasNoErrors();

        $istruttore = Istruttore::query()->sole();
        $this->assertSame($socio->id, $istruttore->socio_id);
        $this->assertSame('Marco', $istruttore->nome);
        $this->assertSame('Bianchi', $istruttore->cognome);
        $this->assertSame('BNCMRC85M01F205Z', $istruttore->codice_fiscale);
    }

    public function test_senza_socio_nome_e_cognome_sono_obbligatori_e_il_socio_di_un_altra_associazione_non_vale(): void
    {
        $this->actingAs($this->admin)
            ->post(route('istruttori.store'), ['tariffa_oraria' => '20'])
            ->assertSessionHasErrors(['nome', 'cognome']);

        $estraneo = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->post(route('istruttori.store'), ['socio_id' => $estraneo->id, 'tariffa_oraria' => '20'])
            ->assertSessionHasErrors('socio_id');

        $this->assertSame(0, Istruttore::allTenants()->count());
    }

    public function test_modifica_e_disattiva_l_istruttore(): void
    {
        $istruttore = $this->istruttore(['nome' => 'Anna', 'cognome' => 'Riva', 'tariffa_oraria' => '15.00']);

        $this->actingAs($this->admin)
            ->put(route('istruttori.update', $istruttore), [
                'nome' => 'Anna',
                'cognome' => 'Riva',
                'tariffa_oraria' => '22',
                'attivo' => '0',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('istruttori.show', $istruttore));

        $istruttore->refresh();
        $this->assertSame('22.00', $istruttore->tariffa_oraria);
        $this->assertFalse($istruttore->attivo);

        // Fra gli attivi non c'è più, fra i non attivi sì
        $this->get(route('istruttori.index'))->assertDontSee('Riva Anna');
        $this->get(route('istruttori.index', ['stato' => 'non_attivi']))->assertSee('Riva Anna');
    }

    public function test_un_istruttore_con_ore_non_si_elimina_uno_senza_ore_si(): void
    {
        $conOre = $this->istruttore();
        $this->ore($conOre, '2026-03-02', '1', '20');
        $senzaOre = $this->istruttore();

        $this->actingAs($this->admin)
            ->delete(route('istruttori.destroy', $conOre))
            ->assertSessionHas('error');
        $this->assertModelExists($conOre);

        $this->delete(route('istruttori.destroy', $senzaOre))->assertRedirect(route('istruttori.index'));
        $this->assertModelMissing($senzaOre);
    }

    public function test_il_compenso_usa_la_tariffa_dell_istruttore_o_quella_indicata_e_resta_sulla_riga(): void
    {
        $istruttore = $this->istruttore(['tariffa_oraria' => '20.00']);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->admin)
            ->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-03-02', 'ore' => '1,5', 'evento_id' => $evento->id])
            ->assertSessionHasNoErrors();
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-03-09', 'ore' => '2', 'tariffa_oraria' => '25.50'])
            ->assertSessionHasNoErrors();

        $prima = $istruttore->ore()->whereDate('data', '2026-03-02')->sole();
        $seconda = $istruttore->ore()->whereDate('data', '2026-03-09')->sole();
        $this->assertSame('20.00', $prima->tariffa_oraria);
        $this->assertSame('30.00', $prima->compenso);
        $this->assertSame($evento->id, $prima->evento_id);
        $this->assertSame('25.50', $seconda->tariffa_oraria);
        $this->assertSame('51.00', $seconda->compenso);

        // Cambiare la tariffa dell'istruttore non riscrive le ore già registrate
        $istruttore->update(['tariffa_oraria' => '30.00']);
        $this->assertSame('30.00', $prima->fresh()->compenso);

        // Correggere le ore di una riga ricalcola il compenso con la tariffa della riga
        $this->put(route('istruttori.ore.update', [$istruttore, $prima]), ['data' => '2026-03-02', 'ore' => '2'])
            ->assertSessionHasNoErrors();
        $this->assertSame('20.00', $prima->fresh()->tariffa_oraria);
        $this->assertSame('40.00', $prima->fresh()->compenso);

        $this->delete(route('istruttori.ore.destroy', [$istruttore, $seconda]))->assertRedirect();
        $this->assertModelMissing($seconda);
    }

    public function test_validazione_delle_ore_e_dell_evento(): void
    {
        $istruttore = $this->istruttore();
        $eventoEstraneo = Evento::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);

        $this->actingAs($this->admin)
            ->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-03-02', 'ore' => '0'])
            ->assertSessionHasErrors('ore');
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-03-02', 'ore' => '1', 'evento_id' => $eventoEstraneo->id])
            ->assertSessionHasErrors('evento_id');
        // Più di due decimali: 0,001 ore diventerebbe 0,00 sulla riga
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-03-02', 'ore' => '0,001'])
            ->assertSessionHasErrors('ore');
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-03-02', 'ore' => '1', 'tariffa_oraria' => '10.005'])
            ->assertSessionHasErrors('tariffa_oraria');
        // Solo gli anni che la scheda sa mostrare
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '1999-12-31', 'ore' => '1'])
            ->assertSessionHasErrors('data');
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => (now()->year + 2).'-01-01', 'ore' => '1'])
            ->assertSessionHasErrors('data');

        $this->assertSame(0, OreIstruttore::allTenants()->count());

        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2000-01-01', 'ore' => '1,25'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('istruttori.show', ['istruttore' => $istruttore, 'anno' => 2000]));
        $this->assertSame('1.25', $istruttore->ore()->sole()->ore);
        $this->get(route('istruttori.show', ['istruttore' => $istruttore, 'anno' => 2000]))
            ->assertOk()
            ->assertViewHas('anno', 2000);
    }

    public function test_una_modifica_respinta_riapre_la_sua_riga_con_i_valori_inviati(): void
    {
        $istruttore = $this->istruttore(['tariffa_oraria' => '20.00']);
        $riga = $this->ore($istruttore, '2026-03-02', '1', '20');
        $scheda = route('istruttori.show', ['istruttore' => $istruttore, 'anno' => 2026]);

        $this->actingAs($this->admin)
            ->from($scheda)
            ->put(route('istruttori.ore.update', [$istruttore, $riga]), [
                '_riga' => $riga->id, 'data' => '2026-03-02', 'ore' => '3', 'tariffa_oraria' => '1000000', 'descrizione' => 'Valore inviato',
            ])
            ->assertRedirect($scheda)
            ->assertSessionHasErrors('tariffa_oraria');

        $html = $this->get($scheda)->assertOk()->getContent();
        // La riga respinta è aperta e mostra i valori inviati, non quelli salvati
        $this->assertMatchesRegularExpression('/class="collapse\s+show\s*" id="modificaOre-'.$riga->id.'"/', $html);
        $this->assertMatchesRegularExpression('/id="tariffa-'.$riga->id.'"[^>]*value="1000000"/', $html);
        $this->assertMatchesRegularExpression('/id="descrizione-'.$riga->id.'"[^>]*value="Valore inviato"/', $html);
        // Il modulo «Registra ore» resta vuoto
        $this->assertMatchesRegularExpression('/id="tariffa-nuova"[^>]*value=""/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="descrizione-nuova"[^>]*value="Valore inviato"/', $html);
        $this->assertSame('20.00', $riga->fresh()->tariffa_oraria);
    }

    public function test_una_riga_di_un_altro_istruttore_non_si_modifica_dal_percorso_sbagliato(): void
    {
        $a = $this->istruttore();
        $b = $this->istruttore();
        $rigaDiB = $this->ore($b, '2026-03-02', '1', '20');

        $this->actingAs($this->admin)
            ->delete(route('istruttori.ore.destroy', [$a, $rigaDiB]))
            ->assertNotFound();
        $this->assertModelExists($rigaDiB);
    }

    public function test_isolamento_fra_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $estraneo = Istruttore::factory()->create(['associazione_id' => $altra->id, 'nome' => 'Piero', 'cognome' => 'Estraneo']);
        $rigaEstranea = $this->ore($estraneo, now()->toDateString(), '3', '20');
        $this->istruttore(['nome' => 'Lucia', 'cognome' => 'Interna']);

        $this->actingAs($this->admin);
        $this->get(route('istruttori.index'))->assertOk()->assertSee('Interna Lucia')->assertDontSee('Estraneo');
        $this->get(route('istruttori.riepilogo'))->assertOk()->assertDontSee('Estraneo');
        $this->get(route('istruttori.show', $estraneo))->assertNotFound();
        $this->put(route('istruttori.update', $estraneo), ['nome' => 'X', 'cognome' => 'Y', 'tariffa_oraria' => '1'])->assertNotFound();
        $this->post(route('istruttori.ore.store', $estraneo), ['data' => '2026-03-02', 'ore' => '1'])->assertNotFound();
        $this->delete(route('istruttori.ore.destroy', [$estraneo, $rigaEstranea]))->assertNotFound();

        $csv = $this->get(route('istruttori.riepilogo.csv'))->streamedContent();
        $this->assertStringNotContainsString('Estraneo', $csv);
        $this->assertSame(1, OreIstruttore::allTenants()->count());
    }

    public function test_permessi_per_ruolo(): void
    {
        $istruttore = $this->istruttore();

        // L'operatore non ha il modulo: niente elenco, niente voce di menu
        $operatore = $this->staff(['operatore']);
        $this->actingAs($operatore)->get(route('istruttori.index'))->assertForbidden();
        $this->get(route('istruttori.riepilogo'))->assertForbidden();
        $this->get(route('dashboard'))->assertDontSee(route('istruttori.index'), false);

        // Il consigliere vede ma non modifica
        $consigliere = $this->staff(['consigliere']);
        $this->actingAs($consigliere)->get(route('istruttori.index'))->assertOk();
        $this->get(route('istruttori.riepilogo.csv'))->assertOk();
        $this->get(route('istruttori.create'))->assertForbidden();
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-03-02', 'ore' => '1'])->assertForbidden();
        $this->put(route('istruttori.soglie.update'), ['soglia_contributi' => '1', 'soglia_fiscale' => '2', 'percentuale_avviso' => '50'])->assertForbidden();

        // Il tesoriere registra le ore ma non elimina gli istruttori
        $tesoriere = $this->staff(['tesoriere']);
        $this->actingAs($tesoriere)
            ->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-03-02', 'ore' => '1'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->delete(route('istruttori.destroy', $istruttore))->assertForbidden();
        $this->get(route('dashboard'))->assertSee(route('istruttori.index'), false);

        // Chi registra le ore senza istruttori.delete non le elimina, né vede il pulsante
        $riga = $istruttore->ore()->sole();
        $eliminaRiga = route('istruttori.ore.destroy', [$istruttore, $riga]);
        foreach (['tesoriere', 'segretario'] as $ruolo) {
            $this->actingAs($this->staff([$ruolo]))
                ->delete($eliminaRiga)
                ->assertForbidden();
            $this->get(route('istruttori.show', ['istruttore' => $istruttore, 'anno' => 2026]))
                ->assertOk()
                ->assertSee('data-bs-target="#modificaOre-'.$riga->id.'"', false)
                ->assertDontSee('Eliminare questa riga del registro?');
        }
        $this->assertModelExists($riga);

        // L'amministratore sì
        $this->actingAs($this->admin)
            ->get(route('istruttori.show', ['istruttore' => $istruttore, 'anno' => 2026]))
            ->assertSee('Eliminare questa riga del registro?');
        $this->delete($eliminaRiga)->assertRedirect();
        $this->assertModelMissing($riga);
    }

    public function test_riepilogo_del_periodo_e_avvisi_sulle_soglie_dell_anno(): void
    {
        $vicino = $this->istruttore(['nome' => 'Vera', 'cognome' => 'Vicini']);
        $oltre = $this->istruttore(['nome' => 'Otto', 'cognome' => 'Oltre']);
        $tranquillo = $this->istruttore(['nome' => 'Tina', 'cognome' => 'Tranquilli']);

        // Vicini: 4.200 € nel 2026 (84% di 5.000), di cui 200 € a marzo
        $this->ore($vicino, '2026-01-15', '100', '40');
        $this->ore($vicino, '2026-03-10', '10', '20');
        // Oltre: 5.600 € nel 2026, nulla a marzo
        $this->ore($oltre, '2026-02-01', '140', '40');
        // Tranquilli: 300 € a marzo e un anno precedente che non conta
        $this->ore($tranquillo, '2026-03-31', '15', '20');
        $this->ore($tranquillo, '2025-12-31', '500', '40');

        $risposta = $this->actingAs($this->admin)
            ->get(route('istruttori.riepilogo', ['dal' => '2026-03-01', 'al' => '2026-03-31']))
            ->assertOk()
            ->assertSee('Vicino a soglia contributi')
            ->assertSee('Oltre soglia contributi');

        $righe = $risposta->viewData('righe')->keyBy(fn ($r) => $r['istruttore']->cognome);
        $this->assertSame(['Oltre', 'Tranquilli', 'Vicini'], $righe->keys()->all());
        $this->assertSame(10.0, $righe['Vicini']['ore']);
        $this->assertSame(200.0, $righe['Vicini']['compenso']);
        $this->assertSame(4200.0, $righe['Vicini']['totale_anno']);
        $this->assertSame([['contributi', 'vicino']], array_map(fn ($a) => [$a['chiave'], $a['stato']], $righe['Vicini']['avvisi']));
        $this->assertSame(0.0, $righe['Oltre']['compenso']);
        $this->assertSame([['contributi', 'oltre']], array_map(fn ($a) => [$a['chiave'], $a['stato']], $righe['Oltre']['avvisi']));
        $this->assertSame(300.0, $righe['Tranquilli']['totale_anno']);
        $this->assertSame([], $righe['Tranquilli']['avvisi']);
        $this->assertSame(25.0, $risposta->viewData('totaleOre'));
        $this->assertSame(500.0, $risposta->viewData('totaleCompenso'));

        // Date non valide o invertite: torna l'anno in corso
        $riepilogo = $this->get(route('istruttori.riepilogo', ['dal' => '2026-02-30', 'al' => 'ieri']))->viewData('riepilogo');
        $this->assertSame(now()->startOfYear()->toDateString(), $riepilogo->dal->toDateString());
        $this->assertSame(now()->endOfYear()->toDateString(), $riepilogo->al->toDateString());
        $riepilogo = $this->get(route('istruttori.riepilogo', ['dal' => '2026-05-01', 'al' => '2026-04-01']))->viewData('riepilogo');
        $this->assertSame(now()->startOfYear()->toDateString(), $riepilogo->dal->toDateString());
    }

    public function test_le_soglie_si_modificano_e_valgono_per_l_associazione(): void
    {
        $istruttore = $this->istruttore(['cognome' => 'Soglia']);
        $this->ore($istruttore, now()->toDateString(), '10', '100'); // 1.000 €

        $impostazioni = CompensiIstruttoriSettings::per($this->associazione);
        $this->assertSame(5000.0, $impostazioni->soglia_contributi);
        $this->assertSame(15000.0, $impostazioni->soglia_fiscale);
        $this->assertSame(80, $impostazioni->percentuale_avviso);

        $this->actingAs($this->admin)
            ->put(route('istruttori.soglie.update'), ['soglia_contributi' => '800', 'soglia_fiscale' => '1500,50', 'percentuale_avviso' => '50'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $impostazioni = CompensiIstruttoriSettings::per($this->associazione->fresh());
        $this->assertSame(800.0, $impostazioni->soglia_contributi);
        $this->assertSame(1500.5, $impostazioni->soglia_fiscale);
        $this->assertSame(50, $impostazioni->percentuale_avviso);

        // 1.000 €: oltre la soglia contributi, vicino (oltre il 50%) a quella fiscale
        $righe = $this->get(route('istruttori.riepilogo'))->viewData('righe');
        $this->assertSame([['fiscale', 'vicino'], ['contributi', 'oltre']], array_map(fn ($a) => [$a['chiave'], $a['stato']], $righe->first()['avvisi']));

        // Superata la soglia più alta, le più basse non si ripetono; una soglia a zero non avvisa
        $this->put(route('istruttori.soglie.update'), ['soglia_contributi' => '0', 'soglia_fiscale' => '900', 'percentuale_avviso' => '50']);
        $righe = $this->get(route('istruttori.riepilogo'))->viewData('righe');
        $this->assertSame([['fiscale', 'oltre']], array_map(fn ($a) => [$a['chiave'], $a['stato']], $righe->first()['avvisi']));
        $this->put(route('istruttori.soglie.update'), ['soglia_contributi' => '600', 'soglia_fiscale' => '900', 'percentuale_avviso' => '50']);
        $righe = $this->get(route('istruttori.riepilogo'))->viewData('righe');
        $this->assertSame([['fiscale', 'oltre']], array_map(fn ($a) => [$a['chiave'], $a['stato']], $righe->first()['avvisi']));

        // Un'altra associazione resta sui valori predefiniti
        $this->assertSame(5000.0, CompensiIstruttoriSettings::per(Associazione::factory()->create())->soglia_contributi);

        $this->put(route('istruttori.soglie.update'), ['soglia_contributi' => '-1', 'soglia_fiscale' => '800', 'percentuale_avviso' => '150'])
            ->assertSessionHasErrors(['soglia_contributi', 'percentuale_avviso']);
    }

    public function test_export_csv_del_riepilogo(): void
    {
        // La qualifica contiene una barra inversa prima delle virgolette: con
        // l'escape predefinito di fputcsv un parser standard vedrebbe una cella in più
        $istruttore = $this->istruttore(['nome' => 'Carla', 'cognome' => '=Formula', 'codice_fiscale' => 'FRMCRL80A41H501U', 'qualifica' => 'x\\";=1+1;"', 'disciplina' => 'Yoga']);
        $this->ore($istruttore, '2026-05-04', '1.5', '20');
        $this->ore($istruttore, '2026-05-11', '2', '20');
        $this->ore($istruttore, '2026-09-01', '200', '20'); // fuori periodo, conta nel totale dell'anno

        $risposta = $this->actingAs($this->admin)
            ->get(route('istruttori.riepilogo.csv', ['dal' => '2026-05-01', 'al' => '2026-05-31']))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertDownload('compensi-istruttori-2026-05-01-2026-05-31.csv');

        $righe = array_map(fn ($r) => str_getcsv($r, ';', '"', ''), array_filter(explode("\n", ltrim($risposta->streamedContent(), "\xEF\xBB\xBF"))));
        $this->assertSame(['Cognome', 'Nome', 'Codice fiscale', 'Qualifica', 'Disciplina', 'Ore nel periodo', 'Compenso nel periodo', 'Totale anno 2026', 'Avvisi soglie'], $righe[0]);
        // Formula injection neutralizzata, importi con la virgola
        $this->assertSame(["'=Formula", 'Carla', 'FRMCRL80A41H501U', 'x\\";=1+1;"', 'Yoga', '3,50', '70,00', '4070,00', 'Vicino a soglia contributi'], $righe[1]);
        $this->assertCount(2, $righe);
    }
}
