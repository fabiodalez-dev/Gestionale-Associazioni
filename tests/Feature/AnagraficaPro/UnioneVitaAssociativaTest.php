<?php

namespace Tests\Feature\AnagraficaPro;

use App\Models\Account;
use App\Models\AdesioneProposta;
use App\Models\Associazione;
use App\Models\AttivitaAdmin;
use App\Models\CampoPersonalizzato;
use App\Models\Candidatura;
use App\Models\Carica;
use App\Models\Cessazione;
use App\Models\ConflittoRiunione;
use App\Models\Consenso;
use App\Models\DelegaRiunione;
use App\Models\DichiarazioneInteressi;
use App\Models\Discussione;
use App\Models\DiscussioneIscrizione;
use App\Models\DiscussioneMessaggio;
use App\Models\DiscussioneProfilo;
use App\Models\DiscussioneSegnalazione;
use App\Models\DiscussioneSpazio;
use App\Models\Elezione;
use App\Models\EmailLog;
use App\Models\EmailQueue;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Mansione;
use App\Models\NotaSocio;
use App\Models\Nucleo;
use App\Models\OpportunitaCrm;
use App\Models\Prenotazione;
use App\Models\PromemoriaInviato;
use App\Models\Proposta;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaModificaDati;
use App\Models\RispostaSondaggio;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\RubricaContatto;
use App\Models\RubricaScheda;
use App\Models\ScambioTurno;
use App\Models\SchedaMinore;
use App\Models\Socio;
use App\Models\Sondaggio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tag;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\TurnoContributo;
use App\Models\Tutela;
use App\Models\Utente;
use App\Models\ValoreCampoPersonalizzato;
use App\Models\VotanteElezione;
use App\Models\VotanteRiunione;
use App\Models\VotazioneRiunione;
use App\Models\VotoRiunione;
use App\Services\AnagraficaPro\MergeSociService;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Unione di due schede dello stesso socio: turni, cariche, riunioni, voti e tutto ciò che si lega alla persona. */
class UnioneVitaAssociativaTest extends TestCase
{
    use RefreshDatabase;

    /** Tabelle legate a un socio che l'unione non tocca apposta, con il motivo. */
    private const RESTANO = [
        'estratto_conto_righe.socio_id' => 'registro che non si riscrive: storni e nuovi addebiti li fa EstrattoContoService',
    ];

    private Associazione $associazione;

    private Socio $principale;

