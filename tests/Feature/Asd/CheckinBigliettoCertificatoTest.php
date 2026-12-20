<?php

namespace Tests\Feature\Asd;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Tessere\SocioNonAmmessoException;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — certificato medico al check-in del biglietto di una
 * prenotazione collegata a un socio: in blocco resta fuori solo il posto
 * del socio, gli altri entrano; avvisi e motivo solo a chi vede il socio;
 * modalità, ambito e modalità spenta rispettati.
 */
class CheckinBigliettoCertificatoTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Utente $addetto;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->addetto = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->addetto->syncRoles(['addetto_checkin']);

        $this->socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
            'data_nascita' => '1990-05-01',
        ]);
    }

    private function biglietto(int $posti = 3, ?Evento $evento = null): Prenotazione
    {
        $evento ??= Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        // Un account per socio (unique accounts.socio_id)
        $account = Account::withoutGlobalScopes()->where('socio_id', $this->socio->id)->first();
        if ($account === null) {
            $account = Account::factory()->create(['associazione_id' => $this->associazione->id]);
            $account->forceFill(['socio_id' => $this->socio->id])->save();
        }

        return Prenotazione::factory()->create([
            'evento_id' => $evento->id,
            'associazione_id' => $this->associazione->id,
            'account_id' => $account->id,
            'posti' => $posti,
        ]);
    }

    private function scansiona(Utente $utente, Prenotazione $prenotazione): TestResponse
    {
        return $this->actingAs($utente)->postJson('/biglietti/checkin', ['qr_token' => $prenotazione->qr_token]);
    }

    private function presente(Prenotazione $prenotazione): bool
    {
        return EventoPartecipante::withoutGlobalScopes()
            ->where('evento_id', $prenotazione->evento_id)
            ->where('socio_id', $this->socio->id)
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->exists();
    }

    public function test_blocco_lascia_fuori_solo_il_socio_e_lo_ammette_col_certificato_in_regola(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        $this->certificato($this->socio, ['data_scadenza' => now()->subDay()->toDateString()]);
        $prenotazione = $this->biglietto(3);

        $this->scansiona($this->admin, $prenotazione)
            ->assertOk()
            ->assertJson(['success' => true, 'posti_registrati' => 2, 'socio_escluso' => true])
            ->assertJsonPath('message', fn (string $m) => str_contains($m, '2 posti da far entrare') && str_contains($m, 'certificato medico scaduto il'));

        $this->assertSame(2, (int) $prenotazione->refresh()->posti_entrati);
        $this->assertFalse($this->presente($prenotazione), 'Il socio escluso non risulta presente');

        // Nuova scansione: restano solo il posto del socio, ancora senza certificato
        $this->scansiona($this->admin, $prenotazione)
            ->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);
        $this->assertSame(2, (int) $prenotazione->refresh()->posti_entrati);

        // Certificato in regola: entra anche il socio
        $this->certificato($this->socio, ['data_scadenza' => now()->addYear()->toDateString()]);
        $this->scansiona($this->admin, $prenotazione)
            ->assertOk()
            ->assertJson(['success' => true, 'posti_registrati' => 1])
            ->assertJsonMissing(['socio_escluso' => true]);

        $this->assertSame(3, (int) $prenotazione->refresh()->posti_entrati);
        $this->assertTrue($this->presente($prenotazione));
    }

    public function test_biglietto_del_solo_socio_rifiutato_senza_scrivere_nulla(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        $prenotazione = $this->biglietto(1);

        $this->scansiona($this->admin, $prenotazione)
            ->assertStatus(400)
            ->assertJson(['success' => false, 'code' => SocioNonAmmessoException::CERTIFICATO_NON_VALIDO])
            ->assertJsonPath('error', 'Certificato medico mancante. Check-in non consentito.');

        $prenotazione->refresh();
        $this->assertNull($prenotazione->checkin_at);
        $this->assertSame(0, (int) $prenotazione->posti_entrati);
        $this->assertFalse($this->presente($prenotazione));
    }

    public function test_chi_non_vede_il_socio_riceve_il_rifiuto_generico(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);

        $soloSocio = $this->scansiona($this->addetto, $this->biglietto(1))
            ->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::NON_CONSENTITO);
        $this->assertStringNotContainsString('ertificato', (string) $soloSocio->getContent());

        $conAltri = $this->scansiona($this->addetto, $this->biglietto(2))
            ->assertOk()
            ->assertJson(['posti_registrati' => 1, 'socio_escluso' => true]);
        $this->assertStringNotContainsString('ertificato', (string) $conAltri->getContent());
    }

    public function test_avviso_fa_entrare_tutti_con_l_avviso_solo_a_chi_vede_il_socio(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'avviso']);

        $admin = $this->scansiona($this->admin, $this->biglietto(2))
            ->assertOk()
            ->assertJson(['posti_registrati' => 2])
            ->assertJsonPath('avvisi.0', 'Certificato medico mancante.');
        $this->assertArrayNotHasKey('socio_escluso', $admin->json());

        $addetto = $this->scansiona($this->addetto, $this->biglietto(2))
            ->assertOk()
            ->assertJson(['posti_registrati' => 2]);
        $this->assertArrayNotHasKey('avvisi', $addetto->json());
    }

    public function test_modalita_spenta_ambito_solo_lezioni_e_socio_gia_entrato_non_controllano(): void
    {
        // Modalità ASD spenta: biglietto come prima
        $this->scansiona($this->admin, $this->biglietto(2))->assertOk()->assertJson(['posti_registrati' => 2]);

        // Solo lezioni: un evento qualsiasi non controlla, una lezione sì
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco', 'certificato_blocco_ambito' => 'solo_lezioni']);
        $this->scansiona($this->admin, $this->biglietto(2))->assertOk()->assertJson(['posti_registrati' => 2]);

        $corso = Corso::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Judo', 'stato' => 'attivo']);
        $lezione = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id]);
        $this->scansiona($this->admin, $this->biglietto(2, $lezione))->assertOk()->assertJson(['posti_registrati' => 1, 'socio_escluso' => true]);

        // Socio già presente (entrato con la tessera): il suo posto non si ricontrolla
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id]);
        $prenotazione = $this->biglietto(2, $evento);
        EventoPartecipante::create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $evento->id,
            'socio_id' => $this->socio->id,
            'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
            'data_conferma' => now(),
        ]);
        $this->scansiona($this->admin, $prenotazione)->assertOk()->assertJson(['posti_registrati' => 2]);
    }
}
