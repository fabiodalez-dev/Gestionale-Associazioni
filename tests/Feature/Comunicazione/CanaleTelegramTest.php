<?php

namespace Tests\Feature\Comunicazione;

use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Corso;
use App\Models\Evento;
use App\Services\Comunicazione\CanaleTelegram;
use App\Settings\TelegramSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/** Comunicazioni ed eventi pubblici sul canale Telegram dell'associazione (#288). */
class CanaleTelegramTest extends ComunicazioneTestCase
{
    private const TOKEN = '123456789:AAabcdefghijklmnopqrstuvwxyz_-01234';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function attiva(): void
    {
        TelegramSettings::per($this->associazione)->aggiorna(['attivo' => true, 'canale' => '@circolo', 'token_cifrato' => Crypt::encryptString(self::TOKEN)]);
    }

    private function risponde(int $stato = 200, bool $ok = true): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => $ok], $stato)]);
    }

    /** @param  array<string, mixed>  $dati */
    private function annuncio(array $dati = []): Annuncio
    {
        return Annuncio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => 'Festa di primavera', 'corpo_html' => '<style>p{color:red}</style><p>Porta&nbsp;un <b>amico</b> &amp; divertiti</p><p>Ingresso libero</p>']);
    }

    /** @param  array<string, mixed>  $dati */
    private function evento(array $dati = []): Evento
    {
        return Evento::factory()->pubblicato()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => 'Gita al lago', 'data_evento' => '2027-05-02 09:30:00', 'luogo' => 'Bracciano', 'descrizione' => 'Pranzo al sacco']);
    }

    /** @return string la versione da rimandare per confermare */
    private function anteprima(string $url): string
    {
        preg_match('/name="versione" value="([0-9a-f]{64})"/', (string) $this->get($url)->assertOk()->getContent(), $trovata);

        return $trovata[1];
    }

    public function test_si_configura_con_il_token_cifrato_e_mai_mostrato(): void
    {
        $this->get('/configurazioni?section=telegram')->assertOk()->assertSee('Spento')->assertDontSee('Invia messaggio di prova</button>', false);
        $this->post('/configurazioni/telegram', ['attivo' => '1', 'canale' => '@circolo'])->assertSessionHas('warning');
        $this->assertFalse(TelegramSettings::per($this->associazione)->attivo);

        $this->post('/configurazioni/telegram', ['attivo' => '1', 'canale' => '@circolo', 'bot_token' => self::TOKEN])->assertSessionHas('success');
        $salvate = TelegramSettings::per($this->associazione->fresh());
        $this->assertTrue($salvate->attivoEConfigurato());
        $this->assertSame(self::TOKEN, $salvate->token());
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode(DB::table('settings')->get()));
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode(DB::table('activity_log')->get()));
        $this->get('/configurazioni?section=telegram')->assertOk()->assertSee('Attivo')->assertDontSee(self::TOKEN);

        // Vuoto: resta; tolto: si spegne
        $this->post('/configurazioni/telegram', ['attivo' => '1', 'canale' => '-1001234567890'])->assertSessionHas('success');
        $this->assertSame(self::TOKEN, TelegramSettings::per($this->associazione->fresh())->token());
        $this->post('/configurazioni/telegram', ['attivo' => '1', 'canale' => '@circolo', 'rimuovi_token' => '1'])->assertSessionHas('warning');
        $this->assertNull(TelegramSettings::per($this->associazione->fresh())->token());
        $this->assertFalse(TelegramSettings::per($this->associazione->fresh())->attivo);
    }

    public function test_canale_e_token_strani_non_si_salvano(): void
    {
        foreach (['circolo', '@a b', '12345', '-123', 'https://t.me/circolo'] as $canale) {
            $this->post('/configurazioni/telegram', ['attivo' => '1', 'canale' => $canale, 'bot_token' => self::TOKEN])->assertSessionHasErrors('canale');
        }
        $this->post('/configurazioni/telegram', ['canale' => '@circolo', 'bot_token' => '123456:abc/../../altro?x=1'])->assertSessionHasErrors('bot_token')->assertSessionMissing('_old_input.bot_token');
        $this->assertNull(TelegramSettings::per($this->associazione->fresh())->token());
    }

    public function test_solo_chi_gestisce_le_impostazioni_configura_e_prova(): void
    {
        $this->attiva();
        $this->actingAs($this->creaOperatore());
        $this->post('/configurazioni/telegram', ['canale' => '@altro'])->assertForbidden();
        $this->post('/configurazioni/telegram/prova')->assertForbidden();
        $this->assertSame('@circolo', TelegramSettings::per($this->associazione->fresh())->canale);
    }

    public function test_il_messaggio_di_prova(): void
    {
        $this->post('/configurazioni/telegram/prova')->assertSessionHas('error');
        $this->attiva();
        $this->risponde();
        $this->post('/configurazioni/telegram/prova')->assertSessionHas('success');
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.telegram.org/bot'.self::TOKEN.'/sendMessage' && $r['chat_id'] === '@circolo' && str_contains($r['text'], $this->associazione->nome));
    }

    public function test_una_comunicazione_si_vede_e_poi_si_invia_una_volta(): void
    {
        $this->attiva();
        $annuncio = $this->annuncio();
        $modificato = $annuncio->fresh()->updated_at;
        $url = "/annunci/{$annuncio->id}/telegram";
        $this->get('/annunci')->assertOk()->assertSee($url)->assertDontSee('Sul canale');
        $versione = $this->anteprima($url);
        $this->risponde();

        $this->travel(5)->minutes();
        $this->post($url, ['versione' => $versione])->assertRedirect('/annunci')->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r['text'] === "Festa di primavera\n\nPorta un amico & divertiti\nIngresso libero\n\n".route('pubblico.novita', [$this->associazione->slug, 'annuncio' => $annuncio->id]) && ! isset($r['parse_mode']));
        $this->assertNotNull($annuncio->fresh()->telegram_inviato_at);
        $this->assertTrue($modificato->equalTo($annuncio->fresh()->updated_at));
        $this->assertDatabaseHas('activity_log', ['event' => 'inviato', 'subject_id' => $annuncio->id, 'causer_id' => $this->admin->id]);
        $this->get('/annunci')->assertSee('Sul canale');

        // Secondo clic con la stessa pagina: niente doppione
        $this->post($url, ['versione' => $versione])->assertRedirect($url)->assertSessionHas('warning');
        Http::assertSentCount(1);

        // Di nuovo solo con la conferma
        $nuova = $this->anteprima($url);
        $this->get($url)->assertSee('Già inviato il');
        $this->post($url, ['versione' => $nuova])->assertSessionHasErrors('di_nuovo');
        Http::assertSentCount(1);
        $this->post($url, ['versione' => $nuova, 'di_nuovo' => '1'])->assertSessionHas('success');
        Http::assertSentCount(2);
    }

    public function test_se_il_testo_cambia_dopo_l_anteprima_non_parte(): void
    {
        $this->attiva();
        $annuncio = $this->annuncio();
        $url = "/annunci/{$annuncio->id}/telegram";
        $versione = $this->anteprima($url);
        $annuncio->update(['titolo' => 'Altro titolo']);
        $this->post($url, ['versione' => $versione])->assertRedirect($url)->assertSessionHas('warning');
        $this->post($url)->assertSessionHasErrors('versione');
        $this->assertNull($annuncio->fresh()->telegram_inviato_at);
    }

    public function test_un_evento_con_data_luogo_e_annullo(): void
    {
        $this->attiva();
        $evento = $this->evento();
        $url = "/eventi/{$evento->id}/telegram";
        $this->get('/eventi')->assertOk()->assertSee($url);
        $this->risponde();
        $this->post($url, ['versione' => $this->anteprima($url)])->assertRedirect('/eventi')->assertSessionHas('success');
        $link = route('pubblico.eventi.show', [$this->associazione->slug, $evento->id]);
        Http::assertSent(fn (Request $r) => $r['text'] === "Gita al lago\n\nQuando: 02/05/2027 alle 09:30\nDove: Bracciano\n\nPranzo al sacco\n\n".$link);

        $evento->forceFill(['annullato_at' => now(), 'avviso_cambio' => 'Piove'])->save();
        $testo = CanaleTelegram::testo($evento->fresh(), $this->associazione);
        $this->assertStringStartsWith('Annullato: Gita al lago', $testo);
        $this->assertStringContainsString("\n\nPiove\n\n", $testo);

        // Senza mini-sito niente link
        $this->associazione->forceFill(['frontend_pubblico_attivo' => false])->save();
        $this->assertStringNotContainsString('http', CanaleTelegram::testo($evento->fresh(), $this->associazione->fresh()));
    }

    public function test_il_link_segue_la_comunicazione_e_non_apre_quelle_riservate(): void
    {
        $annuncio = $this->annuncio(['pubblicato_dal' => Annuncio::adesso()->subDays(2)]);
        $novita = fn (string $id): string => route('pubblico.novita', [$this->associazione->slug, 'annuncio' => $id]);
        $this->get($novita($annuncio->id))->assertRedirect(route('pubblico.novita', $this->associazione->slug).'#annuncio-'.$annuncio->id);
        for ($i = 0; $i < 10; $i++) {
            $this->annuncio(['titolo' => "Nuova $i", 'pubblicato_dal' => Annuncio::adesso()->subDay()]);
        }
        $this->get($novita($annuncio->id))->assertRedirect(route('pubblico.novita', [$this->associazione->slug, 'page' => 2]).'#annuncio-'.$annuncio->id);
        $this->get(route('pubblico.novita', [$this->associazione->slug, 'page' => 2]))->assertOk()->assertSee('id="annuncio-'.$annuncio->id.'"', false);

        foreach ([$this->annuncio(['solo_soci' => true, 'titolo' => 'Riservata'])->id, 'boh'] as $id) {
            $this->get($novita($id))->assertOk()->assertDontSee('Riservata');
        }
    }

    public function test_la_descrizione_di_un_evento_e_testo_e_non_html(): void
    {
        $testo = CanaleTelegram::testo($this->evento(['descrizione' => 'Ragazzi <18 anni gratis. Prenotazione obbligatoria, costo > 5 & <b>']), $this->associazione);
        $this->assertStringContainsString("\n\nRagazzi <18 anni gratis. Prenotazione obbligatoria, costo > 5 & <b>\n\n", $testo);
    }

    public function test_una_convocazione_pubblica_ha_data_e_luogo_e_i_testi_lunghi_si_accorciano(): void
    {
        $annuncio = $this->annuncio(['tipo' => Annuncio::TIPO_CONVOCAZIONE, 'data_assemblea' => '2027-04-20 18:00:00', 'luogo_assemblea' => 'Sede', 'titolo' => str_repeat('T', 255), 'corpo_html' => '<p>'.str_repeat('parola ', 2000).'</p>']);
        $testo = CanaleTelegram::testo($annuncio, $this->associazione);
        $this->assertStringContainsString("Quando: 20/04/2027 alle 18:00\nDove: Sede", $testo);
        $this->assertStringContainsString('…', $testo);
        $this->assertLessThan(4096, mb_strlen($testo));
    }

    public function test_quello_che_non_e_di_tutti_non_si_invia(): void
    {
        $this->attiva();
        $corso = Corso::create(['associazione_id' => $this->associazione->id, 'nome' => 'Yoga', 'stato' => Corso::STATO_ATTIVO]);
        $chiusi = [
            'annunci' => [$this->annuncio(['solo_soci' => true]), $this->annuncio(['pubblicato_dal' => null]), $this->annuncio(['pubblicato_dal' => Annuncio::adesso()->addDay()]), $this->annuncio(['pubblicato_al' => Annuncio::adesso()->subHour()])],
            'eventi' => [$this->evento(['solo_soci' => true]), $this->evento(['stato_pubblicazione' => 'bozza']), $this->evento(['corso_id' => $corso->id])],
        ];
        foreach ($chiusi as $tipo => $elementi) {
            foreach ($elementi as $elemento) {
                $url = "/{$tipo}/{$elemento->id}/telegram";
                $this->get("/{$tipo}")->assertOk()->assertDontSee($url);
                $this->get($url)->assertRedirect("/{$tipo}")->assertSessionHas('error');
                $this->post($url, ['versione' => str_repeat('a', 64)])->assertRedirect("/{$tipo}")->assertSessionHas('error');
            }
        }
        Http::assertNothingSent();
    }

    public function test_spento_non_c_e_e_ogni_associazione_ha_il_suo(): void
    {
        $annuncio = $this->annuncio();
        $url = "/annunci/{$annuncio->id}/telegram";
        $this->get('/annunci')->assertOk()->assertDontSee($url);
        $this->get($url)->assertNotFound();
        $this->post($url, ['versione' => 'x'])->assertNotFound();

        $this->attiva();
        $this->actingAs($this->creaOperatore())->get($url)->assertForbidden();
        $this->post($url, ['versione' => 'x'])->assertForbidden();

        $altra = Associazione::factory()->create();
        $this->actingAs($this->creaAdminPer($altra))->withSession(['associazione_id' => $altra->id]);
        $this->get($url)->assertNotFound();
        $this->post($url, ['versione' => 'x'])->assertNotFound();
        $this->assertFalse(TelegramSettings::per($altra)->configurato());
    }

    /** @return array<string, array{int, string}> */
    public static function rifiuti(): array
    {
        return ['token' => [401, 'token'], 'canale' => [400, 'nome del canale'], 'non amministratore' => [403, 'amministratori'], 'troppi' => [429, 'Troppi messaggi'], 'guasto' => [502, 'non ha confermato'], 'risposta strana' => [200, 'non ha confermato']];
    }

    #[DataProvider('rifiuti')]
    public function test_se_telegram_rifiuta_si_spiega_e_non_risulta_inviato(int $stato, string $motivo): void
    {
        $this->attiva();
        $annuncio = $this->annuncio();
        $url = "/annunci/{$annuncio->id}/telegram";
        $versione = $this->anteprima($url);
        $this->risponde($stato, false);
        $this->post($url, ['versione' => $versione])->assertRedirect($url);
        $this->assertStringContainsString($motivo, (string) session('error'));
        $this->assertNonInviato($annuncio);
        Http::assertSentCount(1);
    }

    public function test_senza_risposta_l_esito_e_incerto_e_il_token_non_esce(): void
    {
        Exceptions::fake();
        $this->attiva();
        $annuncio = $this->annuncio();
        $url = "/annunci/{$annuncio->id}/telegram";
        $versione = $this->anteprima($url);
        $chiamate = 0;
        Http::fake(function (Request $r) use (&$chiamate): never {
            $chiamate++;
            throw new ConnectionException('cURL error 28 for '.$r->url());
        });
        $this->post($url, ['versione' => $versione])->assertRedirect($url)->assertSessionHas('error', CanaleTelegram::INCERTO);
        $this->assertNonInviato($annuncio);
        // Il secondo clic della stessa pagina non riparte da solo; dopo aver riguardato si può
        $this->post($url, ['versione' => $versione])->assertRedirect($url)->assertSessionHas('warning');
        $this->assertSame(1, $chiamate);
        $this->assertNotSame($versione, $this->anteprima($url));
        Exceptions::assertNothingReported();
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode(session()->all()));
    }

    private function assertNonInviato(Model $elemento): void
    {
        $this->assertNull($elemento->fresh()->getAttribute('telegram_inviato_at'));
        $this->assertDatabaseMissing('activity_log', ['event' => 'inviato', 'subject_id' => $elemento->getKey()]);
    }

    public function test_un_token_che_non_si_legge_piu_spegne_il_canale(): void
    {
        // Per esempio dopo un cambio di APP_KEY
        TelegramSettings::per($this->associazione)->aggiorna(['attivo' => true, 'canale' => '@circolo', 'token_cifrato' => 'non-cifrato']);
        $scelte = TelegramSettings::per($this->associazione->fresh());
        $this->assertNull($scelte->token());
        $this->assertFalse($scelte->attivoEConfigurato());
        $this->get('/configurazioni?section=telegram')->assertOk()->assertSee('Spento');
    }
}