    private Socio $doppia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->principale = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri']);
        $this->doppia = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri']);
    }

    private function socio(array $dati = []): Socio
    {
        return Socio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $modello
     * @return T
     */
    private function crea(string $modello, array $dati): Model
    {
        $riga = (new $modello)->forceFill($dati + ['associazione_id' => $this->associazione->id]);
        $riga->save();

        return $riga;
    }

    /** @return array<string, mixed> */
    private function unisci(): array
    {
        return app(MergeSociService::class)->merge($this->principale, $this->doppia);
    }

    private function avvisi(array $esito): string
    {
        return implode(' ', $esito['avvisi']);
    }

    private function assertDelPrincipale(Model $riga, string $colonna = 'socio_id'): void
    {
        $this->assertSame($this->principale->id, $riga->newQueryWithoutScopes()->whereKey($riga->getKey())->value($colonna), $riga->getTable().'.'.$colonna);
    }

    private function riunione(array $dati = [], bool $svolta = false): Riunione
    {
        $factory = Riunione::factory()->assemblea();

        return ($svolta ? $factory->svolta() : $factory)->create($dati + ['associazione_id' => $this->associazione->id, 'max_deleghe_per_socio' => 2]);
    }

    private function partecipante(Riunione $riunione, Socio $socio, string $stato, array $dati = []): RiunionePartecipante
    {
        return $this->crea(RiunionePartecipante::class, $dati + ['riunione_id' => $riunione->id, 'socio_id' => $socio->id, 'stato' => $stato, 'avente_diritto_voto' => false]);
    }

    private function assegnazione(Turno $turno, Socio $socio, array $dati = []): TurnoAssegnazione
    {
        return $this->crea(TurnoAssegnazione::class, $dati + ['turno_id' => $turno->id, 'socio_id' => $socio->id, 'stato' => TurnoAssegnazione::STATO_CONFERMATO]);
    }

    private function delega(Riunione $riunione, Socio $da, Socio $a): DelegaRiunione
    {
        return $this->crea(DelegaRiunione::class, ['riunione_id' => $riunione->id, 'delegante_socio_id' => $da->id, 'delegato_socio_id' => $a->id, 'origine' => DelegaRiunione::ORIGINE_SEGRETERIA]);
    }

    /** Una tabella nuova con un riferimento al socio fa fallire questa prova finché l'unione non la considera. */
    public function test_ogni_tabella_legata_a_un_socio_passa_dall_unione(): void
    {
        $viste = [];
        DB::listen(function (QueryExecuted $query) use (&$viste): void {
            if (in_array($this->doppia->id, $query->bindings, true)) {
                $viste[] = str_replace(['`', '"'], '', $query->sql);
            }
        });
        $this->unisci();

        $fuori = [];
        foreach (Schema::getTables(DB::connection()->getDatabaseName() === ':memory:' ? null : DB::connection()->getDatabaseName()) as $tabella) {
            foreach (Schema::getForeignKeys($tabella['name']) as $chiave) {
                $nome = $tabella['name'].'.'.$chiave['columns'][0];
                if ($chiave['foreign_table'] !== 'soci' || isset(self::RESTANO[$nome])) {
                    continue;
                }
                $trovata = array_filter($viste, fn (string $sql): bool => preg_match('/\b'.$tabella['name'].'\b/', $sql) === 1 && str_contains($sql, $chiave['columns'][0].' ='));
                if ($trovata === []) {
                    $fuori[] = $nome;
                }
            }
        }
        $this->assertSame([], $fuori, 'Tabelle legate a un socio che l\'unione delle schede doppie non considera.');
    }

    public function test_i_turni_passano_con_le_ore_e_le_sostituzioni(): void
    {
        $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id]);
        $assegnazione = $this->assegnazione($turno, $this->doppia, ['ore_effettive' => 3]);
        $scambio = $this->crea(ScambioTurno::class, ['assegnazione_id' => $assegnazione->id]);
        $racconto = TurnoContributo::create(['associazione_id' => $this->associazione->id, 'turno_id' => $turno->id, 'socio_id' => $this->doppia->id, 'testo' => 'Tutto bene']);

        $esito = $this->unisci();

        $this->assertDelPrincipale($racconto);
        $this->assertDelPrincipale($assegnazione);
        $this->assertSame('3.00', $assegnazione->fresh()->ore_effettive);
        $this->assertTrue($scambio->fresh()->aperto);
        $this->assertSame([1, []], [$esito['turni'], $esito['avvisi']]);
    }

    public function test_nello_stesso_turno_resta_un_assegnazione_sola(): void
    {
        [$primo, $secondo] = Turno::factory()->count(2)->create(['associazione_id' => $this->associazione->id])->all();
        $proposta = $this->assegnazione($primo, $this->principale, ['stato' => TurnoAssegnazione::STATO_PROPOSTO]);
        $confermata = $this->assegnazione($primo, $this->doppia, ['ore_effettive' => 4, 'valore_orario' => 12]);
        $scambio = $this->crea(ScambioTurno::class, ['assegnazione_id' => $confermata->id]);
        $piuOre = $this->assegnazione($secondo, $this->principale, ['ore_effettive' => 5]);
        $menoOre = $this->assegnazione($secondo, $this->doppia, ['ore_effettive' => 2]);
        $tenuto = $this->crea(ScambioTurno::class, ['assegnazione_id' => $piuOre->id]);
        $chiuso = $this->crea(ScambioTurno::class, ['assegnazione_id' => $menoOre->id]);

        $esito = $this->unisci();

        $proposta->refresh();
        $this->assertSame([TurnoAssegnazione::STATO_CONFERMATO, '4.00', '12.00'], [$proposta->stato, $proposta->ore_effettive, $proposta->valore_orario]);
        $this->assertSame('5.00', $piuOre->fresh()->ore_effettive);
        $this->assertSame(2, TurnoAssegnazione::query()->withoutGlobalScopes()->count());
        $this->assertSame([$proposta->id, true], [$scambio->fresh()->assegnazione_id, $scambio->fresh()->aperto]);
        $this->assertTrue($tenuto->fresh()->aperto);
        $this->assertSame([$piuOre->id, ScambioTurno::ANNULLATO, null], [$chiuso->fresh()->assegnazione_id, $chiuso->fresh()->stato, $chiuso->fresh()->aperto]);
        $this->assertStringContainsString('2 turni avevano entrambe le schede', $this->avvisi($esito));
    }

    public function test_chi_si_era_offerto_a_se_stesso_torna_a_cercare_un_sostituto(): void
    {
        $assegnazione = $this->assegnazione(Turno::factory()->create(['associazione_id' => $this->associazione->id]), $this->principale);
        $scambio = $this->crea(ScambioTurno::class, ['assegnazione_id' => $assegnazione->id, 'sostituto_id' => $this->doppia->id, 'stato' => ScambioTurno::DA_APPROVARE]);

        $this->unisci();

        $this->assertSame([ScambioTurno::CERCA, null], [$scambio->fresh()->stato, $scambio->fresh()->sostituto_id]);
    }

    public function test_le_cariche_passano_e_quella_doppia_si_segnala(): void
    {
        $carica = fn (Socio $socio, string $ruolo, ?string $fine = null): Carica => Carica::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'ruolo' => $ruolo, 'fine' => $fine]);
        $carica($this->principale, 'Tesoriere');
        $doppia = $carica($this->doppia, 'Tesoriere');
        $carica($this->principale, 'Segretario');
        $finita = $carica($this->doppia, 'Segretario', OraItaliana::giorno()->subMonth()->toDateString());

        $esito = $this->unisci();

        $this->assertDelPrincipale($doppia);
        $this->assertDelPrincipale($finita);
        $this->assertSame(2, $esito['cariche']);
        $this->assertStringContainsString('stessa carica attiva (Tesoriere)', $this->avvisi($esito));
    }

    public function test_le_presenze_alle_riunioni_passano_una_volta_sola(): void
    {
        [$sola, $assente, $insieme] = [$this->riunione(svolta: true), $this->riunione(svolta: true), $this->riunione(svolta: true)];
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $passa = $this->partecipante($sola, $this->doppia, RiunionePartecipante::STATO_CONFERMATO);
        $sua = $this->partecipante($assente, $this->principale, RiunionePartecipante::STATO_ASSENTE);
        $this->partecipante($assente, $this->doppia, RiunionePartecipante::STATO_CONFERMATO, ['presente_at' => '2026-05-01 19:00:00', 'avente_diritto_voto' => true, 'carica_ruolo' => 'Presidente', 'utente_id' => $utente->id]);
        $presente = $this->partecipante($insieme, $this->principale, RiunionePartecipante::STATO_CONFERMATO, ['presente_at' => '2026-06-01 19:00:00']);
        $this->partecipante($insieme, $this->doppia, RiunionePartecipante::STATO_CONFERMATO, ['presente_at' => '2026-06-01 20:00:00']);

        $esito = $this->unisci();

        $this->assertDelPrincipale($passa);
        $sua->refresh();
        $this->assertSame([RiunionePartecipante::STATO_CONFERMATO, true, 'Presidente', $utente->id, '2026-05-01 19:00:00'], [$sua->stato, $sua->avente_diritto_voto, $sua->carica_ruolo, $sua->utente_id, $sua->presente_at->format('Y-m-d H:i:s')]);
        $this->assertSame('2026-06-01 19:00:00', $presente->fresh()->presente_at->format('Y-m-d H:i:s'));
        $this->assertSame(3, RiunionePartecipante::query()->withoutGlobalScopes()->count());
        $this->assertSame(3, $esito['riunioni']);
        $this->assertStringContainsString('In 1 riunioni risultavano presenti entrambe', $this->avvisi($esito));
    }

    public function test_le_deleghe_passano_senza_delegare_se_stessi(): void
    {
        [$altro, $terzo] = [$this->socio(), $this->socio()];
        [$fraLoro, $doppia, $tenuta, $data] = [$this->riunione(), $this->riunione(), $this->riunione(svolta: true), $this->riunione()];
        $tolta = $this->delega($fraLoro, $this->principale, $this->doppia);
        $sua = $this->delega($doppia, $this->principale, $altro);
        $seconda = $this->delega($doppia, $this->doppia, $terzo);
        $storica = $this->delega($tenuta, $this->doppia, $this->principale);
        $passa = $this->delega($data, $this->doppia, $altro);
        $ricevuta = $this->delega($data, $terzo, $this->doppia);

        $esito = $this->unisci();

        $this->assertModelMissing($tolta);
        $this->assertModelMissing($seconda);
        $this->assertDelPrincipale($sua, 'delegante_socio_id');
        $this->assertDelPrincipale($passa, 'delegante_socio_id');
        $this->assertDelPrincipale($ricevuta, 'delegato_socio_id');
        $this->assertSame($this->doppia->id, $storica->fresh()->delegante_socio_id);
        $avvisi = $this->avvisi($esito);
        $this->assertStringContainsString('2 deleghe per riunioni da tenere sono state tolte', $avvisi);
        $this->assertStringContainsString('1 deleghe di riunioni già tenute restano', $avvisi);
        // Nell'ultima il socio ora ha sia dato sia ricevuto una delega
        $this->assertStringContainsString('Per 1 riunioni da tenere il socio ha troppe deleghe', $avvisi);
    }

    public function test_i_voti_passano_e_nessuno_si_cancella(): void
    {
        $delegante = $this->socio();
        [$sola, $entrambe] = [0, 1];
        $riunione = $this->riunione(svolta: true);
        $votazioni = collect([$sola, $entrambe])->map(fn (int $punto) => VotazioneRiunione::factory()->create(['associazione_id' => $this->associazione->id, 'riunione_id' => $riunione->id, 'punto_indice' => $punto]));
        $vota = function (VotazioneRiunione $votazione, Socio $votante, Socio $per): array {
            return [
                $this->crea(VotanteRiunione::class, ['votazione_id' => $votazione->id, 'votante_socio_id' => $votante->id, 'rappresentato_socio_id' => $per->id]),
                $this->crea(VotoRiunione::class, ['votazione_id' => $votazione->id, 'opzione' => VotoRiunione::FAVOREVOLE, 'socio_id' => $per->id]),
            ];
        };
        [$votante, $voto] = $vota($votazioni[0], $this->doppia, $this->doppia);
        [$delegato] = $vota($votazioni[0], $this->doppia, $delegante);
        $vota($votazioni[1], $this->principale, $this->principale);
        [$secondo, $secondoVoto] = $vota($votazioni[1], $this->doppia, $this->doppia);

        $elezione = $this->crea(Elezione::class, ['riunione_id' => $riunione->id, 'organo' => 'Consiglio direttivo', 'posti' => 3, 'max_preferenze' => 2, 'candidature_dal' => now()->subMonth(), 'candidature_al' => now()->subWeek()]);
        $scheda = fn (int $turno, Socio $socio): VotanteElezione => $this->crea(VotanteElezione::class, ['elezione_id' => $elezione->id, 'turno' => $turno, 'votante_socio_id' => $socio->id, 'rappresentato_socio_id' => $socio->id]);
        $scheda(1, $this->principale);
        $doppioTurno = $scheda(1, $this->doppia);
        $ballottaggio = $scheda(2, $this->doppia);
        $sua = $this->crea(Candidatura::class, ['elezione_id' => $elezione->id, 'origine' => 'segreteria', 'socio_id' => $this->principale->id]);
        $altra = $this->crea(Candidatura::class, ['elezione_id' => $elezione->id, 'origine' => 'segreteria', 'socio_id' => $this->doppia->id]);

        $esito = $this->unisci();

        foreach (['votante_socio_id', 'rappresentato_socio_id'] as $colonna) {
            $this->assertDelPrincipale($votante, $colonna);
            $this->assertDelPrincipale($ballottaggio, $colonna);
        }
        $this->assertDelPrincipale($voto);
        $this->assertDelPrincipale($delegato, 'votante_socio_id');
        $this->assertSame($delegante->id, $delegato->fresh()->rappresentato_socio_id);
        $this->assertSame([$this->doppia->id, $this->doppia->id], [$secondo->fresh()->rappresentato_socio_id, $secondoVoto->fresh()->socio_id]);
        $this->assertSame($this->doppia->id, $doppioTurno->fresh()->rappresentato_socio_id);
        $this->assertSame([4, 4, 3], [VotanteRiunione::query()->withoutGlobalScopes()->count(), VotoRiunione::query()->withoutGlobalScopes()->count(), VotanteElezione::query()->withoutGlobalScopes()->count()]);
        $this->assertSame([$this->principale->id, $this->doppia->id], [$sua->fresh()->socio_id, $altra->fresh()->socio_id]);
        $this->assertStringContainsString('In 2 votazioni avevano votato entrambe', $this->avvisi($esito));
        // Nessuna delle due è sulla scheda di voto: non c'è niente da dividere
        $this->assertStringNotContainsString('compare due volte fra i candidati', $this->avvisi($esito));
    }

    public function test_candidato_due_volte_resta_una_candidatura_votabile(): void
    {
        $candidature = [];
        foreach ([Elezione::STATO_CANDIDATURE, Elezione::STATO_VOTO, Elezione::STATO_PROCLAMATA] as $stato) {
            $elezione = $this->crea(Elezione::class, ['riunione_id' => $this->riunione()->id, 'organo' => 'Consiglio direttivo', 'posti' => 3, 'max_preferenze' => 2, 'candidature_dal' => now()->subMonth(), 'candidature_al' => now()->addWeek(), 'stato' => $stato]);
            foreach ([$this->principale, $this->doppia] as $socio) {
                $candidature[$stato][] = $this->crea(Candidatura::class, ['elezione_id' => $elezione->id, 'origine' => 'segreteria', 'socio_id' => $socio->id, 'accettata_at' => now()]);
            }
        }

        $avvisi = $this->avvisi($this->unisci());

        $valide = fn (string $stato): array => array_map(fn (Candidatura $c): bool => $c->fresh()->isValida(), $candidature[$stato]);
        $this->assertSame([true, false], $valide(Elezione::STATO_CANDIDATURE));
        // A voto aperto, o a elezione chiusa, le schede di voto non si toccano
        $this->assertSame([true, true], $valide(Elezione::STATO_VOTO));
        $this->assertSame([true, true], $valide(Elezione::STATO_PROCLAMATA));
        $this->assertStringContainsString('In 1 elezioni il socio era candidato con entrambe le schede: ne resta una sola', $avvisi);
        $this->assertStringContainsString('In 1 elezioni già al voto il socio compare due volte', $avvisi);
        $this->assertStringContainsString('le candidature a 1 elezioni concluse', $avvisi);
    }

    public function test_fra_due_candidature_resta_quella_accettata(): void
    {
        $passano = [];
        foreach ([Elezione::STATO_CANDIDATURE, Elezione::STATO_VOTO] as $stato) {
            foreach ([['accettata_at' => null], ['accettata_at' => now(), 'ritirata_at' => now()]] as $nonValida) {
                $elezione = $this->crea(Elezione::class, ['riunione_id' => $this->riunione()->id, 'organo' => 'Consiglio direttivo', 'posti' => 3, 'max_preferenze' => 2, 'candidature_dal' => now()->subMonth(), 'candidature_al' => now()->addWeek(), 'stato' => $stato]);
                $this->crea(Candidatura::class, $nonValida + ['elezione_id' => $elezione->id, 'origine' => 'segreteria', 'socio_id' => $this->principale->id]);
                $passano[] = $this->crea(Candidatura::class, ['elezione_id' => $elezione->id, 'origine' => 'segreteria', 'socio_id' => $this->doppia->id, 'accettata_at' => now()]);
            }
        }

        $esito = $this->unisci();

        foreach ($passano as $candidatura) {
            $this->assertDelPrincipale($candidatura);
            $this->assertTrue($candidatura->fresh()->isValida());
        }
        $this->assertSame(4, Candidatura::query()->withoutGlobalScopes()->count());
        $this->assertStringContainsString('In 4 elezioni il socio era candidato con entrambe le schede: ne resta una sola', $this->avvisi($esito));
        $this->assertStringNotContainsString('compare due volte', $this->avvisi($esito));
    }

    public function test_note_consensi_email_e_richieste_passano(): void
    {
        $adesso = ['socio_id' => $this->doppia->id];
        $richiesta = RichiestaModificaDati::factory()->create($adesso + ['associazione_id' => $this->associazione->id]);
        $attivita = AttivitaAdmin::factory()->create(['associazione_id' => $this->associazione->id, 'notabile_type' => $this->doppia->getMorphClass(), 'notabile_id' => $this->doppia->id]);
        $righe = [
            NotaSocio::factory()->create($adesso + ['associazione_id' => $this->associazione->id]),
            $this->crea(Consenso::class, $adesso + ['chiave' => Consenso::CHIAVE_PRIVACY, 'testo' => 'Privacy', 'accettato' => true, 'origine' => 'prova']),
            $this->crea(OpportunitaCrm::class, $adesso + ['pipeline' => 'soci', 'fase' => 'nuovo', 'titolo' => 'Rientro', 'deleted_at' => now()]),
            $this->crea(EmailLog::class, $adesso + ['to_email' => 'anna@example.com', 'subject' => 'Ciao', 'status' => 'sent']),
            $this->crea(EmailQueue::class, $adesso + ['batch_id' => (string) str()->uuid(), 'to_email' => 'anna@example.com', 'subject' => 'Ciao', 'body_html' => 'Ciao']),
            $richiesta,
        ];

        $this->unisci();

        foreach ($righe as $riga) {
            $this->assertDelPrincipale($riga);
        }
        $this->assertDelPrincipale($richiesta, 'origine_id');
        $this->assertDelPrincipale($attivita, 'notabile_id');
    }

    public function test_i_promemoria_gia_mandati_non_ripartono(): void
    {
        $documento = (string) str()->uuid();
        $promemoria = fn (Socio $socio, string $riferimento): PromemoriaInviato => $this->crea(PromemoriaInviato::class, ['socio_id' => $socio->id, 'riferimento_id' => $riferimento, 'tipo' => PromemoriaInviato::TIPO_DOCUMENTO_SCADENZA, 'step' => 30, 'inviato_at' => now()]);
        $promemoria($this->principale, (string) str()->uuid());
        $suo = $promemoria($this->doppia, $documento);

        $this->unisci();

        $this->assertDelPrincipale($suo);
    }

    public function test_etichette_e_campi_personalizzati_si_uniscono(): void
    {
        $tag = fn (string $nome): Tag => $this->crea(Tag::class, ['nome_tag' => $nome]);
        [$comune, $solo] = [$tag('Coro'), $tag('Teatro')];
        $this->principale->tags()->attach($comune->id);
        $this->doppia->tags()->attach([$comune->id, $solo->id]);
        $mansione = Mansione::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->doppia->mansioni()->attach($mansione->id);

        $campi = collect(['manca', 'vuoto', 'diverso', 'uguale'])->mapWithKeys(fn (string $nome) => [$nome => $this->crea(CampoPersonalizzato::class, ['nome_campo' => $nome, 'tipo_campo' => 'testo'])->id]);
        $valore = fn (Socio $socio, string $campo, ?string $valore) => ValoreCampoPersonalizzato::create(['socio_id' => $socio->id, 'campo_id' => $campi[$campo], 'valore' => $valore]);
        foreach (['vuoto' => '', 'diverso' => 'M', 'uguale' => 'sì'] as $campo => $v) {
            $valore($this->principale, $campo, $v);
        }
        foreach (['manca' => 'A', 'vuoto' => 'B', 'diverso' => 'L', 'uguale' => 'sì'] as $campo => $v) {
            $valore($this->doppia, $campo, $v);
        }

        $esito = $this->unisci();

        $this->assertEqualsCanonicalizing([$comune->id, $solo->id], DB::table('socio_tags')->where('socio_id', $this->principale->id)->pluck('tag_id')->all());
        $this->assertSame([$mansione->id], DB::table('socio_mansioni')->where('socio_id', $this->principale->id)->pluck('mansione_id')->all());
        $valori = ValoreCampoPersonalizzato::query()->where('socio_id', $this->principale->id)->pluck('valore', 'campo_id');
        $this->assertSame(['A', 'B', 'M', 'sì'], $campi->map(fn (string $id) => $valori[$id])->values()->all());
        $this->assertStringContainsString('1 campi personalizzati avevano valori diversi', $this->avvisi($esito));
    }

    public function test_proposte_discussioni_e_rubrica_passano(): void
    {
        $proposta = $this->crea(Proposta::class, ['socio_id' => $this->doppia->id, 'titolo' => 'Un corso', 'testo' => 'Testo', 'categoria' => 'attivita', 'destinatario' => 'direttivo']);
        $altrui = $this->crea(Proposta::class, ['socio_id' => $this->socio()->id, 'titolo' => 'Una gita', 'testo' => 'Testo', 'categoria' => 'attivita', 'destinatario' => 'direttivo']);
        foreach ([$this->principale, $this->doppia] as $socio) {
            $this->crea(AdesioneProposta::class, ['proposta_id' => $altrui->id, 'socio_id' => $socio->id]);
        }
        $spazio = $this->crea(DiscussioneSpazio::class, ['nome' => 'Generale']);
        $discussione = $this->crea(Discussione::class, ['spazio_id' => $spazio->id, 'socio_id' => $this->doppia->id, 'titolo' => 'Ciao', 'ultima_attivita_at' => now()]);
        $messaggio = $this->crea(DiscussioneMessaggio::class, ['discussione_id' => $discussione->id, 'socio_id' => $this->doppia->id, 'testo' => 'Ciao']);
        foreach ([$this->principale, $this->doppia] as $socio) {
            $this->crea(DiscussioneIscrizione::class, ['discussione_id' => $discussione->id, 'socio_id' => $socio->id]);
        }
        $segnalazione = $this->crea(DiscussioneSegnalazione::class, ['messaggio_id' => $messaggio->id, 'socio_id' => $this->doppia->id]);
        $scheda = $this->crea(RubricaScheda::class, ['socio_id' => $this->doppia->id, 'attiva' => true]);
        $altro = $this->socio();
        $mandato = $this->crea(RubricaContatto::class, ['mittente_socio_id' => $this->doppia->id, 'destinatario_socio_id' => $altro->id, 'oggetto' => 'Ciao']);
        $ricevuto = $this->crea(RubricaContatto::class, ['mittente_socio_id' => $altro->id, 'destinatario_socio_id' => $this->doppia->id, 'oggetto' => 'Ciao']);

        $this->unisci();

        foreach ([$proposta, $discussione, $messaggio, $segnalazione, $scheda] as $riga) {
            $this->assertDelPrincipale($riga);
        }
        $this->assertDelPrincipale($mandato, 'mittente_socio_id');
        $this->assertDelPrincipale($ricevuto, 'destinatario_socio_id');
        // Una persona, un'adesione e un'iscrizione sola
        $this->assertSame([$this->principale->id], AdesioneProposta::query()->withoutGlobalScopes()->pluck('socio_id')->all());
        $this->assertSame([$this->principale->id], DiscussioneIscrizione::query()->withoutGlobalScopes()->pluck('socio_id')->all());
    }

    public function test_chi_era_sospeso_dalle_discussioni_resta_sospeso(): void
    {
        $this->crea(DiscussioneProfilo::class, ['socio_id' => $this->principale->id, 'regolamento_accettato_at' => '2026-01-10 10:00:00']);
        $this->crea(DiscussioneProfilo::class, ['socio_id' => $this->doppia->id, 'sospeso_at' => '2026-03-01 10:00:00', 'sospeso_motivo' => 'Offese']);

        $this->unisci();

        $profilo = DiscussioneProfilo::query()->withoutGlobalScopes()->sole();
        $this->assertSame([$this->principale->id, 'Offese', '2026-01-10'], [$profilo->socio_id, $profilo->sospeso_motivo, $profilo->regolamento_accettato_at->toDateString()]);
        $this->assertNotNull($profilo->sospeso_at);
    }

    public function test_un_profilo_solo_del_duplicato_passa_intero(): void
    {
        $profilo = $this->crea(DiscussioneProfilo::class, ['socio_id' => $this->doppia->id, 'sospeso_at' => now(), 'sospeso_motivo' => 'Offese']);

        $this->unisci();

        $this->assertDelPrincipale($profilo);
        $this->assertSame('Offese', $profilo->fresh()->sospeso_motivo);
    }

    public function test_dichiarazioni_e_conflitti_di_interesse(): void
    {
        $dichiara = fn (Socio $socio, int $anno): DichiarazioneInteressi => $this->crea(DichiarazioneInteressi::class, ['socio_id' => $socio->id, 'anno' => $anno, 'dichiarata_at' => now()]);
        $dichiara($this->principale, 2026);
        $stessoAnno = $dichiara($this->doppia, 2026);
        $primaVolta = $dichiara($this->doppia, 2025);
        $conflitto = $this->crea(ConflittoRiunione::class, ['riunione_id' => $this->riunione()->id, 'punto_indice' => 1, 'socio_id' => $this->doppia->id]);

        $esito = $this->unisci();

        $this->assertDelPrincipale($primaVolta);
        $this->assertDelPrincipale($conflitto);
        $this->assertSame($this->doppia->id, $stessoAnno->fresh()->socio_id);
        $this->assertStringContainsString('1 anni con una dichiarazione', $this->avvisi($esito));
    }

    public function test_tutele_e_prenotazioni_del_minorenne(): void
    {
        [$madre, $padre] = Account::factory()->count(2)->create(['associazione_id' => $this->associazione->id])->all();
        $tutela = fn (Socio $socio, Account $account, bool $revocata = false): Tutela => $this->crea(Tutela::class, ['socio_id' => $socio->id, 'account_id' => $account->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now(), 'revocata_at' => $revocata ? now() : null]);
        $tutela($this->principale, $madre);
        $stessa = $tutela($this->doppia, $madre);
        $finita = $tutela($this->doppia, $madre, revocata: true);
        $altra = $tutela($this->doppia, $padre);
        $prenotazione = Prenotazione::factory()->create(['associazione_id' => $this->associazione->id, 'account_id' => $madre->id, 'evento_id' => Evento::factory()->create(['associazione_id' => $this->associazione->id])->id]);
        $prenotazione->forceFill(['socio_tutelato_id' => $this->doppia->id])->saveQuietly();

        $this->unisci();

        $this->assertDelPrincipale($altra);
        $this->assertDelPrincipale($finita);
        $this->assertSame($this->doppia->id, $stessa->fresh()->socio_id);
        $this->assertDelPrincipale($prenotazione, 'socio_tutelato_id');
    }

    public function test_unire_non_ridona_la_tutela_a_chi_l_ha_persa(): void
    {
        [$revocato, $scaduto, $ancoraAttivo] = Account::factory()->count(3)->create(['associazione_id' => $this->associazione->id, 'attivo' => true, 'email_verified_at' => now()])->all();
        foreach ([$this->principale, $this->doppia] as $socio) {
            $socio->update(['data_nascita' => OraItaliana::giorno()->subYears(10)->toDateString()]);
        }
        $tutela = fn (Socio $socio, Account $account, array $dati = []): Tutela => $this->crea(Tutela::class, $dati + ['socio_id' => $socio->id, 'account_id' => $account->id, 'valida_dal' => '2025-01-01', 'verificata_at' => now()]);
        $tutela($this->principale, $revocato, ['revocata_at' => now()->subMonth()]);
        $tutela($this->principale, $scaduto, ['valida_al' => OraItaliana::giorno()->subMonth()->toDateString()]);
        $tutela($this->principale, $ancoraAttivo);
        $ferme = [$tutela($this->doppia, $revocato), $tutela($this->doppia, $scaduto)];
        $storica = $tutela($this->doppia, $ancoraAttivo, ['revocata_at' => now()->subMonth()]);

        $esito = $this->unisci();

        foreach ($ferme as $riga) {
            $this->assertSame($this->doppia->id, $riga->fresh()->socio_id);
        }
        $this->assertDelPrincipale($storica);
        $vale = fn (Account $account, Socio $socio): bool => Tutela::valePer($this->associazione->id, $account->id, $socio->id);
        $this->assertSame([false, false, true], [$vale($revocato, $this->principale), $vale($scaduto, $this->principale), $vale($ancoraAttivo, $this->principale)]);
        $this->assertFalse($vale($revocato, $this->doppia));
        $this->assertStringContainsString('3 tutori risultavano attivi su una scheda e non più sull\'altra', $this->avvisi($esito));
    }

    public function test_il_nucleo_e_il_capofamiglia_seguono(): void
    {
        $nucleo = Nucleo::factory()->create(['associazione_id' => $this->associazione->id, 'capofamiglia_id' => $this->doppia->id]);
        $this->doppia->forceFill(['nucleo_id' => $nucleo->id])->save();

        $esito = $this->unisci();

        $this->assertSame($nucleo->id, $this->principale->fresh()->nucleo_id);
        $this->assertDelPrincipale($nucleo, 'capofamiglia_id');
        $this->assertSame([], $esito['avvisi']);
    }

    public function test_con_due_nuclei_diversi_si_avvisa(): void
    {
        $nuclei = Nucleo::factory()->count(2)->create(['associazione_id' => $this->associazione->id]);
        $this->principale->forceFill(['nucleo_id' => $nuclei[0]->id])->save();
        $nuclei[1]->update(['nome' => 'Casa Neri', 'capofamiglia_id' => $this->doppia->id]);
        $this->doppia->forceFill(['nucleo_id' => $nuclei[1]->id])->save();

        $esito = $this->unisci();

        $this->assertSame($nuclei[0]->id, $this->principale->fresh()->nucleo_id);
        $this->assertStringContainsString('capofamiglia del nucleo «Casa Neri»', $this->avvisi($esito));
    }

    public function test_la_foto_passa_solo_se_manca(): void
    {
        Storage::fake('media_private');
        $foto = fn (Socio $socio) => $socio->addMedia(UploadedFile::fake()->image('foto.jpg'))->toMediaCollection(Socio::COLLEZIONE_FOTO);
        $sua = $foto($this->doppia);

        $this->unisci();

        $this->assertSame($sua->id, $this->principale->fresh()->getFirstMedia(Socio::COLLEZIONE_FOTO)?->id);
        $this->assertNotNull($this->principale->fresh()->fotoPercorso());

        $terza = $this->socio();
        $altra = $foto($terza);
        $rubrica = [$this->crea(RubricaScheda::class, ['socio_id' => $this->principale->id, 'attiva' => true]), $this->crea(RubricaScheda::class, ['socio_id' => $terza->id, 'attiva' => true])];
        $esito = app(MergeSociService::class)->merge($this->principale->fresh(), $terza);
        $this->assertSame([$this->principale->id, $terza->id], [$rubrica[0]->fresh()->socio_id, $rubrica[1]->fresh()->socio_id]);
        $this->assertStringContainsString('restano sulla scheda nel cestino: la scheda della rubrica, la foto.', $this->avvisi($esito));
        $this->assertSame([$sua->id], $this->principale->fresh()->getMedia(Socio::COLLEZIONE_FOTO)->modelKeys());
        $this->assertSame($terza->id, $altra->fresh()->model_id);
    }

    public function test_i_sondaggi_contano_un_voto_per_persona(): void
    {
        [$solo, $entrambe] = Sondaggio::factory()->count(2)->create(['associazione_id' => $this->associazione->id])->all();
        $risposta = fn (Sondaggio $sondaggio, Socio $socio): RispostaSondaggio => $this->crea(RispostaSondaggio::class, ['sondaggio_id' => $sondaggio->id, 'votante_type' => $socio->getMorphClass(), 'votante_id' => $socio->id, 'opzione' => 0]);
        $passa = $risposta($solo, $this->doppia);
        $risposta($entrambe, $this->principale);
        $seconda = $risposta($entrambe, $this->doppia);

        $esito = $this->unisci();

        $this->assertStringContainsString('le risposte a 1 sondaggi', $this->avvisi($esito));
        $this->assertDelPrincipale($passa, 'votante_id');
        $this->assertSame($this->doppia->id, $seconda->fresh()->votante_id);
    }

    public function test_la_cessazione_passa_solo_a_chi_non_e_piu_socio(): void
    {
        $cessazione = Cessazione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->doppia->id]);

        $esito = $this->unisci();

        $this->assertSame($this->doppia->id, $cessazione->fresh()->socio_id);
        $this->assertStringContainsString('La cessazione registrata sul duplicato resta', $this->avvisi($esito));

        $uscita = $this->socio(['stato' => Socio::STATO_RADIATO]);
        $uscita->forceFill(['cessazione_da_registrare' => true])->saveQuietly();
        $altra = $this->socio(['stato' => Socio::STATO_RADIATO]);
        $sua = Cessazione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $altra->id]);
        app(MergeSociService::class)->merge($uscita, $altra);
        $this->assertSame($uscita->id, $sua->fresh()->socio_id);
        $this->assertFalse($uscita->fresh()->cessazione_da_registrare, 'la stessa uscita si registrerebbe due volte');
    }

    public function test_un_uscita_piu_vecchia_non_chiude_quella_da_registrare(): void
    {
        $uscita = $this->socio(['stato' => Socio::STATO_RADIATO]);
        $uscita->forceFill(['cessazione_da_registrare' => true])->saveQuietly();
        $vecchia = $this->socio(['stato' => Socio::STATO_RADIATO]);
        $cessazione = fn (Socio $socio, string $data): Cessazione => Cessazione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'data' => $data]);
        $cessazione($uscita, '2024-05-01');
        $passa = $cessazione($vecchia, '2022-05-01');

        app(MergeSociService::class)->merge($uscita, $vecchia);

        $this->assertSame($uscita->id, $passa->fresh()->socio_id);
        $this->assertTrue($uscita->fresh()->cessazione_da_registrare);
    }

    public function test_una_domanda_in_attesa_non_passa_a_chi_e_gia_socio(): void
    {
        $invitata = RichiestaIscrizione::factory()->create(['associazione_id' => $this->associazione->id, 'referral_codice' => $this->doppia->codice_referral]);
        $domanda = RichiestaIscrizione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->doppia->id]);
        $account = Account::query()->withoutGlobalScopes()->findOrFail($domanda->account_id);
        $account->forceFill(['richiesta_socio_at' => now()])->save();
        Notification::fake();

        $esito = $this->unisci();

        // Si chiude da sola: rifiutarla eliminerebbe la scheda e scriverebbe a chi è già socio
        $domanda->refresh();
        $this->assertSame([RichiestaIscrizione::STATO_RIFIUTATA, RichiestaIscrizione::MOTIVO_UNITA, null], [$domanda->stato, $domanda->motivo_rifiuto, $domanda->socio_id]);
        $this->assertNull($account->fresh()->richiesta_socio_at);
        $this->assertSoftDeleted($this->doppia);
        Notification::assertNothingSent();
        $this->assertStringContainsString('in attesa del duplicato è stata chiusa', $this->avvisi($esito));
        $this->assertStringContainsString("({$account->email}) non è collegato a nessun socio", $this->avvisi($esito));
        $this->assertSame($this->principale->codice_referral, $invitata->fresh()->referral_codice);

        [$prima, $seconda] = [$this->socio(['stato' => Socio::STATO_IN_ATTESA]), $this->socio(['stato' => Socio::STATO_IN_ATTESA])];
        $altra = RichiestaIscrizione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $seconda->id]);
        app(MergeSociService::class)->merge($prima, $seconda);
        $this->assertSame($prima->id, $altra->fresh()->socio_id);
        $this->assertTrue($altra->fresh()->isInAttesa());
    }

    public function test_chi_aveva_inviato_la_domanda_non_legge_di_essere_stato_rifiutato(): void
    {
        $this->associazione->update(['frontend_pubblico_attivo' => true, 'iscrizioni_socio_aperte' => true]);
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'attivo' => true, 'email_verified_at' => now()]);
        $domanda = RichiestaIscrizione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->doppia->id, 'account_id' => $account->id]);
        $this->unisci();

        $pagine = ['pubblico.account.dashboard', 'pubblico.account.diventa-socio', 'pubblico.iscriviti'];
        foreach ($pagine as $pagina) {
            $this->actingAs($account->fresh(), 'account')->get(route($pagina, $this->associazione->slug))->assertOk()
                ->assertSee('chiedile di collegarla a questo account')
                ->assertDontSee('rifiutata')->assertDontSee('Invia una nuova richiesta');
        }

        // Un rifiuto vero si legge come prima
        $domanda->fresh()->update(['motivo_rifiuto' => 'Dati incompleti']);
        foreach ($pagine as $pagina) {
            $this->get(route($pagina, $this->associazione->slug))->assertSee('rifiutata')->assertSee('Dati incompleti')->assertDontSee('chiedile di collegarla');
        }
    }

    public function test_una_domanda_di_carta_chiusa_dall_unione_non_ha_un_esito_da_comunicare(): void
    {
        $domanda = RichiestaIscrizione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->doppia->id, 'account_id' => null, 'presentata_il' => OraItaliana::giorno()->subWeek()->toDateString(), 'dati_form' => ['nome' => 'Anna']]);
        $this->assertTrue($domanda->esitoDaComunicare());

        $esito = $this->unisci();

        $domanda->refresh();
        $this->assertSame([true, false], [$domanda->isUnita(), $domanda->esitoDaComunicare()]);
        $this->assertStringNotContainsString('non è collegato a nessun socio', $this->avvisi($esito));
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($admin)->get(route('richieste-iscrizione.index'))->assertOk()
            ->assertSee('Unione di due schede')->assertDontSee('Cancellazione dell\'account', false)->assertDontSee('va comunicato a mano');

        $domanda->update(['motivo_rifiuto' => 'Dati incompleti']);
        $this->assertSame([false, true], [$domanda->isUnita(), $domanda->esitoDaComunicare()]);
        // In attesa non è chiusa, qualunque cosa dica il motivo
        $domanda->forceFill(['stato' => RichiestaIscrizione::STATO_IN_ATTESA, 'motivo_rifiuto' => RichiestaIscrizione::MOTIVO_UNITA]);
        $this->assertFalse($domanda->isUnita());
    }

    public function test_unire_al_contrario_dopo_un_ripristino_ritrova_l_email(): void
    {
        $uscito = $this->socio(['stato' => Socio::STATO_RADIATO, 'email' => '']);
        $rientra = $this->socio(['stato' => Socio::STATO_IN_ATTESA, 'email' => 'anna.neri@example.com']);
        RichiestaIscrizione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $rientra->id]);
        app(MergeSociService::class)->merge($uscito, $rientra);
        $this->assertSame('anna.neri@example.com', $uscito->fresh()->email);
        $rientra->restore();
        $this->assertStringStartsWith('merged-', (string) $rientra->fresh()->email);

        app(MergeSociService::class)->merge($rientra->fresh(), $uscito->fresh());
        $this->assertSame('anna.neri@example.com', $rientra->fresh()->email);

        // Il segnaposto non passa mai a chi non ha un'email
        $senza = $this->socio(['email' => '']);
        $uscito->restore();
        app(MergeSociService::class)->merge($senza, $uscito->fresh());
        $this->assertSame('', (string) $senza->fresh()->email);
    }

    public function test_la_domanda_di_chi_vuole_rientrare_non_si_chiude(): void
    {
        foreach ([Socio::STATO_RADIATO, Socio::STATO_NON_AMMESSO] as $stato) {
            $uscito = $this->socio(['stato' => $stato]);
            $rientra = $this->socio(['stato' => Socio::STATO_IN_ATTESA]);
            $domanda = RichiestaIscrizione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $rientra->id]);

            $esito = app(MergeSociService::class)->merge($uscito, $rientra);

            $this->assertTrue($domanda->fresh()->isInAttesa(), $stato);
            $this->assertSame($rientra->id, $domanda->fresh()->socio_id);
            $this->assertStringContainsString('Non rifiutarla', $this->avvisi($esito));
        }
    }

    public function test_la_delibera_di_ammissione_passa_solo_se_manca(): void
    {
        $approvata = fn (Socio $socio, string $numero): RichiestaIscrizione => RichiestaIscrizione::factory()->approvata()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'delibera_numero' => $numero, 'delibera_data' => '2025-03-01']);
        $sua = $approvata($this->doppia, '12/2025');

        $esito = $this->unisci();

        $this->assertDelPrincipale($sua);
        $this->assertStringContainsString('La delibera di ammissione (12/2025) era solo sul duplicato', $this->avvisi($esito));

        $terza = $this->socio();
        $altra = $approvata($terza, '30/2025');
        $esito = app(MergeSociService::class)->merge($this->principale->fresh(), $terza);
        $this->assertSame($terza->id, $altra->fresh()->socio_id);
        $this->assertStringContainsString('La delibera di ammissione del duplicato (30/2025) resta', $this->avvisi($esito));

        // Chi è ancora in attesa non risulta già ammesso
        [$inAttesa, $ammessa] = [$this->socio(['stato' => Socio::STATO_IN_ATTESA]), $this->socio()];
        $resta = $approvata($ammessa, '31/2025');
        app(MergeSociService::class)->merge($inAttesa, $ammessa);
        $this->assertSame($ammessa->id, $resta->fresh()->socio_id);
    }

    public function test_chi_aveva_rifiutato_le_email_con_una_scheda_non_le_riceve(): void
    {
        $this->doppia->forceFill(['email_opt_out' => true])->save();
        $esito = $this->unisci();
        $this->assertTrue($this->principale->fresh()->email_opt_out);
        $this->assertStringContainsString('aveva rifiutato le email', $this->avvisi($esito));

        // Il rifiuto già dato sul principale resta, e non c'è niente da segnalare
        $esito = app(MergeSociService::class)->merge($this->principale->fresh(), $this->socio());
        $this->assertTrue($this->principale->fresh()->email_opt_out);
        $this->assertSame([], $esito['avvisi']);
    }

    public function test_con_due_schede_del_minore_si_avvisa(): void
    {
        $scheda = fn (Socio $socio, string $allergie): SchedaMinore => $this->crea(SchedaMinore::class, ['socio_id' => $socio->id, 'dati' => ['allergie' => $allergie], 'aggiornata_il' => now(), 'compilata_da' => 'Segreteria']);
        $sua = $scheda($this->doppia, 'Arachidi');
        $this->assertStringNotContainsString('scheda del minore', $this->avvisi($this->unisci()));
        $this->assertDelPrincipale($sua);

        $terza = $this->socio();
        $altra = $scheda($terza, 'Latte');
        $esito = app(MergeSociService::class)->merge($this->principale->fresh(), $terza);
        $this->assertSame($terza->id, $altra->fresh()->socio_id);
        $this->assertStringContainsString('Entrambi avevano la scheda del minore', $this->avvisi($esito));
        $this->assertStringNotContainsString('Latte', $this->avvisi($esito));
    }

    public function test_chi_aveva_confermato_un_evento_solo_con_la_scheda_doppia_risulta_confermato(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $risposta = fn (Socio $socio, string $stato): EventoPartecipante => $this->crea(EventoPartecipante::class, ['evento_id' => $evento->id, 'socio_id' => $socio->id, 'stato_partecipazione' => $stato]);
        $sua = $risposta($this->principale, EventoPartecipante::STATO_FORSE);
        $risposta($this->doppia, EventoPartecipante::STATO_CONFERMATO);

        $this->unisci();

        $this->assertSame(EventoPartecipante::STATO_CONFERMATO, $sua->fresh()->stato_partecipazione);
    }

    public function test_svuotare_il_cestino_dopo_l_unione_non_porta_via_niente(): void
    {
        $assegnazione = $this->assegnazione(Turno::factory()->create(['associazione_id' => $this->associazione->id]), $this->doppia, ['ore_effettive' => 3]);
        $carica = Carica::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->doppia->id]);
        $presenza = $this->partecipante($this->riunione(svolta: true), $this->doppia, RiunionePartecipante::STATO_CONFERMATO);
        $nota = NotaSocio::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->doppia->id]);

        $this->unisci();
        Socio::query()->withoutGlobalScopes()->findOrFail($this->doppia->id)->forceDelete();

        foreach ([$assegnazione, $carica, $presenza, $nota] as $riga) {
            $this->assertDelPrincipale($riga);
        }
    }

    /** Chi ha unito con una versione vecchia ritrova turni e cariche ripristinando la scheda e unendo di nuovo. */
    public function test_ripristinare_dal_cestino_e_unire_di_nuovo_recupera_il_resto(): void
    {
        $this->unisci();
        $carica = Carica::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->doppia->id]);
        $this->doppia = Socio::query()->withoutGlobalScopes()->findOrFail($this->doppia->id);
        $this->doppia->restore();
        $this->principale->refresh();

        $this->assertSame(1, $this->unisci()['cariche']);

        $this->assertDelPrincipale($carica);
        $this->assertSoftDeleted($this->doppia);
    }

    public function test_gli_altri_soci_non_cambiano_e_la_pagina_dice_che_cosa_e_passato(): void
    {
        $altro = $this->socio();
        $sua = Carica::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $altro->id]);
        Carica::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->doppia->id, 'ruolo' => 'Tesoriere']);
        Carica::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->principale->id, 'ruolo' => 'Tesoriere']);
        $this->assegnazione(Turno::factory()->create(['associazione_id' => $this->associazione->id]), $this->doppia);
        $this->partecipante($this->riunione(), $this->doppia, RiunionePartecipante::STATO_INVITATO);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($admin)->followingRedirects()
            ->post('/soci-duplicati/unisci', ['principale_id' => $this->principale->id, 'duplicato_id' => $this->doppia->id])
            ->assertOk()->assertSee('1 turni, 1 cariche, 1 riunioni')->assertSee('stessa carica attiva (Tesoriere)');

        $this->assertSame($altro->id, $sua->fresh()->socio_id);
        $storico = StoricoAttivitaSocio::allTenants()->where('socio_id', $this->principale->id)->where('tipo_attivita', 'Unione duplicati')->sole();
        $this->assertSame([1, 1, 1], [$storico->dettagli_json['turni'], $storico->dettagli_json['cariche'], $storico->dettagli_json['riunioni']]);
    }
}
