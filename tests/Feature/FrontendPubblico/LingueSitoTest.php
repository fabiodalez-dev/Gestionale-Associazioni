<?php

namespace Tests\Feature\FrontendPubblico;

use App\Http\Controllers\FrontendPubblico\IscrizioneController;
use App\Http\Controllers\FrontendPubblico\RegistrazioneController;
use App\Models\DocumentoSocio;
use App\Models\Evento;
use App\Models\FirmaModulo;
use App\Services\FrontendPubblico\LinguaSito;
use App\Services\Prenotazioni\PrenotazioneException;
use App\Settings\ModuliSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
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

    public function test_errori_e_avvisi_con_valori_e_nomi_dei_campi(): void
    {
        $this->lingue('de');
        $slug = $this->associazione->slug;
        $this->get(route('pubblico.login', [$slug, 'lang' => 'de']));

        $this->post(route('pubblico.registrazione.store', $slug), ['nome' => '', 'email' => 'x']);
        $this->get(route('pubblico.registrazione', $slug))->assertSee('Vorname ist erforderlich')->assertSee('Mindestens 10 Zeichen')->assertDontSee('Almeno');
        $this->assertSame('Sie können für diese Veranstaltung 1 bis 4 Plätze buchen.', PrenotazioneException::postiNonValidi(4)->getMessage());
        $this->assertSame('Wenn die E-Mail-Adresse registriert ist, erhalten Sie eine Nachricht mit dem Link zum Zurücksetzen des Passworts.', __('Se l\'indirizzo email è registrato, riceverai un messaggio con il link per reimpostare la password.'));

        $this->get(route('pubblico.calendario', [$slug, 'mese' => '2030-05']))->assertOk()->assertSee('Mai 2030')->assertSee('Heute');
        $this->get(route('pubblico.novita', $slug))->assertOk()->assertSee('Neuigkeiten')->assertDontSee('Nessuna novità');
    }

    /**
     * Le viste del sito, con i pezzi condivisi che includono, e il codice
     * che scrive errori e avvisi per chi lo visita.
     *
     * @return list<string>
     */
    private static function sorgenti(): array
    {
        $viste = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            $testo = $file->getContents();
            if (str_starts_with($file->getRelativePathname(), 'pubblico/') || str_contains($testo, "@extends('pubblico.layouts.app')")) {
                $viste[$file->getPathname()] = $testo;
            }
        }
        foreach ($viste as $testo) {
            preg_match_all("/@include(?:If)?\('([\w.-]+)'/", $testo, $inclusi);
            foreach ($inclusi[1] as $nome) {
                $percorso = resource_path('views/'.str_replace('.', '/', $nome).'.blade.php');
                $viste[$percorso] = (string) file_get_contents($percorso);
            }
        }
        // Controller e validazioni di tutte le rotte del sito
        $codice = [];
        foreach (Route::getRoutes() as $rotta) {
            $azione = explode('@', $rotta->getActionName());
            $metodo = $azione[1] ?? '__invoke';
            if (! str_starts_with((string) $rotta->getName(), 'pubblico.') || ! method_exists($azione[0], $metodo)) {
                continue;
            }
            $classi = [$azione[0]];
            foreach ((new ReflectionMethod($azione[0], $metodo))->getParameters() as $parametro) {
                $tipo = $parametro->getType() instanceof ReflectionNamedType ? $parametro->getType()->getName() : '';
                for (; is_subclass_of($tipo, FormRequest::class); $tipo = (string) get_parent_class($tipo)) {
                    $classi[] = $tipo;
                }
            }
            foreach ($classi as $classe) {
                $codice[(string) (new ReflectionClass($classe))->getFileName()] = true;
            }
        }
        $codice = array_keys($codice);

        return [...array_keys($viste), ...$codice, ...array_map(app_path(...), [
            'Forms/ImpostaPasswordForm.php', 'Forms/RegistrazioneAccountForm.php',
            'Services/Asd/AllegatiIscrizione.php',
            'Services/Iscrizioni/FormIscrizioneService.php', 'Services/Iscrizioni/IscrizioneException.php', 'Services/Prenotazioni/PrenotazioneException.php',
            'Services/Prenotazioni/PrenotazioneService.php', 'Support/PasswordPolicy.php',
        ])];
    }

    public function test_nessun_messaggio_del_sito_fuori_dalle_traduzioni(): void
    {
        $scoperti = [];
        foreach (self::sorgenti() as $percorso) {
            $testo = (string) file_get_contents($percorso);
            if (str_ends_with($percorso, '.blade.php')) {
                if (str_contains($testo, "@extends('pubblico.layouts.app')") && ! str_contains($testo, '__(')) {
                    $scoperti[] = $percorso;
                }

                continue;
            }
            // Frasi intere passate come errore o avviso senza __()
            preg_match_all('/(?:with\(\'\w+\', |=> |new self\(|fallisci\(|fail\(|add\([^,]+, )(\'[A-ZÈ](?:[^\'\\\\]|\\\\.)* (?:[^\'\\\\]|\\\\.)*[.!)]\')/u', $testo, $trovati);
            foreach ($trovati[1] as $frase) {
                if (preg_match('/(Trasparenza|GalleriaEvento)Controller/', $percorso) === 0 && ! str_contains($frase, 'Sostituita dalla domanda')) {
                    $scoperti[] = basename($percorso).': '.$frase;
                }
            }
        }
        $this->assertSame([], $scoperti);
    }

    /** Ogni testo del sito ha la traduzione, con gli stessi segnaposti. */
    public function test_dizionari_completi(): void
    {
        $uguali = ['breadcrumb', 'Privacy', 'Newsletter', 'Check-in', 'Email', 'Password', 'Safeguarding', 'CSV', 'JSON', 'XXXX-XXXX-XXXX', ':riga KB', 'Dashboard', 'Home', 'Logo :nome', 'Safeguarding — ', 'Privacy — ', 'Motivo: :motivo_rifiuto'];
        $testi = [RegistrazioneController::MESSAGGIO_INVIATA, IscrizioneController::MESSAGGIO_CONFERMA_OSPITE, ...array_values(DocumentoSocio::SOTTOTIPI_CERTIFICATO), ...array_values(FirmaModulo::IN_QUALITA_DI)];
        foreach (self::sorgenti() as $vista) {
            preg_match_all("/__\('((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($vista), $trovati);
            array_push($testi, ...array_map(fn (string $t) => str_replace(["\\'", '\\\\'], ["'", '\\'], $t), $trovati[1]));
        }
        $testi = array_values(array_unique(array_filter($testi)));
        $this->assertGreaterThan(550, count($testi));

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
