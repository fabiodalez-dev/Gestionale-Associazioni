<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Evento;
use App\Services\FrontendPubblico\LinguaSito;
use App\Settings\ModuliSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

class LingueSitoTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        config(['honeypot.enabled' => false]);
    }

    private function lingue(string ...$lingue): void
    {
        $this->associazione->impostazioni(ModuliSettings::class)->aggiorna(['lingue' => $lingue]);
    }

    public function test_senza_altre_lingue_il_sito_resta_in_italiano(): void
    {
        $this->get(route('pubblico.login', [$this->associazione->slug, 'lang' => 'en']))->assertOk()
            ->assertSee('<html lang="it">', false)->assertSee('Password dimenticata?')->assertDontSee('hreflang', false);
    }

    public function test_cambio_lingua_messaggi_ed_errori(): void
    {
        $this->lingue('en', 'de', 'xx');
        $slug = $this->associazione->slug;
        $this->assertSame(['it' => 'Italiano', 'en' => 'English', 'de' => 'Deutsch'], LinguaSito::offerte($this->associazione->fresh()));

        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Festa di paese', 'stato_pubblicazione' => Evento::STATO_PUBBLICATO, 'data_evento' => '2030-05-01 18:30:00']);
        $pagina = route('pubblico.eventi.show', [$slug, $evento]);
        $this->get($pagina)->assertSee('01/05/2030 ore 18:30')->assertSee('rel="canonical" href="'.$pagina.'"', false)->assertSee('hreflang="de" href="'.$pagina.'?lang=de"', false);
        $this->get($pagina.'?lang=de')->assertOk()->assertSee('<html lang="de">', false)->assertSee('01.05.2030 18:30')->assertSee('Festa di paese')
            ->assertSee('rel="canonical" href="'.$pagina.'?lang=de"', false);

        // La scelta resta; una lingua non offerta non cambia niente
        $this->get(route('pubblico.login', [$slug, 'lang' => 'fr']))->assertSee('Passwort vergessen?');
        // Niente assertSessionHasErrors qui: rileggendo la sessione svuoterebbe gli errori della richiesta dopo
        $this->from(route('pubblico.login', $slug))->post(route('pubblico.login.attempt', $slug), ['email' => '', 'password' => ''])->assertRedirect(route('pubblico.login', $slug));
        $this->get(route('pubblico.login', $slug))->assertSee('ist erforderlich')->assertDontSee('obbligatorio');

        // I messaggi dei servizi nascono in italiano e si traducono quando si mostrano
        $this->withSession(['success' => 'Preferenze salvate.', 'error' => 'Testo libero dell\'associazione'])
            ->get(route('pubblico.login', $slug))->assertSee('Einstellungen gespeichert.')->assertSee('Testo libero');

        $this->get(route('pubblico.login', [$slug, 'lang' => 'it']))->assertSee('Password dimenticata?');
    }

    public function test_impostazione_dalle_configurazioni(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('configurazioni.index', ['section' => 'moduli']))->assertOk()->assertSee('Lingue del sito pubblico');
        $this->post(route('configurazioni.moduli'), ['colore_primario' => '#112233', 'lingue' => ['xx']])->assertSessionHasErrors('lingue.0');
        $this->post(route('configurazioni.moduli'), ['colore_primario' => '#112233', 'lingue' => ['es']])->assertSessionHasNoErrors();
        $this->assertSame(['es'], $this->associazione->fresh()->impostazioni(ModuliSettings::class)->lingue);
    }

    /** Ogni testo delle viste pubbliche ha la traduzione, con gli stessi segnaposti. */
    public function test_dizionari_completi(): void
    {
        $uguali = ['breadcrumb', 'Privacy', 'Newsletter', 'Check-in', 'Email', 'Password', 'Safeguarding', 'CSV', 'JSON', 'XXXX-XXXX-XXXX', ':riga KB', 'Dashboard', 'Home', 'Logo :nome', 'Safeguarding — ', 'Privacy — ', 'Motivo: :motivo_rifiuto'];
        $testi = [];
        foreach (glob(resource_path('views/pubblico').'/{,*/}*.blade.php', GLOB_BRACE) as $vista) {
            preg_match_all("/__\('((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($vista), $trovati);
            array_push($testi, ...array_map(fn (string $t) => str_replace(["\\'", '\\\\'], ["'", '\\'], $t), $trovati[1]));
        }
        $testi = array_values(array_unique(array_filter($testi)));
        $this->assertGreaterThan(400, count($testi));

        foreach (array_keys(LinguaSito::LINGUE) as $lingua) {
            $dizionario = json_decode((string) file_get_contents(lang_path($lingua.'.json')), true);
            $mancano = [];
            foreach ($testi as $testo) {
                $tradotto = $dizionario[$testo] ?? null;
                if ($tradotto === null) {
                    // Parole uguali nelle due lingue, per esempio «Total»
                    if (! in_array($testo, $uguali, true) && str_word_count($testo) > 2) {
                        $mancano[] = $testo;
                    }

                    continue;
                }
                preg_match_all('/:[a-z_]+2?/', $testo, $prima);
                preg_match_all('/:[a-z_]+2?/', $tradotto, $dopo);
                $this->assertEqualsCanonicalizing($prima[0], $dopo[0], "$lingua: $testo");
            }
            $this->assertSame([], $mancano, $lingua);
        }
    }
}
