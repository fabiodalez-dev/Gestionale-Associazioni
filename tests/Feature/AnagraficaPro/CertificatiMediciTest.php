<?php

namespace Tests\Feature\AnagraficaPro;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\PromemoriaInviato;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\AnagraficaPro\DocumentiInScadenzaNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Tessere\TessereTestCase;

/**
 * Certificati medici per ASD e SSD (issue #83): tipo agonistico e non
 * agonistico, promemoria a più scadenze, controllo facoltativo al check-in.
 */
class CertificatiMediciTest extends TessereTestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->associazione = Associazione::factory()->asd()->create();
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'socio@example.test', 'email_opt_out' => false]);
    }

    private function documento(int $giorniAllaScadenza, string $tipo = 'certificato_medico_agonistico', array $override = []): DocumentoSocio
    {
        return DocumentoSocio::create(array_merge([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio->id,
            'nome_file' => 'certificato.pdf',
            'percorso_file' => 'documenti-soci/test/certificato.pdf',
            'tipo_documento' => $tipo,
            'data_scadenza' => now()->addDays($giorniAllaScadenza)->toDateString(),
        ], $override));
    }

    /** @return list<int> */
    private function stepInviati(): array
    {
        return PromemoriaInviato::allTenants()->where('socio_id', $this->socio->id)
            ->orderByDesc('step')->pluck('step')->map(fn ($s) => (int) $s)->all();
    }

    public function test_certificato_riceve_un_promemoria_per_ogni_step(): void
    {
        $this->documento(20);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        $this->assertSame([30], $this->stepInviati());

        $this->travel(13)->days();
        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        $this->assertSame([30, 7], $this->stepInviati());

        $this->travel(7)->days();
        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        $this->assertSame([30, 7, 0], $this->stepInviati());

        Notification::assertSentToTimes($this->socio, DocumentiInScadenzaNotification::class, 3);
    }

    public function test_certificato_scaduto_da_tempo_e_gia_avvisato_non_riceve_nuovi_promemoria(): void
    {
        // Scaduto due mesi fa, avvisato a 30 giorni prima degli step multipli
        $documento = $this->documento(-60);
        $documento->forceFill(['created_at' => now()->subYear()])->save();
        PromemoriaInviato::create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio->id,
            'tessera_id' => null,
            'tipo' => PromemoriaInviato::TIPO_DOCUMENTO_SCADENZA,
            'step' => 30,
            'inviato_at' => now()->subDays(90),
        ]);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        $this->assertSame([30], $this->stepInviati());
        Notification::assertNothingSent();
    }

    public function test_certificato_scaduto_caricato_ora_riceve_il_promemoria(): void
    {
        $this->documento(-60);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        $this->assertSame([0], $this->stepInviati());
    }

    public function test_altri_documenti_restano_con_il_solo_preavviso_di_30_giorni(): void
    {
        $this->documento(5, 'documento_identita');

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        $this->travel(5)->days();
        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        $this->assertSame([30], $this->stepInviati());
    }

    public function test_gli_step_seguono_le_impostazioni_dell_associazione(): void
    {
        $this->associazione->certificatiMedici()->aggiorna(['promemoria' => [10]]);
        $this->documento(20);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        $this->assertSame([], $this->stepInviati());

        $this->travel(10)->days();
        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        $this->assertSame([10], $this->stepInviati());
    }

    public function test_le_impostazioni_si_salvano_ordinate_e_senza_doppioni(): void
    {
        $admin = $this->creaAdmin($this->associazione);

        $this->actingAs($admin)->post('/configurazioni/certificati-medici', ['promemoria' => '7, 30,7 ,0', 'obbligatorio_checkin' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $impostazioni = $this->associazione->fresh()->certificatiMedici();
        $this->assertSame([30, 7, 0], $impostazioni->promemoria);
        $this->assertTrue($impostazioni->obbligatorio_checkin);

        $this->actingAs($admin)->post('/configurazioni/certificati-medici', ['promemoria' => 'trenta'])
            ->assertSessionHasErrors('promemoria');
        $this->actingAs($admin)->post('/configurazioni/certificati-medici', ['promemoria' => '400, 7'])
            ->assertSessionHasErrors('promemoria');
        $this->actingAs($admin)->post('/configurazioni/certificati-medici', ['promemoria' => '1,2,3,4,5,6,7,8,9,10,11'])
            ->assertSessionHasErrors('promemoria');
        $this->assertSame([30, 7, 0], $this->associazione->fresh()->certificatiMedici()->promemoria);
    }

    /** @return array{0: Utente, 1: Tessera, 2: Evento} */
    private function preparaCheckin(bool $obbligatorio): array
    {
        $admin = $this->creaAdmin($this->associazione);
        $this->associazione->certificatiMedici()->aggiorna(['obbligatorio_checkin' => $obbligatorio]);
        $tessera = Tessera::factory()->create(['socio_id' => $this->socio->id, 'associazione_id' => $this->associazione->id]);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        return [$admin, $tessera, $evento];
    }

    public function test_senza_controllo_il_check_in_non_guarda_il_certificato(): void
    {
        [$admin, $tessera, $evento] = $this->preparaCheckin(false);

        $this->actingAs($admin)->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'tessera_id' => $tessera->id])
            ->assertOk()->assertJson(['success' => true]);
    }

    public function test_con_controllo_il_check_in_rifiuta_senza_certificato_valido(): void
    {
        [$admin, $tessera, $evento] = $this->preparaCheckin(true);
        $richiesta = fn () => $this->actingAs($admin)->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'tessera_id' => $tessera->id]);

        $richiesta()->assertStatus(400)->assertJson(['success' => false, 'code' => 'certificato_non_valido']);

        $this->documento(-1);
        $this->documento(30, 'certificato_medico', ['data_scadenza' => null]);
        $this->documento(30, 'documento_identita');
        $richiesta()->assertStatus(400)->assertJson(['code' => 'certificato_non_valido']);

        $this->documento(0, 'certificato_medico');
        $richiesta()->assertOk()->assertJson(['success' => true]);
    }

    public function test_un_certificato_cancellato_non_vale(): void
    {
        [$admin, $tessera, $evento] = $this->preparaCheckin(true);
        $this->documento(60)->delete();

        $this->actingAs($admin)->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'tessera_id' => $tessera->id])
            ->assertStatus(400)->assertJson(['code' => 'certificato_non_valido']);
    }

    private function biglietto(Evento $evento, int $posti): Prenotazione
    {
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);

        return Prenotazione::factory()->create([
            'evento_id' => $evento->id,
            'associazione_id' => $this->associazione->id,
            'account_id' => $account->id,
            'posti' => $posti,
        ]);
    }

    public function test_il_biglietto_fa_entrare_gli_ospiti_ma_non_il_socio_senza_certificato(): void
    {
        $this->socio->update(['stato' => Socio::STATO_ATTIVO]);
        [$admin, , $evento] = $this->preparaCheckin(true);
        $prenotazione = $this->biglietto($evento, 3);
        $scansione = fn () => $this->actingAs($admin)->postJson('/biglietti/checkin', ['qr_token' => $prenotazione->qr_token]);

        $scansione()->assertOk()->assertJson(['success' => true, 'posti_registrati' => 2]);
        $this->assertSame(2, (int) $prenotazione->fresh()->posti_entrati);
        $this->assertFalse(EventoPartecipante::withoutGlobalScopes()->where('evento_id', $evento->id)->where('socio_id', $this->socio->id)
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)->exists());

        // Rilettura: restano fuori solo il socio e il suo posto
        $scansione()->assertStatus(400)->assertJson(['success' => false, 'code' => 'certificato_non_valido']);

        // Con il certificato in regola entra anche lui
        $this->documento(30);
        $scansione()->assertOk()->assertJson(['success' => true, 'posti_registrati' => 1]);
        $this->assertSame(3, (int) $prenotazione->fresh()->posti_entrati);
        $this->assertTrue(EventoPartecipante::withoutGlobalScopes()->where('evento_id', $evento->id)->where('socio_id', $this->socio->id)
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)->exists());
    }

    public function test_biglietto_del_solo_socio_senza_certificato_viene_rifiutato(): void
    {
        $this->socio->update(['stato' => Socio::STATO_ATTIVO]);
        [$admin, , $evento] = $this->preparaCheckin(true);
        $prenotazione = $this->biglietto($evento, 1);

        $this->actingAs($admin)->postJson('/biglietti/checkin', ['qr_token' => $prenotazione->qr_token])
            ->assertStatus(400)->assertJson(['code' => 'certificato_non_valido']);
        $this->assertNull($prenotazione->fresh()->checkin_at);
    }

    public function test_senza_controllo_il_biglietto_fa_entrare_tutti(): void
    {
        $this->socio->update(['stato' => Socio::STATO_ATTIVO]);
        [$admin, , $evento] = $this->preparaCheckin(false);
        $prenotazione = $this->biglietto($evento, 2);

        $this->actingAs($admin)->postJson('/biglietti/checkin', ['qr_token' => $prenotazione->qr_token])
            ->assertOk()->assertJson(['posti_registrati' => 2]);
    }
}
