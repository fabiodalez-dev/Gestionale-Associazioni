<?php

namespace Tests\Feature\Accesso;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\FatturaEmessa;
use App\Models\Movimento;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Support\E2e\RotteMobile;
use App\Support\E2e\RotteMobileDati;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\Validator;
use Tests\TestCase;

/**
 * Il revisore davanti a tutte le rotte del pannello, con un'associazione piena
 * di dati: nessuna pagina ed export mostra i recapiti di un socio, nessuna
 * scrittura passa. Una rotta nuova entra da sola nella rassegna.
 */
class RevisoreRassegnaTest extends TestCase
{
    use RefreshDatabase;

    /** Scritture permesse: il proprio account, il proprio calendario e il fascicolo. */
    private const PERMESSE = [
        'logout', 'user-password.update', 'password.confirm.store',
        'two-factor.enable', 'two-factor.confirm', 'two-factor.disable', 'two-factor.regenerate-recovery-codes',
        'profile.riepilogo', 'profile.aspetto', 'profile.dispositivi.chiudi-tutti', 'google.scollega', 'oidc.scollega',
        'calendario-personale.genera', 'calendario-personale.revoca',
        // La propria area soci: si collega solo con i due accessi aperti (PonteAreaSociTest)
        'profile.area-soci', 'profile.area-soci.collega', 'profile.area-soci.scollega',
        'fascicolo.store',
        // Il PDF dei verbali che può già leggere
        'verbali.libro.store',
        // Il token può solo ciò che può chi lo crea: lo prova RevisoreTest
        'api-tokens.store',
        // Rifiuta con un messaggio al posto del 403: qui sotto si contano gli utenti
        'amministratori.destroy',
    ];

    private Associazione $tenant;

