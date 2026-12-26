<?php

namespace App\Services\Plugin;

use App\Http\Middleware\EnsurePluginAttivo;
use App\Plugin\Agganci;
use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as Rotta;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PDOException;
use Throwable;

/**
 * Carica i plugin accesi, ad app avviata. Uno che va in errore si spegne e
 * il gestionale continua; anche per un errore fatale, che PHP non lascia
 * intercettare, dalla richiesta dopo è spento.
 */
class CaricaPlugin
{
    /** Nome del plugin da provare, passato da ProvaPlugin al suo processo. */
    public const VARIABILE_PROVA = 'PLUGIN_PROVA';

    /** Prefisso degli indirizzi dei plugin nel pannello. */
    public const INDIRIZZO = 'plugin';

    /** @var array<string, Manifesto> */
    private array $caricati = [];

    /** @var list<Rotta> */
    private array $rotteDellaProva = [];

    private ?string $inAvvio = null;

    private bool $sorvegliato = false;

    public function __construct(
        private readonly Application $app,
        private readonly CatalogoPlugin $catalogo,
        private readonly StatoPlugin $stato,
    ) {}

    public function carica(): void
    {
        if (! config('plugin.attivi')) {
            return;
        }
        $prova = $this->app->runningInConsole() ? (string) getenv(self::VARIABILE_PROVA) : '';
        // Durante un aggiornamento il codice è a metà: si torna a caricarli dopo
        if ($prova === '' && $this->app->isDownForMaintenance()) {
            return;
        }

        foreach ($this->stato->accesi() as $nome => $acceso) {
            if ($nome !== $prova) {
                $this->caricaAcceso($nome, $acceso);
            }
        }
        if ($prova !== '') {
            // Senza rete: un errore deve far fallire il processo della prova. Le voci degli altri non contano
            $this->app->forgetInstance(Agganci::class);
            $this->rotteDellaProva = $this->avvia($this->catalogo->trova($prova));
        }
    }

    /** @return array<string, Manifesto> */
    public function caricati(): array
    {
        return $this->caricati;
    }

    /** Il plugin che si sta avviando adesso: è suo ciò che si aggiunge in questo momento. */
    public function inAvvio(): ?string
    {
        return $this->inAvvio;
    }

    /** @return list<Rotta> tutte quelle aggiunte dal plugin in prova, anche fuori da routes/pannello.php */
    public function rotteDellaProva(): array
    {
        return $this->rotteDellaProva;
    }

    /**
     * Un'eccezione nata nel codice di un plugin mentre si usava un'altra
     * pagina del gestionale lo spegne. Nelle sue pagine no: lì si ferma solo quella.
     */
    public function eccezione(Throwable $e): void
    {
        if ($this->app->runningInConsole()) {
            return;
        }
        // Le viste mettono l'errore vero dentro un altro
        for ($errore = $e; $errore !== null; $errore = $errore->getPrevious()) {
            $nome = $this->colpevole($errore);
            if ($nome !== null) {
                if (! $this->nelleSuePagine($nome) && ! self::databaseFermo($errore)) {
                    $this->ferma($nome, $errore->getMessage());
                }

                return;
            }
        }
    }

