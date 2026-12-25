<?php

namespace Tests\Feature\Email;

use App\Models\Associazione;
use App\Models\SmtpSetting;
use App\Services\Email\LettoreDns;
use Illuminate\Testing\TestResponse;

/** SPF, DKIM e DMARC del dominio del mittente, con un DNS finto: nessuna richiesta in rete. */
class ControlloDominioPostaTest extends EmailTestCase
{
    private const SPF = 'v=spf1 include:_spf.fornitore.it ~all';

    private const A_POSTO = [
        'example.com' => ['google-site-verification=abc', self::SPF],
        'google._domainkey.example.com' => ['v=DKIM1; k=rsa; p=MIIBIjANBg'],
        '_dmarc.example.com' => ['v=DMARC1; p=none; rua=mailto:dmarc@example.com'],
    ];

    /** @var list<string> */
    private array $domande = [];

    /** @var array<string, list<string>> */
    private array $record = [];

    private bool $disponibile = true;

    private int $attesa = 0;

    public function test_tutto_a_posto_senza_promettere_cio_che_il_dns_non_dice(): void
    {
        $posta = $this->configuraSmtp();
        $this->dns(self::A_POSTO);

        $risposta = $this->controlla()->assertOk();
        $this->assertStati($posta, ['spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'ok']);
        $html = $risposta->json('html');
        $this->assertStringContainsString('non si può sapere se autorizza smtp.example.com: rimanda a _spf.fornitore.it', $html);
        $this->assertStringContainsString('non si può sapere se il server firma davvero', $html);

        // L'esito resta nella pagina; aprirla non interroga il DNS
        $this->domande = [];
        $this->get(route('email-impostazioni.index'))->assertOk()->assertSee('Controlla il dominio')->assertSee('La chiave «google» è pubblicata');
        $this->assertSame([], $this->domande);
    }

    public function test_spf_mancante_doppio_o_scritto_male(): void
    {
        $posta = $this->configuraSmtp();

        foreach ([
            [[], 'errore', 'Oggi non c&#039;è'],
            [[self::SPF, 'v=spf1 a -all'], 'errore', 'vanno uniti in uno solo'],
            [['v=spf1 mx +all'], 'errore', 'autorizza chiunque'],
            [['v=spf1 '.implode(' ', array_map(fn (int $i): string => "include:s{$i}.it", range(1, 11))).' ~all'], 'errore', 'più di 10'],
            [['v=spf1 mx ?all'], 'attenzione', 'In fondo serve «~all»'],
            [['v=spf1 redirect=_spf.fornitore.it'], 'ok', 'rimanda a _spf.fornitore.it'],
            [['v=spf10 ~all'], 'errore', 'Manca'],
            [['v=spf1 -all'], 'errore', 'non autorizza nessun server'],
            [['v=spf1 ?mx redirect=_spf.fornitore.it ~all'], 'errore', 'non autorizza nessun server'],
        ] as [$record, $stato, $testo]) {
            $this->dns([...self::A_POSTO, 'example.com' => $record]);
            $html = $this->controlla()->json('html');
            $this->assertStati($posta, ['spf' => $stato, 'dkim' => 'ok', 'dmarc' => 'ok']);
            $this->assertStringContainsString($testo, $html);
        }
    }

    public function test_dkim_si_verifica_solo_con_il_selettore(): void
    {
        $posta = $this->configuraSmtp();
        $this->dns([...self::A_POSTO, 'google._domainkey.example.com' => [], 'posta2026._domainkey.example.com' => ['v=DKIM1; p=MIIB'], 'vecchia._domainkey.example.com' => ['v=DKIM1; p=']]);

        // Con i nomi comuni non si trova: non è un errore, non si può sapere
        $this->controlla();
        $this->assertStati($posta, ['spf' => 'ok', 'dkim' => 'ignoto', 'dmarc' => 'ok']);

        foreach (['posta2026' => 'ok', 'vecchia' => 'errore', 'inesistente' => 'errore'] as $selettore => $stato) {
            $this->domande = [];
            $this->controlla($selettore)->assertOk();
            $this->assertStati($posta, ['spf' => 'ok', 'dkim' => $stato, 'dmarc' => 'ok']);
            $this->assertSame(["{$selettore}._domainkey.example.com"], array_values(preg_grep('/_domainkey/', $this->domande)));
        }
        $this->assertSame('inesistente', $posta->fresh()->dkim_selettore);

        $this->controlla('a b/../c')->assertUnprocessable()->assertJsonValidationErrors('dkim_selettore');
    }

    public function test_una_chiave_revocata_non_nasconde_quella_valida(): void
    {
        $posta = $this->configuraSmtp();
        $dkim = fn (array $chiavi): array => [...self::A_POSTO, 'google._domainkey.example.com' => [], ...$chiavi];
        $vuota = ['v=DKIM1; p='];

        // «default» si prova per primo, «selector2» dopo
        $this->dns($dkim(['default._domainkey.example.com' => $vuota, 'selector2._domainkey.example.com' => ['v=DKIM1; p=MIIB']]));
        $this->assertStringContainsString('La chiave «selector2» è pubblicata', $this->controlla()->json('html'));
        $this->assertStati($posta, ['spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'ok']);

        // Revocata quella trovata l'altra volta, ma ce n'è una nuova
        $this->dns($dkim(['selector2._domainkey.example.com' => $vuota, 's1._domainkey.example.com' => ['v=DKIM1; p=MIIB']]));
        $this->assertStringContainsString('La chiave «s1» è pubblicata', $this->controlla()->json('html'));

        // Nessuna valida: allora la revoca si dice
        $this->dns($dkim(['s1._domainkey.example.com' => $vuota]));
        $this->assertStringContainsString('La chiave «s1» è stata revocata', $this->controlla()->json('html'));
        $this->assertStati($posta, ['spf' => 'ok', 'dkim' => 'errore', 'dmarc' => 'ok']);
    }

    public function test_dmarc_assente_non_valido_o_del_dominio_principale(): void
    {
        $posta = $this->configuraSmtp();
        foreach ([[[], 'attenzione'], [['v=DMARC1; rua=mailto:a@example.com'], 'errore'], [['v=DMARC1; p=none', 'v=DMARC1; p=reject'], 'errore'], [['v=DMARC1;p=reject'], 'ok']] as [$record, $stato]) {
            $this->dns([...self::A_POSTO, '_dmarc.example.com' => $record]);
            $this->controlla();
            $this->assertStati($posta, ['spf' => 'ok', 'dkim' => 'ok', 'dmarc' => $stato]);
        }

        $posta->update(['from_email' => 'info@soci.example.com']);
        $this->dns(self::A_POSTO);
        $this->controlla();
        $this->assertStati($posta, ['spf' => 'errore', 'dkim' => 'ignoto', 'dmarc' => 'ok']);
    }

    public function test_mittente_gratuito_spedito_da_un_altro_server(): void
    {
        $posta = $this->configuraSmtp();
        $this->dns(self::A_POSTO);

        foreach ([['a@gmail.com', 'smtp.example.com', 'errore'], ['a@libero.it', 'smtp.gmail.com', 'errore'], ['a@gmail.com', 'smtp.gmail.com', 'ok'], ['a@gmail.com', 'smtp.finto-gmail.com', 'errore']] as [$mittente, $server, $stato]) {
            $posta->update(['from_email' => $mittente, 'smtp_host' => $server]);
            $this->controlla()->assertOk();
            $esito = $posta->fresh()->controllo_dominio;
            $this->assertSame([$stato, []], [$esito['avvisi'][0]['stato'], $esito['voci']]);
        }
        $this->assertSame([], $this->domande);
    }

    public function test_mittente_di_un_dominio_diverso_da_quello_che_firma(): void
    {
        $posta = $this->configuraSmtp();
        $this->dns(self::A_POSTO);

        $posta->update(['smtp_user' => 'casella@altrodominio.it']);
        $this->assertStringContainsString('ti colleghi al server con un indirizzo di altrodominio.it', $this->controlla()->json('html'));

        $posta->update(['smtp_user' => 'casella@posta.example.com']);
        $this->controlla();
        $this->assertSame([], $posta->fresh()->controllo_dominio['avvisi']);
    }

    public function test_dns_disattivato_o_che_non_risponde(): void
    {
        $posta = $this->configuraSmtp();

        $this->dns(self::A_POSTO, disponibile: false);
        $this->actingAs($this->admin)->get(route('email-impostazioni.index'))->assertOk()->assertSee('dns_get_record')->assertSee('Mostra originale');
        $this->assertStringContainsString('dns_get_record', $this->controlla()->assertOk()->json('html'));
        $this->assertNull($posta->fresh()->controllo_dominio_il);
        $this->artisan('email:controlla-domini')->assertSuccessful();

        // Ogni domanda dura 5 secondi e non ha risposta: dopo il tetto non se ne fanno altre
        $this->freezeTime();
        $this->dns([], attesa: 5);
        $this->controlla()->assertOk();
        $this->assertStati($posta, ['spf' => 'ignoto', 'dkim' => 'ignoto', 'dmarc' => 'ignoto']);
        $this->assertCount(2, $this->domande);
    }

    public function test_il_testo_del_dns_non_diventa_html(): void
    {
        $this->configuraSmtp();
        $this->dns([...self::A_POSTO, 'example.com' => ['v=spf1 include:<script>alert(1)</script> ~all']]);

        $this->assertStringNotContainsString('<script>', $this->controlla()->json('html'));
    }

    public function test_il_controllo_mensile_avvisa_solo_se_cambia_qualcosa(): void
    {
        $posta = $this->configuraSmtp();
        $mai = $this->configuraSmtp(Associazione::factory()->create());
        $this->dns(self::A_POSTO);
        $this->controlla();
        $avviso = 'Il dominio di posta è cambiato';

        // Prima di un mese non si ripete
        $this->domande = [];
        $this->travel(20)->days();
        $this->artisan('email:controlla-domini')->assertSuccessful();
        $this->assertSame([], $this->domande);

        // Uguale a prima, poi un DNS muto: nessun avviso e resta l'esito buono
        $this->travel(15)->days();
        $this->artisan('email:controlla-domini')->assertSuccessful();
        $this->assertNotSame([], $this->domande);
        $this->travel(32)->days();
        $this->dns([]);
        $this->artisan('email:controlla-domini')->assertSuccessful();
        $this->assertStati($posta, ['spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'ok']);
        $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertDontSee($avviso);

        // L'SPF sparisce: avviso per chi gestisce la posta, anche dopo il controllo seguente
        $this->dns([...self::A_POSTO, 'example.com' => []]);
        foreach ([1, 2] as $mese) {
            $this->travel(32)->days();
            $this->artisan('email:controlla-domini')->assertSuccessful();
            $this->actingAs($this->admin)->get('/dashboard')->assertSee($avviso)->assertSee('SPF: Manca');
        }
        $this->assertCount(1, $posta->fresh()->controllo_dominio['cambiati']);
        $this->actingAs($this->creaOperatore())->get('/dashboard')->assertOk()->assertDontSee($avviso);
        $this->actingAs($this->creaAdminPer($mai->associazione))->get('/dashboard')->assertOk()->assertDontSee($avviso);
        $this->assertNull($mai->fresh()->controllo_dominio_il);

        // Chi ripete il controllo ha visto: l'avviso si toglie
        $this->controlla();
        $this->actingAs($this->admin)->get('/dashboard')->assertDontSee($avviso);
    }

    public function test_il_controllo_mensile_si_accorge_se_sparisce_la_chiave_dkim(): void
    {
        $posta = $this->configuraSmtp();
        $this->dns(self::A_POSTO);
        $this->controlla()->assertOk();
        $senzaChiave = array_diff_key(self::A_POSTO, ['google._domainkey.example.com' => 1]);

        // Il selettore è vuoto: la chiave l'aveva trovata fra i nomi comuni
        $this->dns($senzaChiave);
        foreach ([1, 2] as $mese) {
            $this->travel(32)->days();
            $this->artisan('email:controlla-domini')->assertSuccessful();
            $this->assertStati($posta, ['spf' => 'ok', 'dkim' => 'errore', 'dmarc' => 'ok']);
            $this->actingAs($this->admin)->get('/dashboard')->assertSee('La chiave «google» non c\'è più');
        }

        // Con un altro dei nomi comuni la chiave c'è: si dice quale
        $this->dns([...$senzaChiave, 'selector1._domainkey.example.com' => ['v=DKIM1; p=MIIBIjANBg']]);
        $this->travel(32)->days();
        $this->artisan('email:controlla-domini')->assertSuccessful();
        $this->assertStati($posta, ['spf' => 'ok', 'dkim' => 'ok', 'dmarc' => 'ok']);
    }

    public function test_se_cambia_il_mittente_l_esito_vecchio_non_vale(): void
    {
        $posta = $this->configuraSmtp();
        $this->dns(self::A_POSTO);
        $this->controlla();
        $posta->update(['from_email' => 'info@altro.it']);

        $this->get(route('email-impostazioni.index'))->assertSee('Il mittente o il server è cambiato')->assertDontSee('La chiave «google» è pubblicata');
    }

    public function test_permessi_e_posta_non_configurata(): void
    {
        $this->dns(self::A_POSTO);
        $this->controlla()->assertUnprocessable();

        $posta = $this->configuraSmtp();
        $this->actingAs($this->creaOperatore())->postJson(route('email-impostazioni.controlla-dominio'))->assertForbidden();
        $this->actingAs($this->creaAdminPer(Associazione::factory()->create()))->postJson(route('email-impostazioni.controlla-dominio'))->assertUnprocessable();
        $this->assertNull($posta->fresh()->controllo_dominio_il);

        // Senza JavaScript si torna alla pagina
        $this->actingAs($this->admin)->post(route('email-impostazioni.controlla-dominio'))->assertRedirect(route('email-impostazioni.index'));
        $this->assertNotNull($posta->fresh()->controllo_dominio_il);
    }

    /**
     * Il controller resta lo stesso tra una richiesta e l'altra della prova:
     * il DNS finto è uno solo e legge ogni volta le risposte di adesso.
     *
     * @param  array<string, list<string>>  $record  con un elenco vuoto il DNS non risponde
     */
    private function dns(array $record, bool $disponibile = true, int $attesa = 0): void
    {
        [$this->record, $this->disponibile, $this->attesa] = [$record, $disponibile, $attesa];

        $this->app->instance(LettoreDns::class, new class(fn (): bool => $this->disponibile, $this->rispondi(...)) extends LettoreDns
        {
            public function __construct(private readonly \Closure $acceso, private readonly \Closure $risposta) {}

            public function disponibile(): bool
            {
                return ($this->acceso)();
            }

            public function txt(string $nome): ?array
            {
                return ($this->risposta)($nome);
            }
        });
    }

    /** @return list<string>|null */
    private function rispondi(string $nome): ?array
    {
        $this->domande[] = $nome;
        if ($this->attesa > 0) {
            $this->travel($this->attesa)->seconds();
        }

        return $this->record === [] ? null : ($this->record[$nome] ?? []);
    }

    private function controlla(?string $selettore = null): TestResponse
    {
        return $this->actingAs($this->admin)->postJson(route('email-impostazioni.controlla-dominio'), ['dkim_selettore' => $selettore]);
    }

    /** @param  array<string, string>  $attesi */
    private function assertStati(SmtpSetting $posta, array $attesi): void
    {
        $this->assertSame($attesi, array_map(fn (array $voce): string => $voce['stato'], $posta->fresh()->controllo_dominio['voci']));
    }
}