    private Utente $revisore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        config(['app.e2e_fixtures' => true]);
        $this->tenant = Associazione::factory()->create(['slug' => 'e2e', 'frontend_pubblico_attivo' => true]);
        Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->tenant->id]);
        Account::factory()->create(['associazione_id' => $this->tenant->id, 'email' => RotteMobileDati::ACCOUNT_EMAIL]);
        $this->assertSame(0, Artisan::call('e2e:fixture', ['azione' => 'rotte-mobile']));
        $this->revisore = Utente::factory()->operatore()->create(['associazione_id' => $this->tenant->id]);
        $this->revisore->syncRoles(['revisore']);
        $this->withoutMiddleware(ThrottleRequests::class);
        Mail::fake();
        Notification::fake();
    }

    /**
     * Chiama ogni rotta del pannello che risponde a uno dei metodi.
     *
     * @param  list<string>  $metodi
     * @param  callable(string, string, TestResponse): void  $guarda
     */
    private function rassegna(array $metodi, callable $guarda): void
    {
        $rotte = app(RotteMobile::class);
        $tipi = new \ReflectionMethod($rotte, 'tipiParametri');
        $url = new \ReflectionMethod($rotte, 'url');
        $area = new \ReflectionMethod($rotte, 'area');
        foreach (app('router')->getRoutes()->getRoutes() as $rotta) {
            /** @var Route $rotta */
            $metodo = array_values(array_intersect($metodi, $rotta->methods()))[0] ?? null;
            if ($metodo === null || $area->invoke($rotte, $rotta) !== 'admin') {
                continue;
            }
            $motivo = null;
            $indirizzo = $url->invokeArgs($rotte, [$rotta, $tipi->invoke($rotte, $rotta), $this->tenant, &$motivo]);
            if ($indirizzo === null) {
                continue;
            }
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->revisore->fresh())->withSession(['associazione_id' => $this->tenant->id]);
            $guarda($metodo.' '.$rotta->uri(), (string) $rotta->getName(), $this->call($metodo, $indirizzo.($metodo === 'GET' ? '?anno='.OraItaliana::oggi()->year : '')));
        }
    }

    /** Testo della risposta, anche di un CSV scaricato o di un foglio Excel. */
    private function testo(TestResponse $risposta): string
    {
        $base = $risposta->baseResponse;
        if (method_exists($base, 'getFile')) {
            $zip = new \ZipArchive;
            if ($zip->open($base->getFile()->getPathname()) !== true) {
                return (string) file_get_contents($base->getFile()->getPathname());
            }
            $testo = implode("\n", array_map(fn (int $i): string => (string) $zip->getFromIndex($i), range(0, max(0, $zip->numFiles - 1))));

            return html_entity_decode($testo);
        }

        return html_entity_decode((string) ($base->getContent() === false ? $risposta->streamedContent() : $base->getContent()));
    }

    public function test_nessuna_pagina_o_export_mostra_i_recapiti_delle_persone(): void
    {
        $socio = Socio::withoutGlobalScopes()->where('email', RotteMobileDati::SOCIO_EMAIL)->firstOrFail();
        // Dati di una persona dentro i documenti economici, riconoscibili
        Donazione::factory()->pagata()->create(['associazione_id' => $this->tenant->id, 'donatore_nome' => 'Donatrice Prova', 'donatore_email' => 'segreta@donatrice.example']);
        FatturaEmessa::query()->create(['associazione_id' => $this->tenant->id, 'data' => OraItaliana::oggi()->toDateString(), 'righe' => [], 'aliquota_iva' => 0, 'cliente' => ['nome' => 'Cliente Prova', 'indirizzo' => 'Via Segretissima 7', 'codice_fiscale' => 'SGRTSS80A41H501X']])
            ->forceFill(['stato' => FatturaEmessa::STATO_EMESSA, 'anno' => OraItaliana::oggi()->year, 'numero' => 999, 'xml' => '<x>SGRTSS80A41H501X</x>'])->saveQuietly();
        RimborsoSpese::query()->create(['associazione_id' => $this->tenant->id, 'socio_id' => $socio->id, 'descrizione' => 'Treno', 'voci' => [], 'totale' => 9, 'stato' => RimborsoSpese::STATO_APPROVATO]);

        Storage::fake('media_private');
        Movimento::factory()->create(['associazione_id' => $this->tenant->id, 'data' => OraItaliana::oggi()->toDateString()])
            ->addMediaFromString('ricevuta')->usingFileName('ricevuta.txt')->toMediaCollection(Verbale::COLLEZIONE_ALLEGATI);

        $vietati = ['segreta@donatrice.example', 'Via Segretissima 7', 'SGRTSS80A41H501X'];
        foreach (Socio::withoutGlobalScopes()->where('associazione_id', $this->tenant->id)->get() as $uno) {
            // L'id sarebbe un collegamento alla scheda
            array_push($vietati, ...array_filter([$uno->id, $uno->email, $uno->codice_fiscale, $uno->telefono, $uno->indirizzo]));
        }

        $viste = $errori = [];
        $this->rassegna(['GET'], function (string $rotta, string $nome, TestResponse $risposta) use ($vietati, &$viste, &$errori): void {
            if ($risposta->getStatusCode() >= 500) {
                $errori[] = $rotta.' '.$risposta->getStatusCode().' '.$risposta->exception?->getMessage();
            }
            if (! $risposta->isSuccessful()) {
                return;
            }
            $viste[] = $nome;
            $testo = $this->testo($risposta);
            foreach ($vietati as $dato) {
                if (str_contains($testo, (string) $dato)) {
                    $errori[] = $rotta.' mostra '.$dato;
                }
            }
        });
        $this->assertSame([], $errori, implode("\n", $errori));

        // La rassegna ha guardato davvero le pagine del revisore
        $attese = ['prima-nota.index', 'prima-nota.giustificativi', 'conti.index', 'rendiconto-cassa.index', 'donazioni.index', 'fatture.show', 'fatture-ricevute.index', 'rimborsi-sportivi.index', 'compensi-istruttori.index', 'compensi-istruttori.export', 'verbali.index', 'fascicolo.index', 'dashboard'];
        $this->assertSame([], array_values(array_diff($attese, $viste)));
        // E queste non le apre proprio
        foreach (['soci.index', 'soci.show', 'soci.export', 'quote.index', 'istruttori.show', 'attivita-admin.index', 'protocollo.index', 'configurazioni.index', 'ruoli.index', 'rimborsi-sportivi.export', 'fatture.xml', 'organi-sociali.index', 'email-log.index'] as $negata) {
            $this->assertTrue(app('router')->has($negata), $negata);
            $this->assertNotContains($negata, $viste);
        }
    }

    public function test_nessuna_scrittura_passa_tranne_quelle_elencate(): void
    {
        Storage::fake('local');
        // Senza controlli sui campi si arriva sempre al permesso: chi lo chiede tardi o mai si scopre qui
        $this->app['validator']->resolver(fn ($traduzioni, $dati) => new class($traduzioni, $dati, []) extends Validator
        {
            public function passes(): bool
            {
                return true;
            }

            public function validated(): array
            {
                return [];
            }
        });

        $utenti = Utente::query()->count();
        $passate = [];
        $provate = 0;
        $this->rassegna(['POST', 'PUT', 'PATCH', 'DELETE'], function (string $rotta, string $nome, TestResponse $risposta) use (&$passate, &$provate): void {
            $provate++;
            if (! in_array($risposta->getStatusCode(), [403, 404], true) && ! in_array($nome, self::PERMESSE, true)) {
                $passate[] = $rotta.' ['.$nome.'] '.$risposta->getStatusCode().' '.$risposta->exception?->getMessage();
            }
        });
        $this->assertSame([], $passate, implode("\n", $passate));
        $this->assertSame($utenti, Utente::query()->count());
        $this->assertGreaterThan(300, $provate);
    }

    /** Copre anche i modelli di cui qui non c'è nemmeno un record. */
    public function test_nessuna_policy_concede_di_scrivere(): void
    {
        $revisore = $this->revisore->fresh();
        $this->actingAs($revisore)->withSession(['associazione_id' => $this->tenant->id]);
        $concesse = [];
        $provate = 0;
        foreach (glob(app_path('Policies/*Policy.php')) ?: [] as $file) {
            $nome = basename($file, 'Policy.php');
            // I filtri salvati sono dell'utente: la pagina chiede anche il permesso dell'elenco
            if ($nome === 'SavedFilter') {
                continue;
            }
            $policy = app('App\\Policies\\'.$nome.'Policy');
            foreach (['create', 'update', 'delete', 'gestisci'] as $azione) {
                if (! method_exists($policy, $azione)) {
                    continue;
                }
                $argomenti = [$revisore];
                foreach (array_slice((new \ReflectionMethod($policy, $azione))->getParameters(), 1) as $parametro) {
                    $tipo = $parametro->getType();
                    // Un tipo generico (Model) prende il modello della policy
                    $classe = $tipo instanceof \ReflectionNamedType && $tipo->getName() !== Model::class ? $tipo->getName() : 'App\\Models\\'.$nome;
                    if ($parametro->isOptional() || ! is_subclass_of($classe, Model::class)) {
                        break;
                    }
                    $argomenti[] = (new $classe)->forceFill(['associazione_id' => $this->tenant->id]);
                }
                $provate++;
                if ($policy->{$azione}(...$argomenti) !== false) {
                    $concesse[] = $nome.'::'.$azione;
                }
            }
        }
        $this->assertSame([], $concesse);
        $this->assertGreaterThan(150, $provate);
    }
}
