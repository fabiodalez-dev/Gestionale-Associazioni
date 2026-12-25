<?php

namespace Tests\Feature\EventiVita;

use App\Jobs\ConsegnaWebhook;
use App\Models\Account;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\CalendarioFeedToken;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Sondaggio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Notifications\Struttura\ConvocazioneRiunioneNotification;
use App\Services\Calendario\CalendarioEsterno;
use App\Services\Calendario\GoogleCalendarSpatie;
use App\Services\Struttura\AssembleaService;
use App\Services\Struttura\VotoAssembleaService;
use App\Services\Struttura\VotoNonValidoException;
use App\Settings\GoogleCalendarSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Calendario\CalendarioFinto;
use Tests\TestCase;

/** Eventi, riunioni e turni si scrivono in ora italiana; l'app lavora in UTC. */
class OraEventiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->associazione = Associazione::factory()->create(['slug' => 'circolo-orologio', 'attiva' => true, 'frontend_pubblico_attivo' => true]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: string}> giorno e ore di differenza da UTC */
    public static function stagioni(): array
    {
        return ['ora solare' => ['2027-02-10', '+01:00'], 'ora legale' => ['2027-07-10', '+02:00']];
    }

    #[DataProvider('stagioni')]
    public function test_il_file_ics_porta_l_istante_vero(string $giorno, string $fuso): void
    {
        $this->alle("{$giorno}T10:15:00Z");
        $evento = $this->evento($giorno, ['data_fine' => "{$giorno} 23:30:00"]);

        $ics = (string) $this->get("/a/circolo-orologio/eventi/{$evento->id}/evento.ics")->assertOk()->getContent();

        $this->assertStringContainsString('DTSTART:'.$this->utc("{$giorno}T21:00:00{$fuso}"), $ics);
        $this->assertStringContainsString('DTEND:'.$this->utc("{$giorno}T23:30:00{$fuso}"), $ics);
        // L'ultima modifica è già in UTC
        $this->assertStringContainsString('DTSTAMP:'.$this->utc("{$giorno}T10:15:00Z"), $ics);
    }

    #[DataProvider('stagioni')]
    public function test_il_calendario_personale_porta_turni_e_riunioni_all_ora_giusta(string $giorno, string $fuso): void
    {
        $this->alle("{$giorno}T06:00:00Z");
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => $giorno, 'ora_inizio' => '09:00', 'ora_fine' => '12:00']);
        TurnoAssegnazione::factory()->create([
            'associazione_id' => $this->associazione->id, 'turno_id' => $turno->id, 'socio_id' => $socio->id, 'stato' => TurnoAssegnazione::STATO_CONFERMATO,
        ]);
        $this->convoca($this->assemblea("{$giorno} 18:00:00"), $socio);

        $ics = (string) $this->get('/calendario/'.CalendarioFeedToken::genera($socio, $this->associazione->id).'.ics')->assertOk()->getContent();

        foreach (['DTSTART' => ['09:00', '18:00'], 'DTEND' => ['12:00', '20:00']] as $campo => $ore) {
            foreach ($ore as $ora) {
                $this->assertStringContainsString($campo.':'.$this->utc("{$giorno}T{$ora}:00{$fuso}"), $ics);
            }
        }
    }

    #[DataProvider('stagioni')]
    public function test_google_calendar_riceve_l_istante_con_il_fuso(string $giorno, string $fuso): void
    {
        $google = new CalendarioFinto;
        $this->app->instance(CalendarioEsterno::class, $google);
        [$cifrate, $email] = GoogleCalendarSettings::cifraCredenziali('{"type":"service_account","client_email":"sync@progetto.iam.gserviceaccount.com","private_key":"-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----\n","client_id":"1"}');
        GoogleCalendarSettings::per($this->associazione)->aggiorna([
            'attiva' => true, 'calendar_id' => 'cal@group.calendar.google.com', 'credenziali_cifrate' => $cifrate, 'service_account_email' => $email,
        ]);

        $senzaFine = $this->evento($giorno)->fresh();
        $conFine = $this->evento($giorno, ['data_fine' => "{$giorno} 22:15:00"])->fresh();

        $dati = $google->eventi[$senzaFine->google_event_id];
        $this->assertSame("{$giorno}T21:00:00{$fuso}", $dati['inizio']->toRfc3339String());
        $this->assertSame("{$giorno}T23:00:00{$fuso}", $dati['fine']->toRfc3339String());
        $this->assertSame("{$giorno}T22:15:00{$fuso}", $google->eventi[$conFine->google_event_id]['fine']->toRfc3339String());

        // Quello che parte davvero verso Google
        $orario = (fn () => $this->orario($dati['inizio']))->call(new GoogleCalendarSpatie);
        $this->assertSame(["{$giorno}T21:00:00{$fuso}", 'Europe/Rome'], [$orario->getDateTime(), $orario->getTimeZone()]);
    }

    #[DataProvider('stagioni')]
    public function test_i_dati_strutturati_portano_il_fuso(string $giorno, string $fuso): void
    {
        $this->alle("{$giorno}T10:15:00Z");
        $evento = $this->evento($giorno, ['data_fine' => "{$giorno} 23:30:00", 'capienza' => 50]);

        $dati = $this->datiStrutturati($evento);
        $this->assertSame("{$giorno}T21:00:00{$fuso}", $dati['startDate']);
        $this->assertSame("{$giorno}T23:30:00{$fuso}", $dati['endDate']);
        // Senza apertura delle iscrizioni vale la creazione, che è in UTC
        $this->assertSame("{$giorno}T10:15:00+00:00", $dati['offers']['validFrom']);

        $evento->update(['iscrizioni_dal' => "{$giorno} 09:00:00"]);
        $this->assertSame("{$giorno}T09:00:00{$fuso}", $this->datiStrutturati($evento)['offers']['validFrom']);
    }

    #[DataProvider('stagioni')]
    public function test_le_iscrizioni_aprono_e_chiudono_all_ora_italiana(string $giorno, string $fuso): void
    {
        $evento = $this->evento($giorno, ['iscrizioni_dal' => "{$giorno} 09:00:00", 'iscrizioni_al' => "{$giorno} 18:00:00"]);

        foreach (['08:59:59' => 'Le iscrizioni aprono il', '09:00:00' => null, '18:00:00' => null, '18:00:01' => 'Le iscrizioni si sono chiuse il', '21:00:01' => 'si è già svolto'] as $ora => $motivo) {
            $this->alle("{$giorno}T{$ora}{$fuso}");
            $this->assertSame($motivo === null, $evento->isPrenotabile(), $ora);
            $pagina = $this->get("/a/circolo-orologio/eventi/{$evento->id}")->assertOk();
            if ($motivo !== null) {
                $pagina->assertSee($motivo);
            }
        }
    }

    #[DataProvider('stagioni')]
    public function test_un_evento_resta_nel_catalogo_e_nell_api_fino_all_inizio(string $giorno, string $fuso): void
    {
        $evento = $this->evento($giorno);
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => str_repeat('ab12', 16), 'nome' => 'Prova', 'permessi' => ['eventi:read'], 'attiva' => true]);

        foreach (['21:00:00' => 1, '21:00:01' => 0] as $ora => $quanti) {
            $this->alle("{$giorno}T{$ora}{$fuso}");
            $pagina = $this->get('/a/circolo-orologio/eventi')->assertOk();
            $quanti === 1 ? $pagina->assertSee($evento->titolo) : $pagina->assertDontSee($evento->titolo);
            $this->getJson('/api/v1/eventi?futuri=1', ['Authorization' => 'Bearer '.str_repeat('ab12', 16)])->assertOk()->assertJsonPath('total', $quanti);
        }

        // Il formato della data non cambia: ora scritta, senza fuso
        $this->getJson('/api/v1/eventi?oggi=1', ['Authorization' => 'Bearer '.str_repeat('ab12', 16)])->assertJsonPath('eventi.0.data_evento', "{$giorno} 21:00:00");
    }

    #[DataProvider('stagioni')]
    public function test_il_termine_per_annullare_segue_l_ora_italiana(string $giorno, string $fuso): void
    {
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $evento = $this->evento($giorno, ['annullamento_entro_ore' => 2]);
        $prenotazione = Prenotazione::factory()->confermata()->create(['evento_id' => $evento->id, 'account_id' => $account->id, 'associazione_id' => $this->associazione->id]);

        foreach (['19:00:00' => true, '19:00:01' => false] as $ora => $annullabile) {
            $this->alle("{$giorno}T{$ora}{$fuso}");
            $this->actingAs($account, 'account')->get("/a/circolo-orologio/account/prenotazioni/{$prenotazione->id}")
                ->assertOk()->assertViewHas('annullabile', $annullabile);
        }
        $this->post("/a/circolo-orologio/account/prenotazioni/{$prenotazione->id}/annulla")->assertSessionHasErrors('annulla');
    }

    #[DataProvider('stagioni')]
    public function test_l_assemblea_comincia_all_ora_italiana(string $giorno, string $fuso): void
    {
        $riunione = $this->assemblea("{$giorno} 18:00:00", ['partecipazione_remota' => true, 'seconda_convocazione_at' => "{$giorno} 19:00:00"]);
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $partecipante = $this->convoca($riunione, $socio);

        $this->alle("{$giorno}T17:59:59{$fuso}");
        try {
            app(VotoAssembleaService::class)->partecipaDaRemoto($riunione, $socio);
            $this->fail('Presenza accettata prima della convocazione.');
        } catch (VotoNonValidoException) {
            $this->assertFalse($partecipante->fresh()->isPresente());
        }

        $this->alle("{$giorno}T18:00:00{$fuso}");
        app(VotoAssembleaService::class)->partecipaDaRemoto($riunione, $socio);
        $this->assertTrue($partecipante->fresh()->isPresente());
        $this->assertSame('18:00', $partecipante->fresh()->oraPresenza());
        $this->assertFalse(app(AssembleaService::class)->quorum($riunione)['seconda']['iniziata']);

        $this->alle("{$giorno}T19:00:00{$fuso}");
        $this->assertTrue(app(AssembleaService::class)->quorum($riunione)['seconda']['iniziata']);
        $this->assertSame("{$giorno}T18:00:00{$fuso}", (new ConvocazioneRiunioneNotification($riunione))->toArray($socio)['data_ora']);
    }

    #[DataProvider('stagioni')]
    public function test_il_webhook_porta_la_data_con_il_fuso(string $giorno, string $fuso): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sito', 'url' => 'https://hooks.example.com/x', 'segreto' => 'prova', 'eventi' => ['evento.pubblicato']]);
        $this->alle("{$giorno}T10:15:00Z");
        $this->evento($giorno);

        $contenuto = json_decode((string) WebhookConsegna::allTenants()->sole()->contenuto, true);
        $this->assertSame("{$giorno}T21:00:00{$fuso}", $contenuto['dati']['data_evento']);
        $this->assertSame("{$giorno}T10:15:00+00:00", $contenuto['creato_il']);
    }

    public function test_i_promemoria_restano_attaccati_al_cambio_dell_ora(): void
    {
        $comando = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'prenotazioni:promemoria-eventi'));

        $this->assertSame(['30 8 * * *', 'Europe/Rome'], [$comando->expression, (string) $comando->timezone]);
    }

    #[DataProvider('stagioni')]
    public function test_un_sondaggio_apre_e_chiude_all_ora_italiana(string $giorno, string $fuso): void
    {
        $sondaggio = Sondaggio::factory()->create(['associazione_id' => $this->associazione->id, 'aperto_dal' => "$giorno 18:00", 'aperto_al' => "$giorno 20:00"]);

        foreach (['17:59' => false, '18:01' => true, '19:59' => true, '20:01' => false] as $ora => $aperto) {
            $this->alle("{$giorno}T{$ora}:00{$fuso}");
            $this->assertSame($aperto, $sondaggio->isAperto(), $ora);
            $this->assertSame($aperto, Sondaggio::allTenants()->aperti()->whereKey($sondaggio->id)->exists(), $ora);
        }
    }

    /** @param  array<string, mixed>  $altro */
    private function evento(string $giorno, array $altro = []): Evento
    {
        return Evento::factory()->pubblicato()->create($altro + ['associazione_id' => $this->associazione->id, 'titolo' => 'Concerto in piazza', 'data_evento' => "{$giorno} 21:00:00"]);
    }

    /** @param  array<string, mixed>  $altro */
    private function assemblea(string $quando, array $altro = []): Riunione
    {
        return Riunione::factory()->assemblea()->create($altro + ['associazione_id' => $this->associazione->id, 'data_ora' => $quando]);
    }

    private function convoca(Riunione $riunione, Socio $socio): RiunionePartecipante
    {
        return RiunionePartecipante::factory()->create([
            'associazione_id' => $this->associazione->id, 'riunione_id' => $riunione->id, 'socio_id' => $socio->id,
            'carica_ruolo' => null, 'avente_diritto_voto' => true, 'stato' => RiunionePartecipante::STATO_INVITATO,
        ]);
    }

    /** @return array<string, mixed> */
    private function datiStrutturati(Evento $evento): array
    {
        $pagina = (string) $this->get("/a/circolo-orologio/eventi/{$evento->id}")->assertOk()->getContent();
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $pagina, $trovato);

        return json_decode($trovato[1], true, flags: JSON_THROW_ON_ERROR);
    }

    /** L'orologio di prova resta in UTC, come quello del server. */
    private function alle(string $istante): void
    {
        $this->travelTo(CarbonImmutable::parse($istante)->utc());
    }

    private function utc(string $istante): string
    {
        return CarbonImmutable::parse($istante)->utc()->format('Ymd\THis\Z');
    }
}
