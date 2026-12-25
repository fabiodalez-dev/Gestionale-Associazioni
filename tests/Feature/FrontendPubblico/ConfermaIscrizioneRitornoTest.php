<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Associazione;
use App\Models\IscrizioneDaConfermare;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Iscrizioni\ConfermaEmailIscrizioneNotification;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Settings\ModuliSettings;
use App\Support\RitornoSito;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Honeypot\ProtectAgainstSpam;
use Tests\TestCase;

/** Pagine dopo l'invio e dopo il clic sul link, con il ritorno al sito dell'associazione (#212). */
class ConfermaIscrizioneRitornoTest extends TestCase
{
    use RefreshDatabase;

    private const SITO = 'https://www.circolo.example';

    private const DATI = [
        'nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia.neri@example.com',
        'telefono' => '+39 333 0000001', 'data_nascita' => '1992-03-15', 'privacy' => '1',
    ];

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        // Nome fisso: a caso può uscire «Giuliani e figli», che contiene il nome di chi si iscrive
        $this->associazione = Associazione::factory()->create(['slug' => 'circolo', 'nome' => 'Circolo di prova', 'frontend_pubblico_attivo' => true, 'iscrizioni_socio_aperte' => true]);
        $this->withoutMiddleware(ProtectAgainstSpam::class);
        Notification::fake();
    }

    /** @param  array<string, mixed>  $valori */
    private function impostazioni(array $valori): void
    {
        ModuliSettings::per($this->associazione)->aggiorna($valori);
    }

    private function linkRicevuto(): string
    {
        $url = '';
        Notification::assertSentOnDemand(ConfermaEmailIscrizioneNotification::class, function (ConfermaEmailIscrizioneNotification $n, array $canali, AnonymousNotifiable $a) use (&$url): bool {
            $url = $n->url;

            return $a->routes['mail'] === self::DATI['email'];
        });

        return $url;
    }

    public function test_dal_sito_esterno_al_modulo_all_email_e_ritorno_alla_pagina_giusta(): void
    {
        $this->impostazioni(['sito_web' => self::SITO]);
        $pagina = self::SITO.'/grazie?da=modulo';

        $this->get('/a/circolo/iscriviti?ritorno='.urlencode($pagina))->assertOk()
            ->assertSee('<input type="hidden" name="ritorno" value="'.e($pagina).'">', false);

        $esito = route('pubblico.iscriviti.esito', ['circolo', 'inviata', 'ritorno' => $pagina]);
        $this->post('/a/circolo/iscriviti', self::DATI + ['ritorno' => $pagina])->assertRedirect($esito);
        $this->get($esito)->assertOk()
            ->assertSee('Controlla la tua email')->assertSee(self::DATI['email'])
            ->assertSee(FormIscrizioneService::ORE_VALIDITA_CONFERMA.' ore')->assertSee('posta indesiderata')
            ->assertSee('href="'.e($pagina).'" target="_top"', false)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        // Dalla webmail, su un altro dispositivo: niente sessione
        $link = $this->linkRicevuto();
        $this->flushSession();
        $conferma = route('pubblico.iscriviti.esito', ['circolo', 'ricevuta', 'ritorno' => $pagina]);
        $this->get($link)->assertRedirect($conferma);
        $this->flushSession();
        $this->get($conferma)->assertOk()->assertSee('la richiesta è arrivata')->assertSee('href="'.e($pagina).'"', false)
            ->assertDontSee('Giulia')->assertDontSee(self::DATI['email']);
        $this->assertSame(1, RichiestaIscrizione::withoutGlobalScopes()->count());

        // Ricaricare la pagina va bene, riaprire il link spiega che è già stato usato
        $this->get($conferma)->assertOk();
        $usato = $this->get($link)->headers->get('Location');
        $this->get((string) $usato)->assertOk()->assertSee('Questo link non vale più')
            ->assertSee(route('pubblico.iscriviti', ['circolo', 'ritorno' => $pagina]));
        $this->assertSame(1, RichiestaIscrizione::withoutGlobalScopes()->count());
    }

    public function test_il_secondo_link_spiega_che_la_richiesta_c_e_gia(): void
    {
        // Modulo inviato due volte: due email, due link
        $this->post('/a/circolo/iscriviti', self::DATI);
        $this->post('/a/circolo/iscriviti', self::DATI);
        $servizio = app(FormIscrizioneService::class);
        $link = IscrizioneDaConfermare::query()->withoutGlobalScopes()->get()->map(fn (IscrizioneDaConfermare $i): string => $servizio->linkConferma($i, $this->associazione));
        $this->assertCount(2, $link);

        $this->get($link[0])->assertRedirect('/a/circolo/iscriviti/ricevuta');
        $this->flushSession();
        $this->get($link[1])->assertRedirect('/a/circolo/iscriviti/gia-presente');
        $this->flushSession();
        $this->get('/a/circolo/iscriviti/gia-presente')->assertOk()->assertSee('hai già una richiesta in attesa')->assertDontSee(self::DATI['email']);
        $this->assertSame(1, RichiestaIscrizione::withoutGlobalScopes()->count());
    }

    public function test_iscrizione_diretta_ha_la_pagina_di_benvenuto(): void
    {
        $this->associazione->update(['modalita_iscrizione' => 'diretta']);
        $this->post('/a/circolo/iscriviti', self::DATI);

        $this->get($this->linkRicevuto())->assertRedirect('/a/circolo/iscriviti/attiva');
        $this->get('/a/circolo/iscriviti/attiva')->assertOk()->assertSee('benvenuto/a!')->assertSee($this->associazione->nome);
    }

    public function test_la_pagina_dopo_l_invio_non_dice_chi_e_gia_socio_e_non_conserva_l_indirizzo(): void
    {
        $pagina = function (): string {
            $url = (string) $this->post('/a/circolo/iscriviti', self::DATI)->headers->get('Location');
            $this->assertStringNotContainsString('giulia', $url);
            $html = (string) $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();
            // Chi ricarica o riceve l'indirizzo non vede l'email
            $this->get($url)->assertOk()->assertSee('indirizzo indicato nel modulo')->assertDontSee(self::DATI['email']);

            return (string) preg_replace('/(nonce|content|value)="[^"]*"/', '', $html);
        };

        $nuova = $pagina();
        IscrizioneDaConfermare::query()->withoutGlobalScopes()->delete();
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => self::DATI['email']]);
        $giaSocia = $pagina();

        $this->assertStringContainsString(self::DATI['email'], $nuova);
        $this->assertSame($nuova, $giaSocia);
        Notification::assertSentOnDemandTimes(ConfermaEmailIscrizioneNotification::class, 1);
    }

    /** @return array<string, array{mixed}> */
    public static function ritorniEstranei(): array
    {
        return [
            'altro sito' => ['https://evil.example/'],
            'sottodominio' => ['https://altro.www.circolo.example/'],
            'senza www' => ['https://circolo.example/'],
            'host con prefisso uguale' => ['https://www.circolo.example.evil.example/'],
            'utente nell\'indirizzo' => ['https://www.circolo.example@evil.example/'],
            'barra rovesciata' => ['https://evil.example\\@www.circolo.example/'],
            'altra porta' => ['https://www.circolo.example:8443/'],
            'javascript' => ['javascript://www.circolo.example/%0Aalert(1)'],
            'senza schema' => ['//evil.example/'],
            'relativo' => ['/altrove'],
            'a capo' => ["https://www.circolo.example/\r\nX: 1"],
            'elenco' => [['https://www.circolo.example/x']],
        ];
    }

    #[DataProvider('ritorniEstranei')]
    public function test_un_ritorno_estraneo_viene_ignorato(mixed $ritorno): void
    {
        $this->impostazioni(['sito_web' => self::SITO]);
        $this->assertNull(RitornoSito::richiesto($this->associazione, $ritorno));
        $this->assertSame(self::SITO, RitornoSito::per($this->associazione, $ritorno));

        $this->post('/a/circolo/iscriviti', self::DATI + ['ritorno' => $ritorno])->assertRedirect('/a/circolo/iscriviti/inviata');
        $this->get(route('pubblico.iscriviti.esito', ['circolo', 'ricevuta', 'ritorno' => $ritorno]))->assertOk()
            ->assertSee('href="'.self::SITO.'" target="_top"', false)->assertDontSee('href="https://evil', false);
    }

    public function test_senza_sito_nelle_impostazioni_si_torna_al_mini_sito(): void
    {
        $this->get('/a/circolo/iscriviti?ritorno='.urlencode(self::SITO))->assertOk()->assertDontSee('name="ritorno"', false);
        $this->get('/a/circolo/iscriviti/ricevuta?ritorno='.urlencode(self::SITO))->assertOk()
            ->assertDontSee('circolo.example')->assertSee(route('pubblico.home.show', 'circolo'));

        // Il sito di un'altra associazione non conta
        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        ModuliSettings::per($altra)->aggiorna(['sito_web' => self::SITO]);
        $this->get('/a/circolo/iscriviti/ricevuta')->assertDontSee('circolo.example');
        $this->get('/a/circolo/iscriviti/altro')->assertNotFound();
    }

    public function test_la_lingua_scelta_segue_il_link_anche_senza_sessione(): void
    {
        $this->impostazioni(['lingue' => ['de']]);
        $this->get('/a/circolo/iscriviti?lang=de')->assertOk();
        $this->post('/a/circolo/iscriviti', self::DATI)->assertRedirect('/a/circolo/iscriviti/inviata?lang=de');

        $link = $this->linkRicevuto();
        $this->flushSession();
        $this->get($link)->assertRedirect('/a/circolo/iscriviti/ricevuta?lang=de');
        $this->flushSession();
        $this->get('/a/circolo/iscriviti/ricevuta?lang=de')->assertSee('Ihr Antrag ist angekommen');
    }

    public function test_il_sito_si_scrive_nelle_configurazioni(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $invia = fn (Utente $chi, string $sito) => $this->actingAs($chi)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.moduli'), ['colore_primario' => '#112233', 'sito_web' => $sito]);

        $invia($admin, self::SITO)->assertSessionHasNoErrors();
        $this->assertSame(self::SITO, ModuliSettings::per($this->associazione->fresh())->sito_web);
        $this->get(route('configurazioni.index', ['section' => 'moduli']))->assertOk()->assertSee('value="'.self::SITO.'"', false);

        foreach (['javascript:alert(1)', 'ftp://circolo.example', 'https://a@circolo.example', 'circolo'] as $sbagliato) {
            $invia($admin, $sbagliato)->assertSessionHasErrors('sito_web');
        }

        $operatore = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => Utente::RUOLO_OPERATORE]);
        $invia($operatore, 'https://altro.example')->assertForbidden();
        $this->assertSame(self::SITO, ModuliSettings::per($this->associazione->fresh())->sito_web);
    }
}
