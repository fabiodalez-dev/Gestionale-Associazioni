<?php

namespace Tests\Feature\Asd;

use App\Models\AffiliazioneSportiva;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — casi limite dei form del tesseramento sportivo e della
 * qualifica: array al posto di un valore, "0", stringhe vuote, valori di
 * un'altra associazione. Errore di validazione, mai un errore 500, e il
 * form riaperto dopo l'errore non si rompe.
 */
class TesseramentoInputTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-10-15 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function affiliazione(Associazione $associazione): AffiliazioneSportiva
    {
        return AffiliazioneSportiva::query()->withoutGlobalScopes()->create([
            'associazione_id' => $associazione->id,
            'tipo' => 'eps',
            'nome' => 'Centro Sportivo Italiano',
            'sigla' => 'CSI',
            'attiva' => true,
        ]);
    }

    private function scheda(): string
    {
        return route('soci.show', ['socio' => $this->socio, 'tab' => 'sport']);
    }

    public function test_array_nei_campi_e_un_errore_di_validazione_e_la_scheda_si_riapre(): void
    {
        $this->from($this->scheda())->post(route('soci.tesseramenti-sportivi.store', $this->socio), [
            '_form' => 'tesseramento_sportivo',
            'affiliazione_id' => ['x'],
            'ente_nome' => ['UISP'],
            'numero_tessera' => ['U-1'],
            'disciplina' => ['Nuoto'],
            'qualifica_sportiva' => ['atleta'],
            'agonista' => ['1'],
            'stagione' => ['2026'],
            'data_inizio' => ['2026-09-01'],
            'data_scadenza' => ['2027-08-31'],
            'note' => ['nota'],
        ])->assertRedirect($this->scheda())->assertSessionHasErrors([
            'affiliazione_id', 'ente_nome', 'numero_tessera', 'disciplina', 'qualifica_sportiva',
            'agonista', 'stagione', 'data_inizio', 'data_scadenza', 'note',
        ]);

        // Il form riaperto con i valori inviati non prova a stampare gli array
        $this->get($this->scheda())->assertOk()->assertSee('id="ts-nuovo-ente"', false);
        $this->assertSame(0, TesseramentoSportivo::query()->count());
    }

    public function test_zero_e_stringhe_vuote(): void
    {
        // "0" è un numero di tessera e una disciplina validi e resta visibile
        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), [
            'affiliazione_id' => '',
            'ente_nome' => 'UISP',
            'numero_tessera' => '0',
            'disciplina' => '0',
            'qualifica_sportiva' => 'atleta',
            'stagione' => '2026',
            'data_inizio' => '',
            'data_scadenza' => '',
            'note' => '',
        ])->assertSessionHasNoErrors();

        $tesseramento = TesseramentoSportivo::query()->sole();
        $this->assertSame('0', $tesseramento->numero_tessera);
        $this->assertSame('0', $tesseramento->disciplina);
        $this->assertNull($tesseramento->affiliazione_id);
        $this->assertNull($tesseramento->data_inizio);
        $this->get($this->scheda())->assertOk()->assertSeeHtml('<td>0</td>');

        // Ente "0" scritto a mano: è un nome, non un valore vuoto
        $this->put(route('soci.tesseramenti-sportivi.update', [$this->socio, $tesseramento]), [
            'ente_nome' => '0', 'qualifica_sportiva' => 'atleta', 'stagione' => '2026',
        ])->assertSessionHasNoErrors();
        $this->assertSame('0', $tesseramento->fresh()->ente_nome);

        // Affiliazione, stagione e qualifica "0", ente vuoto o di soli spazi
        $this->from($this->scheda())->post(route('soci.tesseramenti-sportivi.store', $this->socio), [
            'affiliazione_id' => '0',
            'ente_nome' => '   ',
            'qualifica_sportiva' => '0',
            'stagione' => '0',
        ])->assertSessionHasErrors(['affiliazione_id', 'qualifica_sportiva', 'stagione']);

        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), [
            'affiliazione_id' => '',
            'ente_nome' => '   ',
            'qualifica_sportiva' => '',
            'stagione' => '',
        ])->assertSessionHasErrors(['ente_nome', 'qualifica_sportiva', 'stagione']);

        $this->assertSame(1, TesseramentoSportivo::query()->count());
    }

    public function test_affiliazione_di_un_altra_associazione_rifiutata(): void
    {
        $altrui = $this->affiliazione(Associazione::factory()->create());
        $propria = $this->affiliazione($this->associazione);
        $dati = ['qualifica_sportiva' => 'atleta', 'stagione' => 2026];

        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), $dati + ['affiliazione_id' => $altrui->id])
            ->assertSessionHasErrors('affiliazione_id');

        // Anche per il super admin che lavora sull'associazione
        $superAdmin = Utente::factory()->superAdmin()->create();
        $this->flushSession();
        $this->actingAs($superAdmin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), $dati + ['affiliazione_id' => $altrui->id])
            ->assertSessionHasErrors('affiliazione_id');
        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), $dati + ['affiliazione_id' => $propria->id])
            ->assertSessionHasNoErrors();

        $this->assertSame([$propria->id], TesseramentoSportivo::query()->withoutGlobalScopes()->pluck('affiliazione_id')->all());
    }

    public function test_qualifica_del_socio_casi_limite(): void
    {
        $dati = [
            'numero_socio' => $this->socio->numero_socio,
            'nome' => $this->socio->nome,
            'cognome' => $this->socio->cognome,
            'email' => $this->socio->email,
            'data_iscrizione' => $this->socio->data_iscrizione->toDateString(),
            'stato' => $this->socio->stato,
            'privacy_consenso' => '1',
        ];
        $modifica = route('soci.edit', $this->socio);

        foreach ([['tesserato'], '0', '', 'Tesserato'] as $valore) {
            $this->from($modifica)->put(route('soci.update', $this->socio), $dati + ['qualifica' => $valore])
                ->assertRedirect($modifica)
                ->assertSessionHasErrors('qualifica');
            // Il form riaperto con il valore rifiutato si mostra
            $this->get($modifica)->assertOk()->assertSee('name="qualifica"', false);
        }

        $this->assertSame(Socio::QUALIFICA_SOCIO, $this->socio->fresh()->qualifica);
    }
}
