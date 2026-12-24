<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\CompensoIstruttore;
use App\Models\Istruttore;
use App\Models\Utente;
use App\Support\RuoliAssociazione;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 4 — modulo permessi "Istruttori e compensi": tesoriere
 * vcud, segretario in lettura, niente a operatore, responsabile di sede,
 * consigliere e volontario. Menu "Sport" e rotte con la modalità spenta.
 */
class PermessiIstruttoriTest extends TestCase
{
    use DatiIstruttori;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-20 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_matrice_dei_permessi(): void
    {
        $this->assertSame('Istruttori, docenti e compensi', RuoliAssociazione::MODULI['istruttori']);
        $attesi = [
            'admin_associazione' => ['istruttori.view', 'istruttori.create', 'istruttori.update', 'istruttori.delete'],
            'presidente' => ['istruttori.view', 'istruttori.create', 'istruttori.update', 'istruttori.delete'],
            'vicepresidente' => ['istruttori.view', 'istruttori.create', 'istruttori.update'],
            'tesoriere' => ['istruttori.view', 'istruttori.create', 'istruttori.update', 'istruttori.delete'],
            'segretario' => ['istruttori.view'],
            'operatore' => [],
            'responsabile_sede' => [],
            'consigliere' => [],
            'volontario' => [],
            'addetto_checkin' => [],
        ];
        foreach ($attesi as $ruolo => $permessi) {
            $this->assertSame(
                $permessi,
                array_values(array_filter(RuoliAssociazione::permessi($ruolo), fn (string $p) => str_starts_with($p, 'istruttori.'))),
                $ruolo,
            );
        }
        $this->assertContains('istruttori.delete', RuoliAssociazione::tuttiIPermessi());
    }

    public function test_tesoriere_gestisce_segretario_legge_gli_altri_no(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $compenso = CompensoIstruttore::query()->create([
            'associazione_id' => $this->associazione->id, 'istruttore_id' => $istruttore->id,
            'periodo_dal' => '2026-10-01', 'periodo_al' => '2026-10-31', 'importo_totale' => 10,
        ]);
        $nuovo = ['cognome' => 'Nuovo', 'nome' => 'Istruttore', 'tipo_rapporto' => 'altro', 'tipo_compenso' => Istruttore::COMPENSO_NESSUNO, 'attivo' => '1'];

        $tesoriere = $this->utenteCon('tesoriere', $this->associazione);
        $this->entraCome($tesoriere)->get('/dashboard')->assertOk()
            ->assertSee(route('istruttori.index'), false)
            ->assertSee(route('compensi-istruttori.index'), false);
        $this->get(route('istruttori.index'))->assertOk()->assertSee('Nuovo istruttore');
        $this->post(route('istruttori.store'), $nuovo)->assertSessionHasNoErrors();
        $this->get(route('compensi-istruttori.show', $compenso))->assertOk()->assertSee('Registra il pagamento');

        $segretario = $this->utenteCon('segretario', $this->associazione);
        $this->entraCome($segretario)->get('/dashboard')->assertOk()->assertSee(route('istruttori.index'), false);
        $this->get(route('istruttori.index'))->assertOk()->assertDontSee('Nuovo istruttore');
        $this->get(route('istruttori.show', $istruttore))->assertOk()
            ->assertDontSee('Assegna un corso')
            ->assertDontSee('Calcola il compenso')
            ->assertDontSee('Aggiungi ore');
        $this->get(route('compensi-istruttori.index'))->assertOk();
        $this->get(route('compensi-istruttori.export'))->assertOk();
        $this->get(route('compensi-istruttori.show', $compenso))->assertOk()->assertDontSee('Registra il pagamento');
        $this->post(route('istruttori.store'), $nuovo)->assertForbidden();
        $this->post(route('istruttori.ore.store', $istruttore), ['data' => '2026-11-01', 'ore' => 1])->assertForbidden();
        $this->post(route('istruttori.compensi.store', $istruttore), ['periodo_dal' => '2026-11-01', 'periodo_al' => '2026-11-30'])->assertForbidden();
        $this->post(route('compensi-istruttori.pagamento', $compenso), ['data_pagamento' => '2026-11-20'])->assertForbidden();
        $this->delete(route('compensi-istruttori.destroy', $compenso))->assertForbidden();

        foreach (['operatore', 'responsabile_sede', 'consigliere'] as $ruolo) {
            $utente = $this->utenteCon($ruolo, $this->associazione);
            $this->entraCome($utente)->get('/dashboard')->assertOk()
                ->assertDontSee(route('istruttori.index'), false)
                ->assertDontSee(route('compensi-istruttori.index'), false);
            $this->get(route('istruttori.index'))->assertForbidden();
            $this->get(route('istruttori.show', $istruttore))->assertForbidden();
            $this->get(route('compensi-istruttori.index'))->assertForbidden();
            $this->get(route('compensi-istruttori.export'))->assertForbidden();
            $this->get(route('compensi-istruttori.show', $compenso))->assertForbidden();
        }

        $this->assertSame(2, Istruttore::query()->withoutGlobalScopes()->count());
        $this->assertNull($compenso->fresh()->data_pagamento);
    }

    public function test_modalita_spenta_rotte_404_e_niente_menu(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $admin = $this->utenteCon('admin_associazione', $this->associazione);

        $this->entraCome($admin)->get('/dashboard')->assertOk()
            ->assertDontSee(route('istruttori.index'), false)
            ->assertDontSee('Compensi istruttori');
        $this->get(route('istruttori.index'))->assertNotFound();
        $this->get(route('istruttori.show', $istruttore))->assertNotFound();
        $this->get(route('compensi-istruttori.index'))->assertNotFound();
        $this->post(route('istruttori.store'), ['cognome' => 'X', 'nome' => 'Y'])->assertNotFound();

        // La prima nota resta com'era: nessuna categoria dei compensi
        $this->get(route('prima-nota.index'))->assertOk()->assertDontSee('Compensi istruttori');
    }

    public function test_super_admin_vede_gli_istruttori_del_tenant(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $super = Utente::factory()->superAdmin()->create();

        $this->actingAs($super)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('istruttori.show', $istruttore))->assertOk();
    }
}
