<?php

namespace Tests\Feature\Dashboard;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Istruttore;
use App\Models\OreIstruttore;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Utente;
use App\Settings\CarnetSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Tessere\TessereTestCase;

/**
 * Bacheca (#115, parte della #83): lezioni di oggi e carnet in esaurimento
 * con soglie configurabili per associazione.
 */
class BachecaLezioniCarnetTest extends TessereTestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->admin = $this->creaAdmin($this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- aiuti

    /** @param  array<string, mixed>  $attributi */
    private function evento(string $quando, array $attributi = []): Evento
    {
        return Evento::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'serie_id' => (string) Str::uuid(),
            'data_evento' => $quando,
        ], $attributi));
    }

    /** @param  array<string, mixed>  $attributi */
    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
        ], $attributi));
    }

    private function carnet(Socio $socio, int $totali, int $usati, ?string $scadenza = null): Carnet
    {
        return Carnet::create([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'ingressi_totali' => $totali,
            'ingressi_usati' => $usati,
            'data_scadenza' => $scadenza,
        ]);
    }

    private function bacheca(Utente $utente, ?Associazione $associazione = null): TestResponse
    {
        return $this->actingAs($utente)->withSession(['associazione_id' => ($associazione ?? $this->associazione)->id])
            ->get(route('dashboard'))->assertOk();
    }

    /** HTML del riquadro indicato, null se assente. */
    private function riquadro(TestResponse $risposta, string $nome): ?string
    {
        $html = (string) $risposta->getContent();
        $inizio = strpos($html, "<!-- widget:{$nome} -->");
        if ($inizio === false) {
            return null;
        }

        return substr($html, $inizio, (int) strpos($html, "<!-- /widget:{$nome} -->") - $inizio);
    }

    /** @param  list<string>  $permessi */
    private function operatoreCon(array $permessi): Utente
    {
        $ruolo = Role::findOrCreate('bacheca_'.implode('_', str_replace('.', '_', $permessi)), 'web');
        $ruolo->syncPermissions($permessi);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles([$ruolo]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $operatore;
    }

    // ---------------------------------------------------------------- lezioni di oggi

    public function test_lezioni_di_oggi_con_orario_sala_iscritti_e_istruttore(): void
    {
        $spazio = Spazio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sala Specchi']);
        $yoga = $this->evento('2026-12-15 18:30:00', [
            'titolo' => 'Yoga serale', 'data_fine' => '2026-12-15 19:30:00', 'spazio_id' => $spazio->id, 'capienza' => 20,
        ]);
        foreach ([EventoPartecipante::STATO_CONFERMATO, EventoPartecipante::STATO_CONFERMATO, EventoPartecipante::STATO_FORSE] as $stato) {
            EventoPartecipante::create([
                'associazione_id' => $this->associazione->id, 'evento_id' => $yoga->id,
                'socio_id' => $this->socio()->id, 'stato_partecipazione' => $stato,
            ]);
        }
        Prenotazione::factory()->create(['evento_id' => $yoga->id, 'posti' => 3]);
        Prenotazione::factory()->create(['evento_id' => $yoga->id, 'posti' => 5, 'stato' => Prenotazione::STATO_ANNULLATA]);
        $istruttore = Istruttore::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Marta', 'cognome' => 'Guidi']);
        OreIstruttore::factory()->create(['istruttore_id' => $istruttore->id, 'evento_id' => $yoga->id]);

        // Evento con carnet fuori da una serie, in bozza: è comunque una lezione
        $this->evento('2026-12-15 07:00:00', ['titolo' => 'Nuoto libero', 'serie_id' => null, 'richiede_carnet' => true, 'luogo' => 'Piscina comunale']);

        $riquadro = $this->riquadro($this->bacheca($this->admin), 'lezioni-oggi');
        $this->assertNotNull($riquadro);

        // In ordine di orario
        $this->assertMatchesRegularExpression('/Nuoto libero.*Piscina comunale.*Yoga serale/s', $riquadro);
        $this->assertStringContainsString('fino alle 19:30 · Sala Specchi · Guidi Marta', $riquadro);
        $this->assertStringContainsString('2 iscritti · 3 prenotati su 20 posti', $riquadro);
        $this->assertStringContainsString('href="'.route('eventi.partecipanti.index', $yoga).'"', $riquadro);
        $this->assertStringContainsString('href="'.route('checkin-kiosk.show', $yoga).'"', $riquadro);
        $this->assertStringContainsString('href="'.route('calendario-eventi.index').'"', $riquadro);
    }

    public function test_solo_le_lezioni_di_oggi_non_annullate_ne_archiviate(): void
    {
        $this->evento('2026-12-15 00:00:00', ['titolo' => 'Lezione di mezzanotte']);
        $this->evento('2026-12-15 23:59:59', ['titolo' => 'Lezione notturna']);
        $this->evento('2026-12-15 17:00:00', ['titolo' => 'Lezione pubblicata', 'stato_pubblicazione' => Evento::STATO_PUBBLICATO]);
        $this->evento('2026-12-14 18:00:00', ['titolo' => 'Lezione di ieri']);
        $this->evento('2026-12-16 00:00:00', ['titolo' => 'Lezione di domani']);
        $this->evento('2026-12-15 18:00:00', ['titolo' => 'Serata singola', 'serie_id' => null]);
        $this->evento('2026-12-15 19:00:00', ['titolo' => 'Lezione annullata'])->delete();
        $this->evento('2026-12-15 20:00:00', ['titolo' => 'Lezione archiviata', 'stato_pubblicazione' => Evento::STATO_ARCHIVIATO]);
        Evento::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'serie_id' => (string) Str::uuid(), 'data_evento' => '2026-12-15 18:00:00', 'titolo' => 'Lezione altrui']);

        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'lezioni-oggi');

        foreach (['Lezione di mezzanotte', 'Lezione notturna', 'Lezione pubblicata'] as $titolo) {
            $this->assertStringContainsString($titolo, $riquadro);
        }
        foreach (['Lezione di ieri', 'Lezione di domani', 'Serata singola', 'Lezione annullata', 'Lezione archiviata', 'Lezione altrui'] as $titolo) {
            $this->assertStringNotContainsString($titolo, $riquadro);
        }
    }

    public function test_dopo_mezzanotte_a_roma_oggi_e_gia_il_giorno_nuovo(): void
    {
        // 23:30 UTC del 15 = 00:30 del 16 a Roma
        Carbon::setTestNow('2026-12-15 23:30:00');
        $this->evento('2026-12-16 18:00:00', ['titolo' => 'Lezione del sedici']);
        $this->evento('2026-12-15 18:00:00', ['titolo' => 'Lezione del quindici']);

        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'lezioni-oggi');
        $this->assertStringContainsString('Lezione del sedici', $riquadro);
        $this->assertStringNotContainsString('Lezione del quindici', $riquadro);
    }

    public function test_senza_lezioni_oggi_il_riquadro_non_compare(): void
    {
        $this->evento('2026-12-14 18:00:00');

        $this->assertNull($this->riquadro($this->bacheca($this->admin), 'lezioni-oggi'));
    }

    public function test_le_lezioni_oltre_il_limite_finiscono_nel_conteggio(): void
    {
        foreach (range(8, 17) as $ora) {
            $this->evento(sprintf('2026-12-15 %02d:00:00', $ora), ['titolo' => "Corso delle {$ora}"]);
        }

        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'lezioni-oggi');

        $this->assertStringContainsString('Corso delle 15', $riquadro);
        $this->assertStringNotContainsString('Corso delle 16', $riquadro);
        $this->assertStringContainsString('… e altre 2.', $riquadro);
    }

    public function test_le_lezioni_solo_a_chi_vede_gli_eventi_e_gli_istruttori_solo_a_chi_li_vede(): void
    {
        $lezione = $this->evento('2026-12-15 18:00:00', ['titolo' => 'Pilates']);
        $istruttore = Istruttore::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nome', 'cognome' => 'Riservato']);
        OreIstruttore::factory()->create(['istruttore_id' => $istruttore->id, 'evento_id' => $lezione->id]);

        $this->assertNull($this->riquadro($this->bacheca($this->operatoreCon(['soci.view'])), 'lezioni-oggi'));

        $riquadro = (string) $this->riquadro($this->bacheca($this->operatoreCon(['eventi.view'])), 'lezioni-oggi');
        $this->assertStringContainsString('Pilates', $riquadro);
        $this->assertStringNotContainsString('Riservato', $riquadro);

        $this->assertStringContainsString('Riservato Nome', (string) $this->riquadro($this->bacheca($this->admin), 'lezioni-oggi'));
    }

    public function test_le_lezioni_non_fanno_una_query_per_evento(): void
    {
        $crea = function (int $ora): void {
            $lezione = $this->evento(sprintf('2026-12-15 %02d:00:00', $ora), [
                'spazio_id' => Spazio::create(['associazione_id' => $this->associazione->id, 'nome' => "Sala {$ora}"])->id,
            ]);
            EventoPartecipante::create([
                'associazione_id' => $this->associazione->id, 'evento_id' => $lezione->id,
                'socio_id' => $this->socio()->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
            ]);
            OreIstruttore::factory()->create([
                'istruttore_id' => Istruttore::factory()->create(['associazione_id' => $this->associazione->id])->id,
                'evento_id' => $lezione->id,
            ]);
        };
        $crea(8);
        $this->bacheca($this->admin);

        DB::enableQueryLog();
        $this->bacheca($this->admin);
        $conUna = count(DB::getQueryLog());

        foreach (range(9, 13) as $ora) {
            $crea($ora);
        }
        DB::flushQueryLog();
        $this->bacheca($this->admin);
        $conSei = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($conUna, $conSei);
    }

    // ---------------------------------------------------------------- carnet in esaurimento

    public function test_soglia_degli_ingressi_ai_bordi(): void
    {
        $due = $this->socio(['cognome' => 'Duerimasti']);
        $this->carnet($due, 10, 8);
        $tre = $this->socio(['cognome' => 'Treresidui']);
        $this->carnet($tre, 10, 7);
        $zero = $this->socio(['cognome' => 'Esauritissimo']);
        $this->carnet($zero, 10, 10);

        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento');
        $this->assertStringContainsString('Duerimasti', $riquadro);
        $this->assertStringContainsString('Esauritissimo', $riquadro);
        $this->assertStringNotContainsString('Treresidui', $riquadro);

        $this->associazione->carnet()->aggiorna(['soglia_ingressi' => 3]);
        $this->assertStringContainsString('Treresidui', (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento'));

        // 0: solo i carnet esauriti
        $this->associazione->carnet()->aggiorna(['soglia_ingressi' => 0]);
        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento');
        $this->assertStringContainsString('Esauritissimo', $riquadro);
        $this->assertStringNotContainsString('Duerimasti', $riquadro);
    }

    public function test_un_carnet_in_scadenza_compare_anche_con_molti_ingressi(): void
    {
        $this->carnet($this->socio(['cognome' => 'Settegiorni']), 10, 1, '2026-12-22');
        $this->carnet($this->socio(['cognome' => 'Ottogiorni']), 10, 1, '2026-12-23');
        $this->carnet($this->socio(['cognome' => 'Scadeoggi']), 10, 1, '2026-12-15');
        $this->carnet($this->socio(['cognome' => 'Scadutoieri']), 10, 9, '2026-12-14');
        $this->carnet($this->socio(['cognome' => 'Senzascadenza']), 10, 1);

        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento');
        $this->assertStringContainsString('Settegiorni', $riquadro);
        $this->assertStringContainsString('scade tra 7 gg', $riquadro);
        $this->assertStringContainsString('Scadeoggi', $riquadro);
        $this->assertStringContainsString('scade oggi', $riquadro);
        foreach (['Ottogiorni', 'Scadutoieri', 'Senzascadenza'] as $cognome) {
            $this->assertStringNotContainsString($cognome, $riquadro);
        }

        $this->associazione->carnet()->aggiorna(['giorni_scadenza' => 8]);
        $this->assertStringContainsString('Ottogiorni', (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento'));

        // 0: la scadenza non conta più, restano solo i carnet con pochi ingressi
        $this->associazione->carnet()->aggiorna(['giorni_scadenza' => 0]);
        $this->assertNull($this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento'));
    }

    public function test_il_carnet_nuovo_toglie_il_socio_dalla_lista_solo_se_non_e_anch_esso_in_esaurimento(): void
    {
        $socio = $this->socio(['cognome' => 'Rinnovante']);
        $this->carnet($socio, 10, 9);
        // Il nuovo carnet scade tra 3 giorni: è a sua volta in esaurimento e non vale come rinnovo
        $nuovo = $this->carnet($socio, 10, 0, '2026-12-18');

        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento');
        $this->assertSame(2, substr_count($riquadro, 'Rinnovante'));

        $nuovo->update(['data_scadenza' => '2027-06-30']);
        $this->assertNull($this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento'));
    }

    public function test_i_carnet_solo_a_chi_vede_i_soci_e_solo_della_propria_associazione(): void
    {
        $this->carnet($this->socio(['cognome' => 'Nostro']), 10, 9);
        $altra = Associazione::factory()->create();
        $this->carnet(Socio::factory()->create(['associazione_id' => $altra->id, 'stato' => Socio::STATO_ATTIVO, 'cognome' => 'Altrui']), 10, 9);

        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento');
        $this->assertStringContainsString('Nostro', $riquadro);
        $this->assertStringNotContainsString('Altrui', $riquadro);

        $this->assertNull($this->riquadro($this->bacheca($this->operatoreCon(['eventi.view'])), 'carnet-in-esaurimento'));
        $this->assertNotNull($this->riquadro($this->bacheca($this->operatoreCon(['soci.view'])), 'carnet-in-esaurimento'));

        // Le soglie sono per associazione: quelle dell'altra non cambiano le nostre
        CarnetSettings::per($altra)->aggiorna(['soglia_ingressi' => 0, 'giorni_scadenza' => 0]);
        $this->assertSame(2, $this->associazione->fresh()->carnet()->soglia_ingressi);
        $this->assertStringContainsString('Nostro', (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento'));
    }

    public function test_i_carnet_non_fanno_una_query_per_socio(): void
    {
        $this->carnet($this->socio(), 10, 9);
        $this->bacheca($this->admin);

        DB::enableQueryLog();
        $this->bacheca($this->admin);
        $conUno = count(DB::getQueryLog());

        foreach (range(1, 5) as $_) {
            $this->carnet($this->socio(), 10, 9, '2026-12-20');
        }
        DB::flushQueryLog();
        $this->bacheca($this->admin);
        $conSei = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($conUno, $conSei);
    }

    public function test_i_carnet_oltre_il_limite_finiscono_nel_conteggio(): void
    {
        foreach (range(1, 10) as $_) {
            $this->carnet($this->socio(), 10, 10);
        }

        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento');
        $this->assertSame(8, substr_count($riquadro, 'Esaurito'));
        $this->assertStringContainsString('… e altri 2.', $riquadro);
    }

    public function test_i_carnet_in_scadenza_con_ingressi_residui_vengono_prima_e_non_finiscono_oltre_il_limite(): void
    {
        foreach (range(1, 10) as $_) {
            $this->carnet($this->socio(), 10, 10);
        }
        $this->carnet($this->socio(['cognome' => 'Novedaperdere']), 10, 1, '2026-12-17');
        $this->carnet($this->socio(['cognome' => 'Scadeprima']), 10, 5, '2026-12-16');

        $riquadro = (string) $this->riquadro($this->bacheca($this->admin), 'carnet-in-esaurimento');
        $this->assertStringContainsString('Novedaperdere', $riquadro);
        $this->assertStringContainsString('Scadeprima', $riquadro);
        $this->assertLessThan(strpos($riquadro, 'Novedaperdere'), strpos($riquadro, 'Scadeprima'));
        $this->assertLessThan(strpos($riquadro, 'Esaurito'), strpos($riquadro, 'Novedaperdere'));
        $this->assertStringContainsString('… e altri 4.', $riquadro);
    }

    // ---------------------------------------------------------------- impostazioni

    public function test_le_soglie_si_salvano_dalla_pagina_delle_configurazioni(): void
    {
        $impostazioni = $this->associazione->carnet();
        $this->assertSame([2, 7], [$impostazioni->soglia_ingressi, $impostazioni->giorni_scadenza]);

        $this->actingAs($this->admin)->get('/configurazioni?section=tesseramento')
            ->assertOk()->assertSee('Carnet di ingressi')->assertSee('Giorni alla scadenza');

        $this->actingAs($this->admin)->post(route('configurazioni.carnet'), ['soglia_ingressi' => 4, 'giorni_scadenza' => 0])
            ->assertRedirect(route('configurazioni.index', ['section' => 'tesseramento']))->assertSessionHasNoErrors();
        $impostazioni = $this->associazione->fresh()->carnet();
        $this->assertSame([4, 0], [$impostazioni->soglia_ingressi, $impostazioni->giorni_scadenza]);

        $this->actingAs($this->admin)->post(route('configurazioni.carnet'), ['soglia_ingressi' => -1, 'giorni_scadenza' => 366])
            ->assertSessionHasErrors(['soglia_ingressi', 'giorni_scadenza']);
        $this->assertSame(4, $this->associazione->fresh()->carnet()->soglia_ingressi);

        $this->actingAs($this->operatoreCon(['soci.view', 'soci.update']))
            ->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.carnet'), ['soglia_ingressi' => 9, 'giorni_scadenza' => 9])
            ->assertForbidden();
    }

    public function test_la_scheda_socio_usa_le_soglie_dell_associazione(): void
    {
        $socio = $this->socio();
        $this->carnet($socio, 10, 1, '2026-12-20');

        $this->actingAs($this->admin)->get(route('soci.show', $socio))->assertOk()->assertSee('Carnet in esaurimento');

        $this->associazione->carnet()->aggiorna(['giorni_scadenza' => 0]);
        $this->actingAs($this->admin)->get(route('soci.show', $socio))->assertOk()->assertDontSee('Carnet in esaurimento');
    }
}
