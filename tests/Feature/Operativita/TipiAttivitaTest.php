<?php

namespace Tests\Feature\Operativita;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\AttivitaAdmin;
use App\Models\Attrezzatura;
use App\Models\Beneficiario;
use App\Models\ComunicazioneProgrammata;
use App\Models\Esportazione;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\ModelloEsportazione;
use App\Models\PrestitoAttrezzatura;
use App\Models\Ricevuta;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaSegreteria;
use App\Models\RimborsoSpese;
use App\Models\Sede;
use App\Models\Sinistro;
use App\Models\Socio;
use App\Models\TagAssociazione;
use App\Models\TurnoAssegnazione;
use App\Models\Tutela;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\RegistroAttivita\RegistroAttivita;
use App\Services\RegistroAttivita\TipiAttivita;
use App\Services\RegistroAttivita\TipoAttivita;
use App\Support\RuoliAssociazione;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Tests\TestCase;

/** L'elenco dei tipi del registro modifiche segue i modelli che ci scrivono. */
class TipiAttivitaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Righe scritte a mano: file => modello a cui si riferiscono. Un file
     * nuovo va aggiunto qui, e il suo modello all'elenco o agli esclusi.
     *
     * @var array<string, class-string>
     */
    private const A_MANO = [
        'Console/Commands/AttivitaPromemoria.php' => AttivitaAdmin::class,
        'Http/Controllers/Accounts/TutelaAdminController.php' => Tutela::class,
        'Http/Controllers/Adempimenti/SinistroController.php' => Sinistro::class,
        'Http/Controllers/AllegatiController.php' => Sinistro::class,
        'Http/Controllers/Api/V1/Concerns/FileApi.php' => Ricevuta::class,
        'Http/Controllers/Api/V1/SegreteriaApiController.php' => RichiestaSegreteria::class,
        'Http/Controllers/ApiV1/ApiTokenController.php' => Utente::class,
        'Http/Controllers/AreaSoci/IstruttoreController.php' => Evento::class,
        'Http/Controllers/Asd/PaganteRicevutaController.php' => Ricevuta::class,
        'Http/Controllers/Beneficiari/BeneficiarioController.php' => Beneficiario::class,
        'Http/Controllers/Beneficiari/InterventoController.php' => Beneficiario::class,
        'Http/Controllers/Economia/FascicoloController.php' => Esportazione::class,
        'Http/Controllers/Operativita/RegistroModificheController.php' => Associazione::class,
        'Http/Controllers/Privacy/DatiPersonaliController.php' => Account::class,
        'Http/Controllers/Rinnovi/RinnovoAccountController.php' => Tutela::class,
        'Services/SpaziRisorse/PrestitiSoci.php' => PrestitoAttrezzatura::class,
        'Http/Controllers/Struttura/AssociazioneController.php' => TagAssociazione::class,
        'Http/Controllers/Struttura/EsportazioneController.php' => Esportazione::class,
        'Http/Controllers/Struttura/SicurezzaStaffController.php' => Associazione::class,
        'Http/Controllers/Struttura/TagAssociazioneController.php' => TagAssociazione::class,
        'Http/Controllers/Struttura/TessereEmessePrimaController.php' => Associazione::class,
        'Http/Controllers/VolontariTurni/TurnoController.php' => TurnoAssegnazione::class,
        'Models/Istruttore.php' => Istruttore::class,
        'Services/Accesso/AccessoEsterno.php' => Utente::class,
        'Services/Accesso/AzzeraDoppioFattore.php' => Utente::class,
        'Services/Accesso/OidcSoci.php' => Socio::class,
        'Services/Accesso/PonteAreaSoci.php' => Utente::class,
        'Services/Accesso/SessioniStaff.php' => Utente::class,
        'Services/Accesso/UscitaDalProvider.php' => Utente::class,
        'Services/Accesso/CambioCariche.php' => Utente::class,
        'Services/Asd/NotaFiscaleRicevuta.php' => Ricevuta::class,
        'Services/Asd/SchedeMinori.php' => Socio::class,
        'Services/Economia/RimborsiVolontari.php' => RimborsoSpese::class,
        'Services/Iscrizioni/ApprovazioneIscrizioneService.php' => RichiestaIscrizione::class,
        'Services/Privacy/DatiPersonali.php' => Sinistro::class,
        // Esportazioni e invii: i tipi li controlla la prova qui sotto
        'Services/RegistroAttivita/Annota.php' => ComunicazioneProgrammata::class,
        'Services/Soci/EsportaConModello.php' => ModelloEsportazione::class,
        'Services/SpaziRisorse/RevisioneInventario.php' => Attrezzatura::class,
        'Services/Verbali/FirmaVerbale.php' => Verbale::class,
    ];

    public function test_ogni_modello_che_scrive_nel_registro_e_nell_elenco_o_tra_gli_esclusi_con_il_motivo(): void
    {
        $scrivono = array_values(self::A_MANO);
        foreach (File::allFiles(app_path('Models')) as $file) {
            $classe = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (class_exists($classe) && in_array(LogsActivity::class, class_uses_recursive($classe), true)) {
                $scrivono[] = $classe;
            }
        }
        $this->assertGreaterThan(140, count($scrivono));

        $elencati = array_column(TipiAttivita::tutti(), 'classe');
        $this->assertSame([], array_values(array_diff($scrivono, $elencati, array_keys(TipiAttivita::ESCLUSI))),
            'Modelli che scrivono nel registro senza un posto: aggiungili a TipiAttivita, con il permesso del loro modulo, o tra gli esclusi con il motivo.');
        $this->assertSame([], array_intersect($elencati, array_keys(TipiAttivita::ESCLUSI)));
        $this->assertNotContains('', TipiAttivita::ESCLUSI);
    }

    public function test_le_righe_scritte_a_mano_sono_quelle_conosciute(): void
    {
        $file = [];
        foreach (File::allFiles(app_path()) as $f) {
            if ($f->getExtension() === 'php' && str_contains($f->getContents(), 'performedOn(')) {
                $file[] = $f->getRelativePathname();
            }
        }
        $this->assertEqualsCanonicalizing(array_keys(self::A_MANO), $file);
    }

    public function test_esportazioni_e_invii_stanno_sotto_un_tipo_dell_elenco(): void
    {
        $elencati = array_map(class_basename(...), array_column(TipiAttivita::tutti(), 'classe'));
        $trovati = 0;
        foreach (File::allFiles(app_path()) as $f) {
            preg_match_all('/Annota::(?:esportazione|invio)\((?:(\w+)::class|\$(\w+))/', $f->getContents(), $chiamate, PREG_SET_ORDER);
            foreach ($chiamate as $c) {
                $trovati++;
                // Una variabile porta il nome del suo modello, salvo queste
                $nome = $c[1] !== '' ? $c[1] : ['attivita' => 'Corso', 'versione' => 'VersioneTesto', 'riga' => 'ComunicazioneProgrammata', 'modulo' => 'ModuloOnline', 'richiesta' => 'RichiestaFirma', 'seduta' => 'SedutaAmmissione', 'distinta' => 'DistintaSepa', 'bloccata' => 'Convocazione', 'registro' => 'RegistroArchiviato', 'raccolta' => 'RaccoltaFondi', 'pratica' => 'PraticaRegistro'][$c[2]] ?? ucfirst($c[2]);
                $this->assertContains($nome, $elencati, $f->getRelativePathname());
            }
        }
        $this->assertGreaterThan(40, $trovati);
    }

    public function test_ogni_tipo_ha_permesso_colonne_relazioni_e_pagina_che_esistono(): void
    {
        $quanti = array_sum(array_map(count(...), TipiAttivita::perArea()));
        $this->assertCount($quanti, TipiAttivita::tutti(), 'Due tipi hanno la stessa etichetta');

        foreach (TipiAttivita::tutti() as $etichetta => $tipo) {
            foreach ((array) $tipo->permesso as $permesso) {
                if (! str_contains($permesso, '\\')) {
                    $this->assertDatabaseHasPermesso($permesso);

                    continue;
                }
                [$abilita, $classe] = str_contains($permesso, '@') ? explode('@', $permesso) : ['viewAny', $permesso];
                $this->assertTrue(method_exists(Gate::getPolicyFor($classe), $abilita), "{$etichetta}: la policy non ha {$abilita}");
            }

            $modello = new $tipo->classe;
            $colonne = [...$tipo->nome, ...$tipo->nascosti, ...($tipo->sede === null ? [] : [$tipo->sede[0]])];
            $this->assertSame([], array_diff($colonne, Schema::getColumnListing($modello->getTable())), $etichetta);
            if ($tipo->di !== null) {
                $this->assertInstanceOf(Relation::class, $modello->{$tipo->di}(), $etichetta);
            }
            if ($tipo->rotta !== null) {
                $this->assertTrue(Route::has($tipo->rotta), $etichetta);
                $this->assertTrue(method_exists(Gate::getPolicyFor($tipo->classe), $tipo->apre), $etichetta);
            }
            if ($tipo->riservato) {
                $this->assertSame([[], null, null], [$tipo->nome, $tipo->di, $tipo->rotta], $etichetta);
            }
        }
    }

    /** Chi è limitato a delle sedi non deve ricevere la riga di un socio che non vede. */
    public function test_ogni_modello_collegato_a_un_socio_segue_la_sede(): void
    {
        $this->seed(RolesSeeder::class);
        $associazione = Associazione::factory()->create();
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $associazione->id]);
        $limitato->syncRoles(array_keys(RuoliAssociazione::RUOLI_STAFF));
        $limitato->assegnaSedi([Sede::query()->create(['associazione_id' => $associazione->id, 'nome' => 'Nord'])->id]);
        $this->actingAs($limitato);
        $letti = array_merge(...array_values((new RegistroAttivita($limitato, $associazione->id))->aree));

        $collegati = 0;
        foreach (TipiAttivita::tutti() as $etichetta => $tipo) {
            $modello = new $tipo->classe;
            $socio = preg_grep('/^(delegante_|delegato_)?socio_id$|^capofamiglia_id$/', Schema::getColumnListing($modello->getTable()));
            if ($socio === []) {
                continue;
            }
            $collegati++;
            $this->assertTrue($modello::hasGlobalScope('sede') || RegistroAttivita::legami($modello) !== [] || ! isset($letti[$etichetta]),
                "{$etichetta}: è di un socio, ma non segue la sua sede. Aggiungi la relazione a RegistroAttivita::PERIMETRO.");
        }
        $this->assertGreaterThan(40, $collegati);
        $this->assertArrayHasKey('Ricevuta', $letti);
        $this->assertSame(['quota' => 'ricevute.quota_id', 'prenotazione' => 'ricevute.prenotazione_id'], RegistroAttivita::legami(new Ricevuta));
        $this->assertArrayNotHasKey('Seduta di ammissione', $letti);
    }

    /** Ogni tipo si cerca e si presenta, per chi vede tutto e per chi è limitato a una sede. */
    public function test_ogni_tipo_si_interroga_e_si_presenta(): void
    {
        $this->seed(RolesSeeder::class);
        $associazione = Associazione::factory()->create();
        $sede = Sede::query()->create(['associazione_id' => $associazione->id, 'nome' => 'Nord']);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->assignRole('admin_associazione');
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $associazione->id]);
        $limitato->syncRoles(['presidente', 'tesoriere', 'referente_minori']);
        $limitato->assegnaSedi([$sede->id]);

        foreach ([$admin, $limitato] as $utente) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($utente);
            $registro = new RegistroAttivita($utente, $associazione->id);
            foreach (array_merge(...array_values($registro->aree)) as $etichetta => $tipo) {
                $this->assertInstanceOf(TipoAttivita::class, $tipo);
                $registro->query($registro->filtri(['modello' => $etichetta]))->get();
                // Una riga di un elemento che non esiste più: niente nome, niente collegamento
                $riga = (new Activity)->forceFill(['id' => 1, 'event' => 'created', 'description' => 'created', 'log_name' => $tipo->letture === true ? 'accessi' : 'default', 'subject_type' => $tipo->classe, 'subject_id' => fake()->uuid()]);
                $this->assertSame([$etichetta, null, null], array_values(array_intersect_key($registro->presenta(new Collection([$riga]))[1], array_flip(['tipo', 'nome', 'url']))));
            }
        }
        // Le sedi contano su chi è collegato, non su chi si passa
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin);
        $this->assertCount(count(TipiAttivita::tutti()), array_merge(...array_values((new RegistroAttivita($admin, $associazione->id))->aree)));
    }

    private function assertDatabaseHasPermesso(string $permesso): void
    {
        $this->assertContains($permesso, RuoliAssociazione::tuttiIPermessi());
    }
}
