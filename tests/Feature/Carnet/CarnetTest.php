<?php

namespace Tests\Feature\Carnet;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetIngresso;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Carnet\CarnetCheckinService;
use App\Services\Tessere\SocioNonAmmessoException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Tessere\TessereTestCase;

/**
 * Carnet di ingressi a scalare (issue #102): al check-in con la tessera di
 * un evento che richiede un carnet si scala un ingresso, una sola volta per
 * socio e per evento; senza carnet valido il socio non entra.
 */
class CarnetTest extends TessereTestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    private Tessera $tessera;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->asd()->create();
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $this->tessera = Tessera::factory()->create(['socio_id' => $this->socio->id, 'associazione_id' => $this->associazione->id]);
        $this->admin = $this->creaAdmin($this->associazione);
    }

    private function evento(bool $richiedeCarnet = true, ?string $serieId = null): Evento
    {
        return Evento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'richiede_carnet' => $richiedeCarnet,
            'serie_id' => $serieId,
        ]);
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

    private function checkin(Evento $evento, ?Utente $operatore = null): TestResponse
    {
        return $this->actingAs($operatore ?? $this->admin)
            ->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'tessera_id' => $this->tessera->id]);
    }

    private function presente(Evento $evento): bool
    {
        return EventoPartecipante::withoutGlobalScopes()
            ->where('evento_id', $evento->id)
            ->where('socio_id', $this->socio->id)
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->exists();
    }

    public function test_evento_senza_carnet_non_scala_niente(): void
    {
        $carnet = $this->carnet();

        $this->checkin($this->evento(false))->assertOk()
            ->assertJson(['success' => true, 'message' => 'Check-in effettuato con successo.'])
            ->assertJsonMissingPath('carnet');

        $this->assertSame(0, $carnet->fresh()->ingressi_usati);
        $this->assertSame(0, CarnetIngresso::withoutGlobalScopes()->count());
    }

    public function test_il_check_in_scala_un_ingresso_e_mostra_quanti_ne_restano(): void
    {
        $carnet = $this->carnet();
        $evento = $this->evento();

        $this->checkin($evento)->assertOk()->assertJson([
            'success' => true,
            'already_checked_in' => false,
            'message' => 'Check-in effettuato con successo. Carnet: restano 9 ingressi su 10.',
            'carnet' => ['scalato' => true, 'ingressi_rimasti' => 9, 'ingressi_totali' => 10, 'data_scadenza' => null],
        ]);

        $this->assertSame(1, $carnet->fresh()->ingressi_usati);
        $ingresso = CarnetIngresso::withoutGlobalScopes()->sole();
        $this->assertSame($carnet->id, $ingresso->carnet_id);
        $this->assertSame($evento->id, $ingresso->evento_id);
        $this->assertSame($this->admin->id, $ingresso->operatore_id);
        $this->assertTrue($this->presente($evento));
    }

    public function test_un_secondo_check_in_allo_stesso_evento_non_scala(): void
    {
        $carnet = $this->carnet(['ingressi_totali' => 5]);
        $evento = $this->evento();

        $this->checkin($evento)->assertOk();
        $this->checkin($evento)->assertOk()->assertJson(['already_checked_in' => true]);
        $this->assertSame(1, $carnet->fresh()->ingressi_usati);

        // Partecipazione tolta e socio di nuovo all'ingresso: rientra senza
        // scalare un secondo ingresso per lo stesso evento
        EventoPartecipante::withoutGlobalScopes()->where('evento_id', $evento->id)
            ->update(['stato_partecipazione' => EventoPartecipante::STATO_NON_PARTECIPA]);

        $this->checkin($evento)->assertOk()->assertJson([
            'already_checked_in' => false,
            'message' => 'Check-in effettuato con successo. Carnet già scalato per questo evento: restano 4 ingressi su 5.',
            'carnet' => ['scalato' => false, 'ingressi_rimasti' => 4],
        ]);
        $this->assertSame(1, $carnet->fresh()->ingressi_usati);
        $this->assertSame(1, CarnetIngresso::withoutGlobalScopes()->count());
    }

    public function test_senza_carnet_il_socio_non_entra_e_non_resta_scritto_niente(): void
    {
        $evento = $this->evento();

        $this->checkin($evento)->assertStatus(400)
            ->assertJson(['success' => false, 'code' => 'carnet_non_valido', 'error' => 'Serve un carnet: il socio non ne ha.']);

        $this->assertFalse($this->presente($evento));
        $this->assertSame(0, EventoPartecipante::withoutGlobalScopes()->count());
    }

    public function test_carnet_esaurito_o_scaduto_viene_rifiutato(): void
    {
        $evento = $this->evento();
        $esaurito = $this->carnet(['ingressi_totali' => 3, 'ingressi_usati' => 3]);

        $this->checkin($evento)->assertStatus(400)
            ->assertJson(['code' => 'carnet_non_valido', 'error' => 'Carnet esaurito: nessun ingresso rimasto.']);

        $esaurito->delete();
        $scaduto = $this->carnet(['data_scadenza' => now()->subDay()->toDateString()]);
        $this->checkin($evento)->assertStatus(400)->assertJson(['error' => 'Carnet scaduto.']);

        $this->carnet(['ingressi_totali' => 2, 'ingressi_usati' => 2]);
        $this->checkin($evento)->assertStatus(400)->assertJson(['error' => 'Carnet esaurito o scaduto.']);
        $this->assertSame(0, $scaduto->fresh()->ingressi_usati);

        // Vale fino a tutto il giorno di scadenza
        $oggi = $this->carnet(['ingressi_totali' => 1, 'data_scadenza' => now()->toDateString()]);
        $this->checkin($evento)->assertOk()->assertJson(['message' => 'Check-in effettuato con successo. Carnet: nessun ingresso rimasto.']);
        $this->assertSame(1, $oggi->fresh()->ingressi_usati);
        $this->assertTrue($oggi->fresh()->isEsaurito());
    }

    public function test_il_carnet_di_una_serie_vale_solo_per_i_suoi_eventi(): void
    {
        $serieCorso = (string) Str::uuid();
        $altraSerie = (string) Str::uuid();
        $carnetCorso = $this->carnet(['serie_id' => $serieCorso]);

        $this->checkin($this->evento(true, $altraSerie))->assertStatus(400)
            ->assertJson(['error' => 'Serve un carnet: quelli del socio valgono per un\'altra serie di eventi.']);
        $this->checkin($this->evento(true, null))->assertStatus(400);

        $this->checkin($this->evento(true, $serieCorso))->assertOk()->assertJson(['carnet' => ['ingressi_rimasti' => 9]]);
        $this->assertSame(1, $carnetCorso->fresh()->ingressi_usati);

        // Un carnet senza serie vale per tutti gli eventi con carnet
        $generico = $this->carnet();
        $this->checkin($this->evento(true, $altraSerie))->assertOk();
        $this->assertSame(1, $generico->fresh()->ingressi_usati);
        $this->assertSame(1, $carnetCorso->fresh()->ingressi_usati);
    }

    public function test_si_scala_prima_il_carnet_che_scade_prima(): void
    {
        $senzaScadenza = $this->carnet();
        $tardi = $this->carnet(['data_scadenza' => now()->addMonths(3)->toDateString()]);
        $presto = $this->carnet(['data_scadenza' => now()->addWeek()->toDateString(), 'ingressi_totali' => 1]);

        $this->checkin($this->evento())->assertOk();
        $this->checkin($this->evento())->assertOk();
        $this->checkin($this->evento())->assertOk();

        $this->assertSame(1, $presto->fresh()->ingressi_usati);
        $this->assertSame(2, $tardi->fresh()->ingressi_usati);
        $this->assertSame(0, $senzaScadenza->fresh()->ingressi_usati);
    }

    public function test_l_addetto_senza_accesso_all_anagrafica_riceve_il_rifiuto_generico(): void
    {
        $addetto = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $addetto->syncRoles(['addetto_checkin']);
        $evento = $this->evento();

        $this->actingAs($addetto)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'tessera_id' => $this->tessera->id])
            ->assertStatus(400)
            ->assertJson(['code' => SocioNonAmmessoException::NON_CONSENTITO, 'error' => SocioNonAmmessoException::MESSAGGIO_NON_CONSENTITO]);

        // Con un carnet valido entra e vede gli ingressi rimasti
        $this->carnet(['ingressi_totali' => 2]);
        $this->actingAs($addetto)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'tessera_id' => $this->tessera->id])
            ->assertOk()->assertJson(['carnet' => ['ingressi_rimasti' => 1]]);
    }

    public function test_il_check_in_da_file_scala_e_rifiuta_come_lo_scanner(): void
    {
        $carnet = $this->carnet(['ingressi_totali' => 1]);
        $evento = $this->evento();
        $altro = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);

        $this->actingAs($this->admin)->post(route('tessere.checkin.file'), [
            'evento_id' => $evento->id,
            'file' => UploadedFile::fake()->createWithContent('letture.txt', $this->socio->numero_socio."\n".$altro->numero_socio."\n"),
        ])->assertRedirect();

        $this->assertSame(1, $carnet->fresh()->ingressi_usati);
        $this->assertTrue($this->presente($evento));
        $this->assertFalse(EventoPartecipante::withoutGlobalScopes()->where('socio_id', $altro->id)->exists());
    }

    public function test_due_chiamate_nella_stessa_transazione_o_in_sequenza_scalano_una_volta(): void
    {
        $carnet = $this->carnet(['ingressi_totali' => 3]);
        $evento = $this->evento();
        $servizio = app(CarnetCheckinService::class);

        $esiti = DB::transaction(fn () => [
            $servizio->scala($evento, $this->socio, null),
            $servizio->scala($evento, $this->socio, null),
        ]);
        $terzo = DB::transaction(fn () => $servizio->scala($evento, $this->socio, null));

        $this->assertSame([true, false, false], [$esiti[0]['scalato'], $esiti[1]['scalato'], $terzo['scalato']]);
        $this->assertSame(1, $carnet->fresh()->ingressi_usati);
        $this->assertSame(2, $terzo['carnet']->ingressiRimasti());
    }

    public function test_un_ingresso_registrato_in_parallelo_vale_come_gia_scalato(): void
    {
        $primo = $this->carnet(['data_scadenza' => now()->addWeek()->toDateString()]);
        $secondo = $this->carnet();
        $evento = $this->evento();

        // Riga scritta da un'altra scansione sul secondo carnet
        CarnetIngresso::create([
            'associazione_id' => $this->associazione->id, 'carnet_id' => $secondo->id, 'evento_id' => $evento->id,
            'socio_id' => $this->socio->id, 'usato_at' => now(),
        ]);

        $esito = DB::transaction(fn () => app(CarnetCheckinService::class)->scala($evento, $this->socio, null));

        $this->assertFalse($esito['scalato']);
        $this->assertSame($secondo->id, $esito['carnet']->id);
        $this->assertSame(0, $primo->fresh()->ingressi_usati);
    }

    public function test_il_registro_ammette_un_solo_ingresso_per_socio_ed_evento(): void
    {
        $carnet = $this->carnet();
        $altro = $this->carnet();
        $evento = $this->evento();
        $riga = ['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'socio_id' => $this->socio->id, 'usato_at' => now()];

        CarnetIngresso::create($riga + ['carnet_id' => $carnet->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        CarnetIngresso::create($riga + ['carnet_id' => $altro->id]);
    }

    public function test_il_contatore_non_supera_il_totale_anche_se_cambiato_fuori_dal_servizio(): void
    {
        $carnet = $this->carnet(['ingressi_totali' => 1]);
        $evento = $this->evento();

        // Il carnet scelto viene esaurito da un'altra scrittura tra la lettura e l'aggiornamento
        DB::listen(function ($query) use ($carnet): void {
            static $fatto = false;
            if (! $fatto && str_starts_with(strtolower($query->sql), 'insert into "carnet_ingressi"')) {
                $fatto = true;
                DB::table('carnet')->where('id', $carnet->id)->update(['ingressi_usati' => 1]);
            }
        });

        $this->checkin($evento)->assertStatus(400)->assertJson(['error' => 'Carnet esaurito: nessun ingresso rimasto.']);
        $this->assertSame(0, CarnetIngresso::withoutGlobalScopes()->count());
        $this->assertFalse($this->presente($evento));
    }
}
