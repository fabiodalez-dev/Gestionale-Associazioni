<?php

namespace Tests\Feature\Operativita;

use App\Models\Abilitazione;
use App\Models\Account;
use App\Models\ArticoloMateriale;
use App\Models\Associazione;
use App\Models\ConsegnaMateriale;
use App\Models\ContaCassa;
use App\Models\Conto;
use App\Models\DocumentoSocio;
use App\Models\Donazione;
use App\Models\EmailQueue;
use App\Models\Esportazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\FatturaEmessa;
use App\Models\ModelloEsportazione;
use App\Models\Movimento;
use App\Models\NotaSocio;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\Sede;
use App\Models\SedutaAmmissione;
use App\Models\Sinistro;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TipoAbilitazione;
use App\Models\Tutela;
use App\Models\Utente;
use App\Services\Privacy\AnonimizzaSocio;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * f.6 — Registro modifiche: UI di consultazione del log spatie/activitylog
 * con filtri per modello/utente/periodo/azione, diff leggibile dei campi,
 * permesso struttura.view, isolamento tenant.
 */
class RegistroModificheTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->seed(RolesSeeder::class);
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Ferri',
        ]);
        $this->admin->assignRole('admin_associazione');
    }

    /** @param  list<string>  $ruoli */
    private function staff(array $ruoli, ?Sede $sede = null): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sara', 'cognome' => 'Lodi']);
        $utente->syncRoles($ruoli);
        if ($sede !== null) {
            $utente->assegnaSedi([$sede->id]);
        }

        return $utente;
    }

    /** @param  array<string, string>  $filtri */
    private function pagina(Utente $chi, array $filtri = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($chi)->get(route('registro-modifiche.index', $filtri))->assertOk();
    }

    /** @param  array<string, string>  $filtri */
    private function csv(Utente $chi, array $filtri = []): string
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($chi)->get(route('registro-modifiche.export', $filtri))->assertOk()->streamedContent();
    }

    /** @param  array<string, mixed>  $extra */
    private function socio(array $extra = []): Socio
    {
        return Socio::factory()->create($extra + ['associazione_id' => $this->associazione->id, 'nome' => 'Mario', 'cognome' => 'Bassi', 'stato' => Socio::STATO_ATTIVO]);
    }

    /** Una ricevuta con la sua riga nel registro. */
    private function ricevuta(?Socio $socio, ?Evento $evento): string
    {
        return $this->conRiga(Ricevuta::factory()->create([
            'associazione_id' => $this->associazione->id, 'anno' => 2026, 'importo' => 41,
            'quota_id' => $socio === null ? null : Quota::factory()->pagata()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id])->id,
            'prenotazione_id' => $evento === null ? null : Prenotazione::factory()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id])->id,
        ]));
    }

    /** Ricevute e account non scrivono nel registro da soli: lo fanno i servizi. */
    private function conRiga(Model $elemento): string
    {
        activity()->performedOn($elemento)->event('created')->log('created');

        return (string) $elemento->getKey();
    }

    /**
     * Esegue una modifica reale come admin per popolare l'activity log.
     */
    private function modificaSocio(Utente $autore, Socio $socio, string $nuovoNome): void
    {
        $this->actingAs($autore);
        $socio->update(['nome' => $nuovoNome]);
        auth()->logout();
    }

    public function test_mostra_le_modifiche_con_diff_leggibile(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mario',
        ]);
        $this->modificaSocio($this->admin, $socio, 'Marione');

        $response = $this->actingAs($this->admin)->get('/registro-modifiche');

        $response->assertOk();
        $response->assertViewIs('operativita.registro-modifiche.index');
        $response->assertSee('Registro modifiche');
        // Diff leggibile: vecchio valore → nuovo valore
        $response->assertSee('Mario');
        $response->assertSee('Marione');
        $response->assertSee('Modifica');
    }

    public function test_filtra_per_azione_e_modello(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Filtrato',
        ]);
        $this->modificaSocio($this->admin, $socio, 'FiltratoDopo');

        // Solo le 'created' non devono includere la modifica
        $soloCreazioni = $this->actingAs($this->admin)->get('/registro-modifiche?azione=created');
        $soloCreazioni->assertOk();
        $this->assertTrue(
            collect($soloCreazioni->viewData('attivita')->items())->every(fn ($a) => $a->event === 'created')
        );

        // Filtro per modello Socio
        $soloSoci = $this->actingAs($this->admin)->get('/registro-modifiche?modello=Socio');
        $soloSoci->assertOk();
        $this->assertTrue(
            collect($soloSoci->viewData('attivita')->items())->every(fn ($a) => $a->subject_type === Socio::class)
        );
        $this->assertNotEmpty($soloSoci->viewData('attivita')->items());
    }

    public function test_filtra_per_utente_e_periodo(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->modificaSocio($this->admin, $socio, 'PerUtente');

        $perUtente = $this->actingAs($this->admin)
            ->get('/registro-modifiche?utente_id='.$this->admin->id);
        $perUtente->assertOk();
        $this->assertNotEmpty($perUtente->viewData('attivita')->items());

        $futuro = $this->actingAs($this->admin)
            ->get('/registro-modifiche?dal='.OraItaliana::giorno()->addYear()->toDateString());
        $futuro->assertOk();
        $this->assertEmpty($futuro->viewData('attivita')->items());
    }

    public function test_non_mostra_le_modifiche_di_un_altro_tenant(): void
    {
        $altra = Associazione::factory()->create();
        $adminAltrui = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $socioAltrui = Socio::factory()->create([
            'associazione_id' => $altra->id,
            'nome' => 'Riservato',
        ]);
        $this->modificaSocio($adminAltrui, $socioAltrui, 'RiservatoModificato');

        $response = $this->actingAs($this->admin)->get('/registro-modifiche');

        $response->assertOk();
        $response->assertDontSee('RiservatoModificato');

        $ids = collect($response->viewData('attivita')->items())->pluck('subject_id');
        $this->assertFalse($ids->contains($socioAltrui->id));
    }

    public function test_vietata_all_operatore_senza_struttura_view(): void
    {
        $operatore = Utente::factory()->operatore()->create([
            'associazione_id' => $this->associazione->id,
        ]);

        $this->actingAs($operatore)->get('/registro-modifiche')->assertForbidden();
    }

    public function test_accessibile_al_super_admin(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();

        $this->actingAs($superAdmin)
            ->withSession(['associazione_id' => $this->associazione->id])
            ->get('/registro-modifiche')
            ->assertOk();
    }

    public function test_richiede_autenticazione(): void
    {
        $this->get('/registro-modifiche')->assertRedirect('/login');
    }

    /**
     * Il solo causer non basta: un admin del tenant che modifica un dato di
     * un'altra associazione (es. utente spostato di tenant) non porta quella
     * riga nel registro del tenant corrente.
     */
    public function test_il_causer_del_tenant_non_basta_se_il_dato_e_di_un_altro_tenant(): void
    {
        $altra = Associazione::factory()->create();
        $socioAltrui = Socio::factory()->create([
            'associazione_id' => $altra->id,
            'nome' => 'Estraneo',
        ]);
        $this->modificaSocio($this->admin, $socioAltrui, 'EstraneoModificato');

        $response = $this->actingAs($this->admin)->get('/registro-modifiche');

        $response->assertOk();
        $response->assertDontSee('EstraneoModificato');
        $this->assertFalse(
            collect($response->viewData('attivita')->items())->pluck('subject_id')->contains($socioAltrui->id)
        );
    }

    /**
     * Le eliminazioni fisiche restano consultabili: la riga non esiste più
     * nella tabella, ma l'associazione_id loggato in attribute_changes la
     * assegna al tenant.
     */
    public function test_resta_visibile_l_eliminazione_fisica_di_un_dato_del_tenant(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $tessera = Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'numero_tessera' => 'TES-ELIMINATA',
        ]);

        $this->actingAs($this->admin);
        $tessera->delete();
        auth()->logout();
        $this->assertDatabaseMissing('tessere', ['id' => $tessera->id]);

        $eliminazioni = $this->actingAs($this->admin)->get('/registro-modifiche?azione=deleted&modello=Tessera');
        $eliminazioni->assertOk();
        $this->assertTrue(
            collect($eliminazioni->viewData('attivita')->items())->pluck('subject_id')->contains($tessera->id)
        );

        // ...ma non nel registro di un altro tenant
        $altra = Associazione::factory()->create();
        $adminAltrui = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $adminAltrui->assignRole('admin_associazione');
        $altrui = $this->actingAs($adminAltrui)->get('/registro-modifiche?azione=deleted&modello=Tessera');
        $altrui->assertOk();
        $this->assertEmpty($altrui->viewData('attivita')->items());
    }

    public function test_senza_permesso_sull_economia_non_si_sa_che_i_movimenti_ci_sono(): void
    {
        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Affitto palestra']);
        Donazione::factory()->create(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Elsa Generosi']);
        $this->socio();
        $segretario = $this->staff(['segretario']);

        // Anche chiedendo il tipo o l'area per nome: elenco, filtri, conteggio e CSV
        foreach ([[], ['modello' => 'Movimento di prima nota'], ['modello' => 'Donazione'], ['area' => 'Economia']] as $filtri) {
            $pagina = $this->pagina($segretario, $filtri)
                ->assertDontSee('Affitto palestra')->assertDontSee('Elsa Generosi')
                ->assertDontSee('Movimento di prima nota')->assertDontSee('Donazione')->assertDontSee('Economia');
            $this->assertSame($pagina->viewData('attivita')->total(), $this->pagina($segretario)->viewData('attivita')->total());
            $csv = $this->csv($segretario, $filtri);
            $this->assertStringContainsString('Mario Bassi', $csv);
            $this->assertStringNotContainsString('Affitto palestra', $csv);
            $this->assertStringNotContainsString('Donazione', $csv);
        }

        $this->pagina($this->staff(['presidente']), ['area' => 'Economia'])->assertSee('Affitto palestra')->assertSee('Elsa Generosi')->assertDontSee('Mario Bassi');
        $this->assertStringContainsString('Affitto palestra', $this->csv($this->admin, ['modello' => 'Movimento di prima nota']));
    }

    public function test_i_dati_riservati_mostrano_solo_data_operatore_e_tipo(): void
    {
        $socio = $this->socio();
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Livia', 'cognome' => 'Tutrice']);
        $this->actingAs($this->admin);
        DocumentoSocio::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'nome_file' => 'cardiologia.pdf', 'percorso_file' => '', 'tipo_documento' => 'Certificato medico']);
        $tutela = Tutela::query()->forceCreate(['associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'socio_id' => $socio->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);
        activity()->causedBy($this->admin)->performedOn($tutela)->event('tutela_registrata')->withProperties(['valida_dal' => '2026-01-01'])->log('Tutela registrata');
        // Un documento caricato dal socio dalla sua area: anche l'operatore direbbe di chi è
        activity()->causedBy($socio)->performedOn(DocumentoSocio::query()->sole())->event('updated')->log('updated');

        foreach (['Documento del socio' => 'Creazione', 'Tutela di un minore' => 'Registrazione'] as $tipo => $azione) {
            $this->pagina($this->admin, ['modello' => $tipo])
                ->assertSee('Ada Ferri')->assertSee($azione)->assertSee('Dati riservati: il dettaglio non si mostra')
                ->assertDontSee('cardiologia')->assertDontSee('Certificato medico')->assertDontSee('Bassi')->assertDontSee('Livia')
                ->assertDontSee(route('soci.show', $socio));
            $csv = $this->csv($this->admin, ['modello' => $tipo]);
            $this->assertStringContainsString($azione, $csv);
            $this->assertDoesNotMatchRegularExpression('/cardiologia|Certificato medico|Bassi|Livia|2026-01-01/', $csv);
        }
        $this->pagina($this->admin, ['modello' => 'Documento del socio'])->assertSee('Area soci');

        // Dei dati della tutela scritti nella scheda si sa solo che sono cambiati
        $this->actingAs($this->admin);
        $socio->update(['tutore_nome' => 'Nonna Pina', 'note' => 'allergia grave']);
        $this->pagina($this->admin, ['modello' => 'Socio', 'azione' => 'updated'])->assertSee('tutore_nome')->assertSee('valore non mostrato')
            ->assertDontSee('Nonna Pina')->assertDontSee('allergia grave');
    }

    public function test_infortuni_e_schede_dei_minori_solo_per_chi_ne_ha_il_permesso(): void
    {
        $socio = $this->socio();
        $sinistro = Sinistro::query()->forceCreate(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'accaduto_il' => '2026-02-01 10:00', 'dati' => [], 'registrato_da' => 'Ada Ferri']);
        activity('accessi')->causedBy($this->admin)->performedOn($sinistro)->event('consultato')->log('Infortunio aperto');
        activity('accessi')->causedBy($this->admin)->performedOn($socio)->event('consultato')->log('Scheda riservata del minore aperta');

        $presidente = $this->staff(['presidente']);
        $pagina = $this->pagina($presidente)->assertDontSee('Infortunio')->assertDontSee('Scheda riservata');
        $this->assertNotContains('Consultazione', array_column($pagina->viewData('righe'), 'azione'));
        $this->assertStringNotContainsString(';Consultazione;', $this->csv($presidente));

        $this->pagina($this->staff(['presidente', 'referente_minori']))->assertSee('Scheda riservata di un minore')->assertDontSee('Infortunio');
        $this->pagina($this->admin, ['area' => 'Dati riservati'])->assertSee('Infortunio')->assertSee('Scheda riservata di un minore')->assertDontSee('Bassi');
    }

    public function test_i_recapiti_dentro_un_campo_seguono_il_permesso(): void
    {
        $fattura = FatturaEmessa::query()->forceCreate(['associazione_id' => $this->associazione->id, 'data' => '2026-03-01', 'righe' => [], 'aliquota_iva' => 22]);
        activity()->performedOn($fattura)->event('updated')->withChanges(['attributes' => ['cliente' => ['nome' => 'Rosa Conti', 'indirizzo' => 'Via Larga 3', 'dati' => ['codice_fiscale' => 'CNTRSO80A41H501X', 'token' => 'segretissimo']]], 'old' => ['cliente' => null]])->log('updated');
        $revisore = $this->staff(['revisore']);
        $revisore->givePermissionTo('struttura.view');
        $this->assertFalse($revisore->vedeRecapiti());
        foreach ([[$revisore, false], [$this->admin, true]] as [$chi, $vede]) {
            $csv = $this->csv($chi, ['modello' => 'Fattura emessa']);
            $this->assertStringContainsString('Rosa Conti', $csv);
            $this->assertSame($vede, str_contains($csv, 'Via Larga 3'));
            $this->assertStringNotContainsString('segretissimo', $csv);
        }
        $this->assertStringNotContainsString('CNTRSO80A41H501X', $this->csv($revisore));
    }

    public function test_i_limiti_dei_singoli_moduli_valgono_anche_qui(): void
    {
        $presidente = $this->staff(['presidente']);
        $socio = $this->socio();
        foreach (['Casellario' => true, 'Primo soccorso' => false] as $nome => $riservata) {
            $tipo = TipoAbilitazione::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'riservata' => $riservata]);
            Abilitazione::query()->create(['associazione_id' => $this->associazione->id, 'tipo_id' => $tipo->id, 'socio_id' => $socio->id, 'conseguita_il' => '2026-01-10', 'registrata_da' => 'Ada Ferri']);
        }
        foreach (['Mio elenco' => $presidente->id, 'Elenco privato altrui' => $this->admin->id, 'Elenco comune' => null] as $nome => $di) {
            ModelloEsportazione::query()->create(['associazione_id' => $this->associazione->id, 'user_id' => $di, 'nome' => $nome, 'colonne' => [['campo' => 'cognome', 'intestazione' => 'Cognome', 'valore' => null]]]);
        }

        // Un controllo riservato e i modelli personali degli altri non si vedono nemmeno nei loro moduli
        $this->assertSame(1, $this->pagina($presidente, ['modello' => 'Abilitazione o controllo'])->viewData('attivita')->total());
        $this->assertSame(2, $this->pagina($this->admin, ['modello' => 'Abilitazione o controllo'])->viewData('attivita')->total());
        $this->pagina($presidente, ['modello' => 'Modello di esportazione'])->assertSee('Mio elenco')->assertSee('Elenco comune')->assertDontSee('Elenco privato altrui');
    }

    public function test_chi_e_limitato_a_una_sede_non_vede_le_altre_nemmeno_nel_csv(): void
    {
        $nord = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        foreach (['Nordici' => $nord, 'Sudisti' => $sud] as $cognome => $sede) {
            $socio = $this->socio(['cognome' => $cognome, 'sede_id' => $sede->id]);
            Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id]);
            $conto = Conto::query()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id, 'nome' => 'Cassa '.$cognome, 'tipo' => Conto::CASSA, 'saldo_dal' => '2026-01-01']);
            ContaCassa::query()->create(['associazione_id' => $this->associazione->id, 'conto_id' => $conto->id, 'data' => '2026-03-01', 'contato' => 10, 'atteso' => 10, 'nota' => 'Conta '.$cognome]);
        }
        $presidente = $this->staff(['presidente'], $nord);

        $this->pagina($presidente)->assertSee('Mario Nordici')->assertSee('Conta Nordici')->assertDontSee('Sudisti');
        $csv = $this->csv($presidente);
        $this->assertStringContainsString('Conta Nordici', $csv);
        $this->assertStringNotContainsString('Sudisti', $csv);
        // Le donazioni, che non hanno sede, seguono la loro pagina; i progetti e i bandi no
        $this->assertArrayNotHasKey('Raccolta fondi', array_flip($this->pagina($presidente)->viewData('aree')['Economia']));
        $this->pagina($this->admin)->assertSee('Mario Sudisti');
    }

    public function test_chi_e_limitato_a_una_sede_non_vede_ricevute_account_e_sedute_delle_altre(): void
    {
        $a = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'A']);
        $b = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'B']);
        $righe = [];
        foreach (['Dellasede' => $a, 'Altrasede' => $b] as $cognome => $sede) {
            $socio = $this->socio(['cognome' => $cognome, 'sede_id' => $sede->id]);
            $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id]);
            $righe[$cognome] = [
                $this->ricevuta($socio, null),
                $this->ricevuta(null, $evento),
                $this->conRiga(Account::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Account', 'cognome' => $cognome, 'socio_id' => $socio->id])),
            ];
            $articolo = ArticoloMateriale::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Maglia '.$cognome]);
            ConsegnaMateriale::query()->create(['associazione_id' => $this->associazione->id, 'articolo_id' => $articolo->id, 'socio_id' => $socio->id]);
        }
        // Collegata a tutte e due: basta quella che non vede
        $mista = $this->ricevuta($this->socio(['sede_id' => $a->id]), Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $b->id]));
        $seduta = SedutaAmmissione::query()->forceCreate(['associazione_id' => $this->associazione->id, 'riunione_id' => Riunione::factory()->create(['associazione_id' => $this->associazione->id])->id])->id;
        $presidente = $this->staff(['presidente'], $a);

        $viste = collect([1, 2])->flatMap(fn (int $n) => $this->pagina($presidente, ['page' => (string) $n])->viewData('attivita')->pluck('subject_id'));
        $this->assertSame([], array_diff($righe['Dellasede'], $viste->all()));
        $this->assertSame([], array_values(array_intersect([...$righe['Altrasede'], $mista, $seduta], $viste->all())));
        $csv = $this->csv($presidente);
        $this->assertStringContainsString('Account Dellasede', $csv);
        $this->assertDoesNotMatchRegularExpression('/Altrasede|Seduta di ammissione|Consegna di materiale/', $csv);
        // Una ricevuta di quota e una di prenotazione, quelle della sua sede
        $this->assertSame(2, substr_count($this->csv($presidente, ['modello' => 'Ricevuta']), ';Creazione;'));
        // Le sedute e il materiale sono chiusi a chi non vede tutte le sedi, come nelle loro pagine
        $aree = $this->pagina($presidente)->viewData('aree');
        $this->assertNotContains('Seduta di ammissione', $aree['Riunioni e verbali']);
        $this->assertNotContains('Consegna di materiale', $aree['Soci']);

        $tutto = $this->csv($this->staff(['presidente']));
        $this->assertStringContainsString('Altrasede', $tutto);
        $this->assertStringContainsString('Seduta di ammissione', $tutto);
        $this->assertStringContainsString('Consegna di materiale', $tutto);
        $this->assertSame(5, substr_count($this->csv($this->admin, ['modello' => 'Ricevuta']), ';Creazione;'));
    }

    public function test_partecipante_della_sede_a_un_evento_di_un_altra(): void
    {
        $sedi = array_map(fn (string $nome) => Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome]), ['A', 'B']);
        $socio = $this->socio(['sede_id' => $sedi[0]->id]);
        [$suo, $altrui] = array_map(fn (Sede $sede): string => EventoPartecipante::query()->create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id])->id,
            'socio_id' => $socio->id,
        ])->id, $sedi);
        $viste = $this->pagina($this->staff(['presidente'], $sedi[0]), ['modello' => 'Partecipante'])->viewData('attivita')->pluck('subject_id');
        $this->assertContains($suo, $viste);
        $this->assertNotContains($altrui, $viste);
    }

    public function test_tipi_riservati_e_fascicoli_altrui_come_nelle_loro_pagine(): void
    {
        $presidente = $this->staff(['presidente']);
        foreach (['Casellario' => true, 'Primo soccorso' => false] as $nome => $riservata) {
            TipoAbilitazione::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'riservata' => $riservata]);
        }
        foreach ([$presidente, $this->admin] as $chi) {
            $fascicolo = Esportazione::query()->create(['associazione_id' => $this->associazione->id, 'utente_id' => $chi->id, 'richiesta_da' => 'Prova', 'stato' => 'pronta', 'tipo' => Esportazione::FASCICOLO, 'anno' => 2026]);
            activity('accessi')->causedBy($chi)->performedOn($fascicolo)->event('scaricato')->log('Fascicolo scaricato');
        }

        $this->pagina($presidente, ['modello' => 'Tipo di abilitazione'])->assertSee('Primo soccorso')->assertDontSee('Casellario');
        $this->pagina($this->admin, ['modello' => 'Tipo di abilitazione'])->assertSee('Casellario');
        $this->assertSame(1, $this->pagina($presidente, ['modello' => 'Archivio dei dati'])->viewData('attivita')->total());
        $this->assertSame(2, $this->pagina($this->admin, ['modello' => 'Archivio dei dati'])->viewData('attivita')->total());
    }

    public function test_il_nome_e_quello_di_adesso_con_il_collegamento_e_degli_eliminati_quello_registrato(): void
    {
        $socio = $this->socio();
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2026]);
        $this->modificaSocio($this->admin, $socio, 'Marione');

        $pagina = $this->pagina($this->admin, ['modello' => 'Quota'])->assertSee('2026 · Marione Bassi');
        $this->assertSame(route('soci.show', $socio), collect($pagina->viewData('righe'))->sole()['url']);
        foreach ($this->pagina($this->admin, ['modello' => 'Socio'])->viewData('righe') as $riga) {
            $this->assertSame('Marione Bassi', $riga['nome']);
            $this->assertSame(route('soci.show', $socio), $riga['url']);
        }

        // Nel cestino il nome resta, la pagina non si apre più
        $quota->delete();
        $socio->delete();
        $riga = collect($this->pagina($this->admin, ['modello' => 'Socio'])->viewData('righe'))->first();
        $this->assertSame(['Marione Bassi', null], [$riga['nome'], $riga['url']]);
        $socio->forceDelete();
        $riga = collect($this->pagina($this->admin, ['modello' => 'Socio', 'azione' => 'deleted'])->viewData('righe'))->first();
        $this->assertSame(['Marione Bassi', null], [$riga['nome'], $riga['url']]);
        $this->assertContains(['campo' => 'cognome', 'prima' => 'Bassi', 'dopo' => null], $riga['campi']);
    }

    public function test_chi_e_stato_anonimizzato_non_ricompare(): void
    {
        $socio = $this->socio(['cognome' => 'Vecchionome', 'telefono' => '3331112222']);
        $socio->update(['cognome' => 'Nuovonome']);
        app(AnonimizzaSocio::class)->riduci($socio);
        $this->pagina($this->admin)->assertSee('Mario Nuovonome')->assertDontSee('Vecchionome')->assertDontSee('3331112222');

        // Un account cancellato dall'interessato, con la domanda ancora in attesa
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Dora', 'cognome' => 'Sparita']);
        activity()->causedBy($account)->performedOn($account)->event('dati_personali_richiesti')->log('Richiesta dell\'archivio dei dati personali');
        $inAttesa = $this->socio(['nome' => 'Dora', 'cognome' => 'Sparita', 'stato' => Socio::STATO_IN_ATTESA, 'telefono' => '3334445555']);
        RichiestaIscrizione::query()->forceCreate(['associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'socio_id' => $inAttesa->id, 'stato' => RichiestaIscrizione::STATO_IN_ATTESA, 'dati_form' => ['nome' => 'Dora']]);
        $this->pagina($this->admin)->assertSee('Dora Sparita');
        $account->anonimizza();

        $this->pagina($this->admin)->assertSee('Richiesta dei dati')->assertDontSee('Sparita')->assertDontSee('3334445555');
        $this->assertStringNotContainsString('Sparita', $this->csv($this->admin));
        // Lo stesso per una pre-iscrizione approvata e mai pagata
        $daPagare = $this->socio(['nome' => 'Elio', 'cognome' => 'Sparito', 'stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO, 'telefono' => '3337778888']);
        $nota = NotaSocio::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $daPagare->id, 'autore_id' => $this->admin->id, 'testo' => 'Ha saltato il colloquio']);
        $this->pagina($this->admin)->assertSee('Elio Sparito')->assertSee('Ha saltato il colloquio');
        $daPagare->forceDelete();
        $this->pagina($this->admin)->assertDontSee('Sparito')->assertDontSee('3337778888')->assertDontSee('Ha saltato il colloquio');
        $this->assertStringNotContainsString('colloquio', $this->csv($this->admin));
        $this->assertTrue(collect($this->pagina($this->admin, ['modello' => 'Nota socio'])->viewData('attivita')->items())->contains('subject_id', $nota->id));
        // Resta la traccia dell'eliminazione, senza dati
        $this->assertTrue(collect($this->pagina($this->admin, ['azione' => 'deleted'])->viewData('attivita')->items())->contains('subject_id', $inAttesa->id));
    }

    public function test_il_filtro_azione_trova_tutto_cio_che_ha_la_stessa_etichetta(): void
    {
        $socio = $this->socio();
        foreach (['esportato', 'esportazione', 'dati_personali_esportati', 'scaricato', 'dati_personali_scaricati', 'eliminato', 'consultato'] as $evento) {
            activity()->causedBy($this->admin)->performedOn($socio)->event($evento)->log('Prova');
        }
        $trovati = fn (string $azione): array => collect($this->pagina($this->admin, ['azione' => $azione])->viewData('attivita')->items())->pluck('event')->sort()->values()->all();

        $this->assertSame(['dati_personali_esportati', 'esportato', 'esportazione'], $trovati('esportato'));
        $this->assertSame(['dati_personali_scaricati', 'scaricato'], $trovati('scaricato'));
        $this->assertSame(['eliminato'], $trovati('deleted'));
        $this->assertSame(['created'], array_values(array_unique($trovati('created'))));
    }

    public function test_filtra_per_area_e_per_giorno_italiano(): void
    {
        $socio = $this->socio();
        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Bolletta']);
        // Le 23:30 UTC del 10 gennaio in Italia sono già l'11
        Activity::query()->where('subject_id', $socio->id)->update(['created_at' => '2026-01-10 23:30:00']);

        $this->pagina($this->admin, ['area' => 'Soci', 'dal' => '2026-01-11', 'al' => '2026-01-11'])->assertSee('Mario Bassi')->assertSee('11/01/2026 00:30:00')->assertDontSee('Bolletta');
        $this->assertSame(0, $this->pagina($this->admin, ['al' => '2026-01-10'])->viewData('attivita')->total());
        // Un tipo di un'altra area vince sull'area; un valore senza senso non filtra
        $this->assertSame('Economia', $this->pagina($this->admin, ['area' => 'Soci', 'modello' => 'Movimento di prima nota'])->assertSee('Bolletta')->viewData('filtri')['area']);
        $this->assertSame('', $this->pagina($this->admin, ['dal' => 'ieri'])->viewData('filtri')['dal']);
    }

    public function test_il_csv_ha_i_filtri_della_pagina_e_ferma_le_formule(): void
    {
        $this->actingAs($this->admin);
        $this->socio(['nome' => '=HYPERLINK("http://male.test")', 'cognome' => 'Furbi']);
        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Bolletta']);

        $csv = $this->csv($this->admin, ['modello' => 'Socio']);
        $this->assertStringStartsWith("\xEF\xBB\xBFData;Operatore;Azione;Area;Tipo;Elemento;Dettaglio\n", $csv);
        $this->assertStringContainsString('"\'=HYPERLINK', $csv);
        $this->assertStringNotContainsString('Bolletta', $csv);
        $this->assertSame(2, substr_count(trim($csv), "\n") + 1);

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->staff(['operatore']))->get(route('registro-modifiche.export'))->assertForbidden();
        $altro = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $altro->assignRole('admin_associazione');
        $this->assertStringNotContainsString('Furbi', $this->csv($altro));
    }

    public function test_le_code_delle_email_non_ci_sono_e_i_gettoni_non_si_leggono(): void
    {
        $socio = $this->socio();
        activity()->performedOn((new EmailQueue)->forceFill(['id' => $socio->id]))->event('created')->log('Testo del messaggio in coda');
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'payment_token' => 'gettone-segreto-123']);

        $this->pagina($this->admin)->assertDontSee('Testo del messaggio in coda')->assertDontSee('gettone-segreto-123');
        $this->assertStringNotContainsString('gettone-segreto-123', $this->csv($this->admin));
    }

    public function test_le_letture_non_crescono_con_le_righe(): void
    {
        $conta = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->pagina($this->admin, ['area' => 'Tessere e quote']);

            return count(DB::getQueryLog());
        };
        $crea = function (int $quante): void {
            $this->actingAs($this->admin);
            foreach (range(1, $quante) as $i) {
                Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio(['cognome' => 'Bassi '.$i])->id]);
            }
        };
        $crea(2);
        $this->pagina($this->admin);
        $poche = $conta();
        $crea(15);
        $this->assertSame($poche, $conta());
    }
}
