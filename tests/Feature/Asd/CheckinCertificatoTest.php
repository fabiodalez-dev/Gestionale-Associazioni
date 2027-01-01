<?php

namespace Tests\Feature\Asd;

use App\Models\Account;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Tessere\SocioNonAmmessoException;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — certificato medico al check-in (scanner e kiosk degli eventi,
 * presenze in sede, API v1): blocco con certificato scaduto o mancante,
 * avvisi, motivo nascosto a chi non vede il socio.
 */
class CheckinCertificatoTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private const CHIAVE_EVENTI = 'sk_test_asd_eventi_0000000000000000000000000000000000001';

    private const CHIAVE_SOCI = 'sk_test_asd_soci_00000000000000000000000000000000000001';

    private Associazione $associazione;

    private Utente $admin;

    private Utente $addetto;

    private Evento $evento;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->addetto = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->addetto->syncRoles(['addetto_checkin']);
        $this->evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        ApiKey::create([
            'associazione_id' => $this->associazione->id,
            'api_key' => self::CHIAVE_EVENTI,
            'nome' => 'Scanner eventi',
            'permessi' => ['eventi:read', 'eventi.checkin:write'],
            'attiva' => true,
        ]);
        ApiKey::create([
            'associazione_id' => $this->associazione->id,
            'api_key' => self::CHIAVE_SOCI,
            'nome' => 'Scanner con soci',
            'permessi' => ['eventi:read', 'eventi.checkin:write', 'soci:read'],
            'attiva' => true,
        ]);
    }

    /**
     * @return array{0: Socio, 1: Tessera}
     */
    private function socioConTessera(array $attributi = []): array
    {
        $socio = Socio::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
            'data_nascita' => '1990-05-01',
        ]);

        return [$socio, Tessera::factory()->create(['socio_id' => $socio->id])];
    }

    private function checkin(Utente $utente, Tessera $tessera): TestResponse
    {
        return $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson('/tessere/checkin', ['evento_id' => $this->evento->id, 'numero_tessera' => $tessera->numero_tessera]);
    }

    private function presenza(Utente $utente, Tessera $tessera): TestResponse
    {
        return $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $tessera->id]);
    }

    private function api(string $chiave, Tessera $tessera): TestResponse
    {
        return $this->postJson("/api/v1/eventi/{$this->evento->id}/checkin", ['tessera_id' => $tessera->id], [
            'Authorization' => 'Bearer '.$chiave,
            'Accept' => 'application/json',
        ]);
    }

    public function test_blocco_certificato_scaduto_rifiuta_scanner_presenze_e_api(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        [$socio, $tessera] = $this->socioConTessera();
        $this->certificato($socio, ['data_scadenza' => OraItaliana::giorno()->subDay()->toDateString()]);

        $this->checkin($this->admin, $tessera)
            ->assertStatus(400)
            ->assertJson(['success' => false, 'code' => SocioNonAmmessoException::CERTIFICATO_NON_VALIDO])
            ->assertJsonPath('error', fn (string $e) => str_contains($e, 'Certificato medico scaduto il'));

        $this->presenza($this->admin, $tessera)
            ->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);

        $this->api(self::CHIAVE_SOCI, $tessera)
            ->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);

        $this->assertDatabaseMissing('eventi_partecipanti', ['evento_id' => $this->evento->id, 'socio_id' => $socio->id]);
        $this->assertDatabaseMissing('presenze_sede', ['socio_id' => $socio->id]);
    }

    /** Letta senza rete e mandata dopo: il certificato deve valere il giorno dell'evento, non quello dell'invio. */
    public function test_lettura_mandata_dopo_vale_il_certificato_del_giorno_dell_evento(): void
    {
        $this->travelTo('2027-05-10 08:00:00');
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        $giorno = OraItaliana::giorno();
        $this->evento->update(['data_evento' => $giorno->copy()->setTime(9, 0)]);
        [$regolare, $tessera] = $this->socioConTessera();
        $this->certificato($regolare, ['data_scadenza' => $giorno->toDateString()]);
        [$scaduto, $altra] = $this->socioConTessera();
        $this->certificato($scaduto, ['data_scadenza' => $giorno->copy()->subDay()->toDateString()]);
        [$titolare] = $this->socioConTessera();
        $this->certificato($titolare, ['data_scadenza' => $giorno->toDateString()]);
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $account->forceFill(['socio_id' => $titolare->id])->save();
        $biglietto = Prenotazione::factory()->create(['evento_id' => $this->evento->id, 'account_id' => $account->id, 'stato' => Prenotazione::STATO_CONFERMATA, 'posti' => 1, 'codice' => 'PRN-CERT01']);

        $this->travelTo($giorno->copy()->addDays(2)->setTime(8, 0));
        $manda = fn (array $dati): TestResponse => $this->postJson("/api/v1/eventi/{$this->evento->id}/checkin", $dati, ['Authorization' => 'Bearer '.self::CHIAVE_SOCI, 'Accept' => 'application/json']);
        $ora = $giorno->copy()->setTime(9, 5)->toIso8601String();
        $manda(['tessera_id' => $tessera->id])->assertStatus(400)->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);
        $manda(['tessera_id' => $tessera->id, 'letto_il' => $ora])->assertOk()->assertJsonPath('success', true);
        // Già scaduto quel giorno, anche se il telefono dice un'ora di prima
        $manda(['tessera_id' => $altra->id, 'letto_il' => $giorno->copy()->subDays(3)->toIso8601String()])->assertStatus(400)->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);
        $manda(['codice' => $biglietto->codice, 'letto_il' => $ora])->assertOk()->assertJsonPath('posti_registrati', 1)->assertJsonMissingPath('socio_escluso');
    }

    public function test_blocco_certificato_mancante_e_motivo_nascosto_a_chi_non_vede_il_socio(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        [, $tessera] = $this->socioConTessera();

        $this->checkin($this->admin, $tessera)
            ->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO)
            ->assertJsonPath('error', 'Certificato medico mancante. Check-in non consentito.');

        // Addetto al check-in e chiave API senza soci:read: rifiuto generico, nessun dato sanitario
        foreach ([$this->checkin($this->addetto, $tessera), $this->presenza($this->addetto, $tessera), $this->api(self::CHIAVE_EVENTI, $tessera)] as $risposta) {
            $risposta->assertStatus(400)
                ->assertJsonPath('code', SocioNonAmmessoException::NON_CONSENTITO)
                ->assertJsonPath('error', SocioNonAmmessoException::MESSAGGIO_NON_CONSENTITO);
            $this->assertStringNotContainsString('ertificato', (string) $risposta->getContent());
        }
    }

    public function test_certificato_valido_ed_esente_passano_col_blocco(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        [$adulto, $tesseraAdulto] = $this->socioConTessera();
        $this->certificato($adulto, ['data_scadenza' => OraItaliana::giorno()->addYear()->toDateString()]);
        [, $tesseraBambino] = $this->socioConTessera(['data_nascita' => OraItaliana::giorno()->subYears(5)->toDateString()]);

        $this->checkin($this->admin, $tesseraAdulto)->assertOk()->assertJson(['success' => true])->assertJsonMissingPath('avvisi');
        $this->checkin($this->addetto, $tesseraBambino)->assertOk()->assertJson(['success' => true]);
        $this->api(self::CHIAVE_EVENTI, $tesseraAdulto)->assertOk()->assertJsonPath('already_checked_in', true);
    }

    public function test_avviso_registra_il_check_in_e_avvisa_solo_chi_vede_il_socio(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'avviso']);
        [$socio, $tessera] = $this->socioConTessera();
        $this->certificato($socio, ['data_scadenza' => OraItaliana::giorno()->subDays(3)->toDateString()]);

        $this->checkin($this->admin, $tessera)
            ->assertOk()
            ->assertJson(['success' => true, 'already_checked_in' => false])
            ->assertJsonPath('avvisi.0', fn (string $a) => str_starts_with($a, 'Certificato medico scaduto il'));
        $this->assertDatabaseHas('eventi_partecipanti', ['evento_id' => $this->evento->id, 'socio_id' => $socio->id]);

        // Già registrato: l'avviso resta
        $this->checkin($this->admin, $tessera)->assertOk()->assertJsonPath('already_checked_in', true)->assertJsonCount(1, 'avvisi');

        $this->checkin($this->addetto, $tessera)->assertOk()->assertJsonMissingPath('avvisi');

        $this->presenza($this->admin, $tessera)->assertOk()->assertJsonCount(1, 'avvisi');
        $this->presenza($this->addetto, $tessera)->assertOk()->assertJsonMissingPath('avvisi');

        $this->api(self::CHIAVE_SOCI, $tessera)->assertOk()->assertJsonCount(1, 'avvisi');
        $this->api(self::CHIAVE_EVENTI, $tessera)->assertOk()->assertJsonMissingPath('avvisi');
    }

    public function test_avviso_anche_per_il_certificato_in_scadenza_col_blocco(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        [$socio, $tessera] = $this->socioConTessera();
        $this->certificato($socio, ['data_scadenza' => OraItaliana::giorno()->addDays(5)->toDateString()]);

        $this->checkin($this->admin, $tessera)
            ->assertOk()
            ->assertJsonPath('avvisi.0', fn (string $a) => str_starts_with($a, 'Certificato medico in scadenza il'));
    }

    public function test_senza_controllo_o_con_modalita_spenta_nulla_cambia(): void
    {
        [, $tessera] = $this->socioConTessera();

        $this->associazione->asd()->aggiorna(['attiva' => false, 'certificato_blocco_checkin' => 'blocco']);
        $this->checkin($this->admin, $tessera)->assertOk()->assertJsonMissingPath('avvisi');

        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'nessuno']);
        [, $altra] = $this->socioConTessera();
        $this->checkin($this->admin, $altra)->assertOk()->assertJsonMissingPath('avvisi');
        $this->api(self::CHIAVE_SOCI, $altra)->assertOk()->assertJsonMissingPath('avvisi');
    }

    public function test_ambito_solo_lezioni_controlla_il_certificato_solo_alle_lezioni(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco', 'certificato_blocco_ambito' => 'solo_lezioni']);
        [$socio, $tessera] = $this->socioConTessera();
        $this->certificato($socio, ['data_scadenza' => OraItaliana::giorno()->subDay()->toDateString()]);

        // Evento normale, presenze in sede e API: nessun controllo né avviso sanitario
        $this->checkin($this->admin, $tessera)->assertOk()->assertJsonPath('success', true)->assertJsonMissingPath('avvisi');
        $this->presenza($this->admin, $tessera)->assertOk()->assertJsonMissingPath('avvisi');
        $this->api(self::CHIAVE_SOCI, $tessera)->assertOk()->assertJsonPath('success', true);

        // Lezione di un corso: il blocco vale
        $corso = Corso::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Judo', 'stato' => 'attivo']);
        $this->evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id]);
        $this->checkin($this->admin, $tessera)
            ->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);
        $this->api(self::CHIAVE_SOCI, $tessera)
            ->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);

        // In modalità avviso: avviso alla lezione, nessun avviso sanitario altrove
        $this->associazione->asd()->aggiorna(['certificato_blocco_checkin' => 'avviso']);
        $this->checkin($this->admin, $tessera)->assertOk()->assertJsonPath('avvisi.0', fn (string $a) => str_contains($a, 'Certificato medico scaduto'));
        $this->evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->checkin($this->admin, $tessera)->assertOk()->assertJsonMissingPath('avvisi');
        $this->presenza($this->admin, $tessera)->assertOk()->assertJsonMissingPath('avvisi');
    }

    public function test_ambito_ovunque_resta_il_comportamento_predefinito(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'avviso']);
        [$socio, $tessera] = $this->socioConTessera();
        $this->certificato($socio, ['data_scadenza' => OraItaliana::giorno()->subDay()->toDateString()]);

        // Evento normale e presenze: avviso come prima della fase 3
        $this->checkin($this->admin, $tessera)->assertOk()->assertJsonPath('avvisi.0', fn (string $a) => str_contains($a, 'Certificato medico scaduto'));
        $this->presenza($this->admin, $tessera)->assertOk()->assertJsonPath('avvisi.0', fn (string $a) => str_contains($a, 'Certificato medico scaduto'));
    }
}