    /**
     * Alla fine della richiesta, dopo un errore fatale.
     *
     * @param  array{type: int, message: string, file: string}|null  $errore
     */
    public function erroreFatale(?array $errore): void
    {
        if ($errore === null || ! in_array($errore['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }
        $nome = $this->inAvvio ?? $this->pluginDelFile($errore['file']);
        // Memoria o tempo finiti in una sua pagina: troppi dati quella volta, non un plugin rotto
        $risorse = preg_match('/^(Allowed memory size|Maximum execution time)/', $errore['message']) === 1;
        if ($nome !== null && ! ($risorse && $this->inAvvio === null && $this->nelleSuePagine($nome))) {
            $this->ferma($nome, $errore['message']);
        }
    }

    /** @param  array{versione: string, gestionale: string}  $acceso */
    private function caricaAcceso(string $nome, array $acceso): void
    {
        try {
            try {
                $plugin = $this->catalogo->trova($nome);
            } catch (PluginNonValido) {
                // La cartella si sta forse sostituendo: resta acceso, e plugin:verifica lo riprova
                return;
            }
            // Cambiato il plugin o il gestionale: aspetta plugin:verifica
            if ($acceso === ['versione' => $plugin->versione, 'gestionale' => $this->catalogo->versioneGestionale()]) {
                $this->avvia($plugin);
            }
        } catch (Throwable $e) {
            // Con il database fermo non c'entra il plugin: alla prossima richiesta ci si riprova
            if (! self::databaseFermo($e)) {
                $this->ferma($nome, $e->getMessage());
            }
        } finally {
            $this->inAvvio = null;
        }
    }

    /** @return list<Rotta> le pagine che ha aggiunto */
    private function avvia(Manifesto $plugin): array
    {
        $this->sorveglia();
        $this->inAvvio = $plugin->nome;

        $autoload = new ClassLoader;
        $autoload->addPsr4($plugin->spazio(), $plugin->cartella.'/src');
        $autoload->register();

        $classe = $plugin->spazio().'PluginProvider';
        if (! class_exists($classe)) {
            throw new PluginNonValido("Manca la classe {$classe} in src/PluginProvider.php.");
        }
        if (is_dir($plugin->cartella.'/resources/views')) {
            $this->app->make('view')->addNamespace($plugin->nome, $plugin->cartella.'/resources/views');
        }
        // Quelle in cache hanno già il controllo, e leggerle tutte sarebbe lento a ogni richiesta
        $inCache = $this->app->routesAreCached();
        $prima = $inCache ? [] : array_fill_keys(array_map(spl_object_id(...), Route::getRoutes()->getRoutes()), true);
        $this->app->register($classe);
        $this->rotte($plugin);
        $aggiunte = $inCache ? [] : array_values(array_filter(Route::getRoutes()->getRoutes(), fn (Rotta $r): bool => ! isset($prima[spl_object_id($r)])));
        // Anche quelle registrate altrove, magari con un permesso del gestionale
        $soloDoveVale = EnsurePluginAttivo::class.':'.$plugin->nome;
        foreach ($aggiunte as $rotta) {
            if (! in_array($soloDoveVale, (array) $rotta->getAction('middleware'), true)) {
                $rotta->middleware($soloDoveVale);
            }
        }

        $this->caricati[$plugin->nome] = $plugin;
        $this->inAvvio = null;

        return $aggiunte;
    }

    /** Le pagine in routes/pannello.php: sempre con accesso e associazione aperta, tra quelle in cui il plugin vale. */
    private function rotte(Manifesto $plugin): void
    {
        $file = $plugin->cartella.'/routes/pannello.php';
        if (! is_file($file) || $this->app->routesAreCached()) {
            return;
        }
        Route::middleware(['web', 'auth', 'tenant', EnsurePluginAttivo::class.':'.$plugin->nome])
            ->prefix(self::INDIRIZZO.'/'.$plugin->nome)
            ->name('plugin.'.$plugin->nome.'.')
            ->group($file);
        // Laravel ha già fatto l'indice delle rotte: va rifatto con queste
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    private function sorveglia(): void
    {
        if (! $this->sorvegliato) {
            $this->sorvegliato = true;
            register_shutdown_function(fn () => $this->erroreFatale(error_get_last()));
        }
    }

    private function ferma(string $nome, string $motivo): void
    {
        // Il messaggio può contenere dati: resta nel file, che vede solo il super admin
        Log::error("Plugin «{$nome}» spento per un errore", ['errore' => $motivo]);
        try {
            $this->stato->spegni($nome, $motivo);
            $this->svuotaCache();
        } catch (Throwable $e) {
            Log::critical("Plugin «{$nome}»: non riesco a spegnerlo", ['errore' => $e->getMessage()]);
        }
    }

    /** Rotte, configurazione ed eventi messi in cache contengono i plugin accesi in quel momento. */
    public function svuotaCache(): void
    {
        File::delete([$this->app->getCachedRoutesPath(), $this->app->getCachedConfigPath(), $this->app->getCachedEventsPath()]);
    }

    /** Il database che non risponde non dice niente su un plugin. */
    public static function databaseFermo(Throwable $e): bool
    {
        // 1040, 1203 e 1226: troppi collegamenti insieme, frequente sugli hosting condivisi
        return $e instanceof PDOException
            && ((new LostConnectionDetector)->causedByLostConnection($e) || preg_match('/\[(1040|1203|1226)\]/', $e->getMessage()) === 1);
    }

    private function nelleSuePagine(string $nome): bool
    {
        return $this->app->bound('request') && $this->app->make(Request::class)->is(self::INDIRIZZO.'/'.$nome, self::INDIRIZZO.'/'.$nome.'/*');
    }

    /** Il plugin del primo file che non è di una libreria, dove l'errore è nato. */
    private function colpevole(Throwable $e): ?string
    {
        foreach ([$e->getFile(), ...array_column($e->getTrace(), 'file')] as $file) {
            if (! str_starts_with($file, base_path('vendor').DIRECTORY_SEPARATOR)) {
                return $this->pluginDelFile($file);
            }
        }

        return null;
    }

    private function pluginDelFile(string $file): ?string
    {
        // Di una vista si guarda il sorgente, che Blade scrive in fondo a quella compilata
        if (str_starts_with($file, config('view.compiled').DIRECTORY_SEPARATOR) && preg_match('#/\*\*PATH (.+) ENDPATH\*\*/#', (string) @file_get_contents($file), $sorgente) === 1) {
            $file = $sorgente[1];
        }
        foreach ($this->caricati as $nome => $plugin) {
            // __FILE__ ha il percorso vero: la cartella può essere un collegamento
            if (str_starts_with($file, $plugin->cartella.'/') || str_starts_with($file, realpath($plugin->cartella).'/')) {
                return $nome;
            }
        }

        return null;
    }
}
