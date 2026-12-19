<?php

namespace Tests\Feature\Carnet;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetIngresso;
use App\Models\Evento;
use App\Models\Socio;
use App\Models\Utente;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Tessere\TessereTestCase;

/**
 * Carnet nella scheda socio, nel form degli eventi e in bacheca (issue #102).
 */
class CarnetGestioneTest extends TessereTestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->asd()->create();
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $this->admin = $this->creaAdmin($this->associazione);
    }

    /** @param  array<string, mixed>  $attributi */
    private function carnet(array $attributi = []): Carnet
    {
        return Carnet::create(array_merge([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio->id,
            'ingressi_totali' => 10,
        ], $attributi));
    }

    public function test_aggiunta_di_un_carnet_dalla_scheda_socio(): void
    {
        $serie = (string) Str::uuid();
        Evento::factory()->create(['associazione_id' => $this->associazione->id, 'serie_id' => $serie, 'titolo' => 'Yoga del martedì']);

        $this->actingAs($this->admin)->post(route('soci.carnet.store', $this->socio), [
            'ingressi_totali' => 10,
            'ingressi_usati' => 3,
            'data_scadenza' => '2027-06-30',
            'serie_id' => $serie,
            'note' => 'Cartaceo',
        ])->assertRedirect(route('soci.show', ['socio' => $this->socio, 'tab' => 'carnet']))->assertSessionHasNoErrors();

        $carnet = Carnet::withoutGlobalScopes()->sole();
        $this->assertSame([10, 3, '2027-06-30', $serie, $this->admin->id], [
            $carnet->ingressi_totali, $carnet->ingressi_usati, $carnet->data_scadenza?->toDateString(), $carnet->serie_id, $carnet->creato_da,
        ]);

        $this->actingAs($this->admin)->get(route('soci.show', ['socio' => $this->socio, 'tab' => 'carnet']))
            ->assertOk()
            ->assertSee('Carnet di ingressi')
            ->assertSee('Serie: Yoga del martedì', false);
    }

    public function test_validazione_del_carnet(): void
    {
        $altraAssociazione = Associazione::factory()->create();
        $serieAltrui = (string) Str::uuid();
        Evento::factory()->create(['associazione_id' => $altraAssociazione->id, 'serie_id' => $serieAltrui]);

        $this->actingAs($this->admin)->post(route('soci.carnet.store', $this->socio), ['ingressi_totali' => 0])
            ->assertSessionHasErrors('ingressi_totali');
        $this->actingAs($this->admin)->post(route('soci.carnet.store', $this->socio), ['ingressi_totali' => 5, 'ingressi_usati' => 6])
            ->assertSessionHasErrors('ingressi_usati');
        $this->actingAs($this->admin)->post(route('soci.carnet.store', $this->socio), ['ingressi_totali' => 5, 'serie_id' => $serieAltrui])
            ->assertSessionHasErrors('serie_id');

        $this->assertSame(0, Carnet::withoutGlobalScopes()->count());
    }

    public function test_modifica_senza_scendere_sotto_gli_ingressi_usati(): void
    {
        $carnet = $this->carnet(['ingressi_usati' => 4]);

        $this->actingAs($this->admin)->put(route('soci.carnet.update', [$this->socio, $carnet]), ['ingressi_totali' => 3])
            ->assertSessionHasErrors('ingressi_totali');

        // Gli ingressi usati non si riscrivono dalla modifica
        $this->actingAs($this->admin)->put(route('soci.carnet.update', [$this->socio, $carnet]), [
            'ingressi_totali' => 20, 'ingressi_usati' => 0, 'data_scadenza' => '2027-01-31', 'note' => 'Rinnovato',
        ])->assertSessionHasNoErrors();

        $carnet->refresh();
        $this->assertSame([20, 4, '2027-01-31', 'Rinnovato'], [$carnet->ingressi_totali, $carnet->ingressi_usati, $carnet->data_scadenza?->toDateString(), $carnet->note]);
    }

    public function test_si_elimina_solo_un_carnet_senza_ingressi_registrati(): void
    {
        $usato = $this->carnet();
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        CarnetIngresso::create([
            'associazione_id' => $this->associazione->id, 'carnet_id' => $usato->id, 'evento_id' => $evento->id,
            'socio_id' => $this->socio->id, 'usato_at' => now(),
        ]);
        $nuovo = $this->carnet(['ingressi_usati' => 2]);

        $this->actingAs($this->admin)->delete(route('soci.carnet.destroy', [$this->socio, $usato]))
            ->assertRedirect()->assertSessionHas('error');
        $this->assertNotNull($usato->fresh());

        $this->actingAs($this->admin)->delete(route('soci.carnet.destroy', [$this->socio, $nuovo]))
            ->assertRedirect()->assertSessionHas('success');
        $this->assertNull($nuovo->fresh());
    }

    /**
     * Il controllo degli ingressi e l'eliminazione avvengono nella stessa
     * transazione, dopo aver riletto il carnet con il lock che prende anche
     * il check-in: un ingresso registrato nel frattempo fa restare il carnet.
     */
    public function test_l_eliminazione_controlla_gli_ingressi_sotto_il_lock_del_carnet(): void
    {
        $carnet = $this->carnet();
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $livelli = [];

        DB::listen(function (QueryExecuted $query) use (&$livelli, $carnet, $evento): void {
            $sql = strtolower($query->sql);
            if (str_starts_with($sql, 'select') && str_contains($sql, 'from "carnet"') && in_array($carnet->id, $query->bindings, true)) {
                $livelli['rilettura'][] = DB::transactionLevel();
                // Check-in che arriva subito prima del lock
                if (count($livelli['rilettura']) === 2 && CarnetIngresso::withoutGlobalScopes()->doesntExist()) {
                    CarnetIngresso::create([
                        'associazione_id' => $this->associazione->id, 'carnet_id' => $carnet->id, 'evento_id' => $evento->id,
                        'socio_id' => $this->socio->id, 'usato_at' => now(),
                    ]);
                }
            }
            if (str_contains($sql, 'from "carnet_ingressi"')) {
                $livelli['controllo'][] = DB::transactionLevel();
            }
        });

        $this->actingAs($this->admin)->delete(route('soci.carnet.destroy', [$this->socio, $carnet]))
            ->assertRedirect()->assertSessionHas('error');

        $this->assertNotNull($carnet->fresh());
        // Binding della rotta fuori dalla transazione, rilettura e controllo dentro
        $this->assertGreaterThan($livelli['rilettura'][0], $livelli['rilettura'][1]);
        $this->assertSame($livelli['rilettura'][1], $livelli['controllo'][0]);
    }

    /**
     * La serie del carnet resta selezionata nella modifica anche quando i suoi
     * eventi sono stati eliminati: salvare le note non toglie la restrizione.
     */
    public function test_la_modifica_conserva_la_serie_con_gli_eventi_eliminati(): void
    {
        $serie = (string) Str::uuid();
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'serie_id' => $serie, 'titolo' => 'Pilates del giovedì']);
        $carnet = $this->carnet(['serie_id' => $serie]);
        $evento->delete();

        $pagina = $this->actingAs($this->admin)->get(route('soci.show', ['socio' => $this->socio, 'tab' => 'carnet']))
            ->assertOk()
            ->assertSee('Serie: Pilates del giovedì (eventi non più in calendario)', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/<option value="'.$serie.'"\s+selected/', (string) $pagina);

        $this->actingAs($this->admin)->put(route('soci.carnet.update', [$this->socio, $carnet]), [
            'ingressi_totali' => 10, 'serie_id' => $serie, 'note' => 'Solo le note',
        ])->assertSessionHasNoErrors();
        $this->assertSame([$serie, 'Solo le note'], [$carnet->fresh()->serie_id, $carnet->fresh()->note]);

        // Un'altra serie senza eventi resta rifiutata
        $this->actingAs($this->admin)->put(route('soci.carnet.update', [$this->socio, $carnet]), [
            'ingressi_totali' => 10, 'serie_id' => (string) Str::uuid(),
        ])->assertSessionHasErrors('serie_id');
        $this->assertSame($serie, $carnet->fresh()->serie_id);
    }

    public function test_permessi_e_isolamento_del_tenant(): void
    {
        $carnet = $this->carnet();

        // Senza soci.update (addetto al check-in): niente gestione dei carnet
        $addetto = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $addetto->syncRoles(['addetto_checkin']);
        $this->actingAs($addetto)->post(route('soci.carnet.store', $this->socio), ['ingressi_totali' => 10])->assertForbidden();
        $this->actingAs($addetto)->delete(route('soci.carnet.destroy', [$this->socio, $carnet]))->assertForbidden();

        // Admin di un'altra associazione: il carnet non esiste
        $altroAdmin = $this->creaAdmin(Associazione::factory()->create());
        $this->actingAs($altroAdmin)->put(route('soci.carnet.update', [$this->socio, $carnet]), ['ingressi_totali' => 50])->assertNotFound();

        // Carnet di un altro socio sotto l'URL di questo socio
        $altroSocio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->admin)->delete(route('soci.carnet.destroy', [$altroSocio, $carnet]))->assertNotFound();

        $this->assertSame(10, $carnet->fresh()->ingressi_totali);
    }

    public function test_carnet_in_esaurimento_in_scheda_e_in_bacheca(): void
    {
        $this->carnet(['ingressi_totali' => 10, 'ingressi_usati' => 8]);
        // Scaduto o con molti ingressi: non in esaurimento
        $altro = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'cognome' => 'Scadutissimo']);
        Carnet::create(['associazione_id' => $this->associazione->id, 'socio_id' => $altro->id, 'ingressi_totali' => 10, 'ingressi_usati' => 9, 'data_scadenza' => now()->subDay()->toDateString()]);

        $this->assertSame([$this->socio->id], Carnet::withoutGlobalScopes()->inEsaurimento()->pluck('socio_id')->all());

        $this->actingAs($this->admin)->get(route('soci.show', $this->socio))
            ->assertOk()->assertSee('Carnet in esaurimento');

        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('widget:carnet-in-esaurimento', false)
            ->assertSee(route('soci.show', ['socio' => $this->socio, 'tab' => 'carnet']), false)
            ->assertDontSee(route('soci.show', ['socio' => $altro, 'tab' => 'carnet']), false);

        // Rinnovato con un carnet nuovo: sparisce dalla lista
        $this->carnet(['ingressi_totali' => 10]);
        $this->assertSame([], Carnet::withoutGlobalScopes()->inEsaurimento()->pluck('socio_id')->all());
        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertOk()->assertDontSee('widget:carnet-in-esaurimento', false);
    }

    public function test_il_flag_dell_evento_si_salva_dal_form_e_dalla_serie(): void
    {
        $this->actingAs($this->admin)->post(route('eventi.store'), [
            'titolo' => 'Pilates',
            'data_evento' => now()->addWeek()->format('Y-m-d H:i'),
            'richiede_carnet' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(Evento::withoutGlobalScopes()->where('titolo', 'Pilates')->sole()->richiede_carnet);

        // In modifica, senza il campo il valore resta com'è
        $evento = Evento::withoutGlobalScopes()->where('titolo', 'Pilates')->sole();
        $this->actingAs($this->admin)->put(route('eventi.update', $evento), [
            'titolo' => 'Pilates base',
            'data_evento' => now()->addWeek()->format('Y-m-d H:i'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue($evento->fresh()->richiede_carnet);

        // Modifica della serie: il flag passa a tutte le occorrenze
        $serie = (string) Str::uuid();
        $occorrenze = Evento::factory()->count(2)->create(['associazione_id' => $this->associazione->id, 'serie_id' => $serie]);
        $this->actingAs($this->admin)->put(route('eventi.serie.update', $occorrenze->first()), [
            'titolo' => 'Corso',
            'stato_pubblicazione' => Evento::STATO_BOZZA,
            'prezzo' => '0',
            'iscrizioni_aperte' => '1',
            'richiede_approvazione' => '0',
            'solo_soci' => '0',
            'richiede_carnet' => '1',
        ])->assertSessionHasNoErrors();
        foreach ($occorrenze as $occorrenza) {
            $this->assertTrue($occorrenza->fresh()->richiede_carnet);
        }
    }
}
