<?php

namespace Tests\Feature\Operativita;

use App\Http\Controllers\Rinnovi\StampaMassivaTessereController;
use App\Jobs\RenderBloccoTessere;
use App\Models\AffiliazioneSportiva;
use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\AttestatoPartecipazione;
use App\Models\CandidatoSeduta;
use App\Models\Carica;
use App\Models\CompensoIstruttore;
use App\Models\Convocato;
use App\Models\Convocazione;
use App\Models\Corso;
use App\Models\DichiarazioneInteressi;
use App\Models\DistintaBonifici;
use App\Models\DistintaSepa;
use App\Models\DocumentoSocio;
use App\Models\Donazione;
use App\Models\Elezione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\FirmaDocumento;
use App\Models\Importazione;
use App\Models\ImportazioneErrore;
use App\Models\Lettera;
use App\Models\MandatoSepa;
use App\Models\ModelloEsportazione;
use App\Models\ModuloOnline;
use App\Models\Movimento;
use App\Models\PraticaRegistro;
use App\Models\Prenotazione;
use App\Models\PromemoriaInviato;
use App\Models\Proposta;
use App\Models\Quota;
use App\Models\RegistrazioneProtocollo;
use App\Models\RichiestaFirma;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaRegistrazione;
use App\Models\RimborsoSpese;
use App\Models\RispostaModulo;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\SedutaAmmissione;
use App\Models\Socio;
use App\Models\Squadra;
use App\Models\SquadraMembro;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Models\VersioneTesto;
use App\Models\VolontarioRegistro;
use App\Services\Attestati\AttestatiPartecipazione;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Lettere\LettereService;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Settings\MorositaSettings;
use App\Support\Media\CaricaAllegato;
use Closure;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\Feature\Email\EmailTestCase;

/** Ogni esportazione, ogni invio e ogni cambio di cariche lascia una riga nel registro (#215); le altre prove sono in AttivitaOperatoriTest. */
class AttivitaRegistrateTest extends EmailTestCase
{
    use DatiIstruttori;
    use ModalitaAsd;

    private const PASSWORD = 'Lanterna-Velluto-Fiume-42';

    private const IBAN = 'IT60X0542811101000000123456';

    private string $cartella;

    /** Un'email è di un solo socio. */
    private int $indirizzi = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // I PDF a blocchi e i file Excel passano da storage_path()
        $this->cartella = sys_get_temp_dir().'/attivita_registrate_'.Str::uuid();
        File::ensureDirectoryExists($this->cartella);
        $this->app->useStoragePath($this->cartella);
        config(['excel.temporary_files.local_path' => $this->cartella.'/excel', 'installer.lock_file' => $this->cartella.'/installed.lock']);
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('media_private');
        Notification::fake();
        Mail::fake();
        $this->travelTo('2026-12-10 10:00:00');
        $this->associazione->update(['costo_tessera' => 20]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cartella);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $extra */
    private function socio(array $extra = []): Socio
    {
        return Socio::factory()->create($extra + ['associazione_id' => $this->associazione->id, 'nome' => 'Mario', 'cognome' => 'Bassi', 'data_nascita' => '1980-01-01', 'email' => Str::lower($extra['cognome'] ?? 'Bassi').++$this->indirizzi.'@example.com',
            'indirizzo' => 'Via Roma 1', 'cap' => '35100', 'citta' => 'Padova', 'provincia' => 'PD', 'stato' => Socio::STATO_ATTIVO]);
    }

    /** @param  array<string, mixed>  $extra */
    private function evento(array $extra = []): Evento
    {
        return Evento::factory()->pubblicato()->create($extra + ['associazione_id' => $this->associazione->id, 'titolo' => 'Cena sociale', 'data_evento' => '2026-12-20 18:00:00']);
    }

    private function partecipa(Evento $evento, Socio $socio): void
    {
        EventoPartecipante::query()->create(['associazione_id' => $evento->associazione_id, 'evento_id' => $evento->id, 'socio_id' => $socio->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO]);
    }

    private function attestato(Evento|Corso $attivita): void
    {
        AttestatoPartecipazione::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio()->id, 'titolo' => 'Ceramica', 'data_dal' => '2026-12-01', 'data_al' => '2026-12-01',
            $attivita instanceof Corso ? 'corso_id' : 'evento_id' => $attivita->id]);
    }

    /** Una tessera del 2026 in più di quelle che si stampano subito. */
    private function tessereOltreIlMassimo(): int
    {
        $quante = StampaMassivaTessereController::MAX_TESSERE + 1;
        $tessera = Tessera::factory()->raw(['associazione_id' => $this->associazione->id, 'socio_id' => null]);
        foreach (array_chunk($this->sociInBlocco($quante), 100) as $blocco) {
            DB::table('tessere')->insert(array_map(fn (string $id): array => ['id' => (string) Str::uuid(), 'socio_id' => $id, 'numero_tessera' => 'N'.$id] + $tessera, $blocco));
        }

        return $quante;
    }

    /** @return list<string> id di soci inseriti senza passare dal modello, che per centinaia è lento */
    private function sociInBlocco(int $quanti): array
    {
        $ids = array_map(fn (): string => (string) Str::uuid(), range(1, $quanti));
        $socio = ['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Neri', 'stato' => Socio::STATO_ATTIVO, 'data_iscrizione' => '2026-01-10'];
        foreach (array_chunk($ids, 100) as $blocco) {
            DB::table('soci')->insert(array_map(fn (string $id): array => ['id' => $id, 'numero_socio' => substr($id, 0, 18)] + $socio, $blocco));
        }

        return $ids;
    }

    private function lettera(): Lettera
    {
        return app(LettereService::class)->crea($this->associazione, 'Avviso', 'Gentile {NOME}', collect([$this->socio()]), false, $this->admin->id);
    }

    private function versione(): VersioneTesto
    {
        return VersioneTesto::query()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'regolamento', 'numero' => 1, 'titolo' => 'Regolamento', 'testo' => '<p>Regole</p>',
            'valida_dal' => '2026-12-01', 'pubblicata_at' => '2026-12-01 10:00:00', 'chiedi_presa_visione' => true]);
    }

    /** @param  array<string, mixed>  $extra */
    private function quota(Socio $socio, array $extra = []): Quota
    {
        return Quota::factory()->create($extra + ['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2026, 'importo' => 30, 'data_scadenza' => '2026-01-31']);
    }

    /** Un tesseramento sportivo del socio di prova e uno di un'altra persona, con un altro ente. */
    private function tesseramenti(): AffiliazioneSportiva
    {
        $this->attivaAsd($this->associazione);
        [$ente, $altro] = array_map(fn (string $nome) => AffiliazioneSportiva::query()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'eps', 'nome' => $nome, 'attiva' => true]), ['UISP', 'CSI']);
        foreach ([[$this->socio(), $ente], [$this->socio(['cognome' => 'Verdi']), $altro]] as [$socio, $di]) {
            TesseramentoSportivo::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'affiliazione_id' => $di->id, 'ente_nome' => $di->nome, 'numero_tessera' => 'T-1'.$di->nome,
                'qualifica_sportiva' => 'atleta', 'stagione' => 2026]);
        }

        return $ente;
    }

    private function volontari(): void
    {
        foreach ([1 => null, 2 => '2026-06-30'] as $numero => $cessato) {
            VolontarioRegistro::query()->create(['associazione_id' => $this->associazione->id, 'numero' => $numero, 'nome' => 'Mario', 'cognome' => 'Bassi', 'residenza' => 'Via Roma 1', 'iniziato_il' => '2026-01-10', 'cessato_il' => $cessato]);
        }
    }

    private function tessera(Socio $socio): Tessera
    {
        return Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno_validita' => 2026]);
    }

    /** Squadra con due atleti, uno senza email. */
    private function squadra(): Squadra
    {
        $this->attivaAsd($this->associazione);
        $squadra = Squadra::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Under 14']);
        foreach ([$this->socio(), $this->socio(['email' => null])] as $atleta) {
            SquadraMembro::query()->create(['associazione_id' => $this->associazione->id, 'squadra_id' => $squadra->id, 'socio_id' => $atleta->id, 'ruolo' => SquadraMembro::ATLETA]);
        }

        return $squadra;
    }

    private function gara(): Convocazione
    {
        $squadra = $this->squadra();
        $gara = Convocazione::query()->create(['associazione_id' => $this->associazione->id, 'squadra_id' => $squadra->id, 'titolo' => 'Contro il Borgo', 'inizio' => '2026-12-20 15:00:00', 'rispondi_entro' => '2026-12-18', 'creata_da' => 'Segreteria']);
        foreach ($squadra->membri()->pluck('socio_id') as $atleta) {
            Convocato::query()->create(['associazione_id' => $this->associazione->id, 'convocazione_id' => $gara->id, 'socio_id' => $atleta, 'stato' => Convocato::PRESENTE]);
        }

        return $gara;
    }

    /** @return array<string, mixed> */
    private function datiGara(string $inizio): array
    {
        return ['titolo' => 'Contro il Borgo', 'inizio' => $inizio, 'rispondi_entro' => '2026-12-18'];
    }

    /** @return array<string, mixed> una quota con il mandato, pronta per la distinta */
    private function addebito(): array
    {
        $this->associazione->sepa()->aggiorna(['creditore' => 'DE98ZZZ09999999999']);
        $this->associazione->fatturazione()->aggiorna(['iban' => self::IBAN]);
        $socio = $this->socio();
        MandatoSepa::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'intestatario' => 'X', 'iban' => self::IBAN, 'riferimento' => 'M1', 'firmato_il' => '2026-12-01']);

        return ['addebito_il' => '2026-12-28', 'quote' => [$this->quota($socio)->id]];
    }

    private function movimento(): Movimento
    {
        return Movimento::query()->create(['associazione_id' => $this->associazione->id, 'tipo' => Movimento::TIPO_USCITA, 'importo' => 12, 'data' => '2026-03-01', 'descrizione' => 'Carta', 'metodo' => 'contanti']);
    }

    /** Prossima richiesta di un'altra persona. */
    private function come(Utente $chi): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($chi)->withSession(['associazione_id' => $chi->associazione_id]);
    }

    /** @return array<string, mixed>|null la riga come la vede questa persona nella pagina del registro */
    private function nelRegistro(Utente $chi, Activity $riga): ?array
    {
        return $this->come($chi)->get(route('registro-modifiche.index', ['azione' => $riga->event]))->assertOk()->viewData('righe')[$riga->id] ?? null;
    }

    private function sola(string $evento): Activity
    {
        return Activity::query()->where('event', $evento)->sole();
    }

    private function controlla(Activity $riga, string $tipo, Utente $autore): void
    {
        $this->assertSame([$tipo, $autore->id, $this->associazione->id], [$riga->subject_type, $riga->causer_id, $riga->getAttribute('associazione_id')]);
        foreach (['Bassi', 'example.com', 'Testo riservato'] as $dato) {
            $this->assertStringNotContainsString($dato, $riga->toJson());
        }
        $this->assertSame($autore->nome_completo, $this->nelRegistro($autore, $riga)['operatore'] ?? null);
        $this->assertNull($this->nelRegistro($this->creaAdminPer(Associazione::factory()->create()), $riga));
    }

    // ---- Esportazioni ----

    /** @return array<string, array{0: string, 1: class-string, 2: int|null, 3: list<string>, 4: Closure(self): string}> testo, tipo, righe, filtri, indirizzo */
    public static function esportazioni(): array
    {
        return [
            'rimborsi sportivi' => ['Rimborsi sportivi 2026, trimestre 4', RimborsoSpese::class, 1, [], static function (self $t): string {
                $t->attivaAsd($t->associazione);
                foreach (['2026-11-14', '2026-08-14'] as $data) {
                    RimborsoSpese::query()->create(['associazione_id' => $t->associazione->id, 'socio_id' => $t->socio()->id, 'descrizione' => 'Torneo', 'voci' => [], 'totale' => 90, 'stato' => RimborsoSpese::STATO_APPROVATO,
                        'tipo' => RimborsoSpese::TIPO_FORFETTARIO, 'manifestazione' => 'Torneo', 'data_manifestazione' => $data]);
                }

                return route('rimborsi-sportivi.export', ['anno' => 2026, 'trimestre' => 4]);
            }],
            'donazioni per il 730' => ['File delle donazioni per il 730 precompilato', Donazione::class, null, ['anno'], static function (self $t): string {
                $t->associazione->update(['codice_fiscale' => '01234567890', 'citta' => 'Roma', 'provincia' => 'RM', 'email' => 'ente@faro.it']);

                return route('donazioni.tracciato-file', ['anno' => 2026, 'invio' => '0']);
            }],
            'firme' => ['Elenco delle firme', RichiestaFirma::class, 1, [], static function (self $t): string {
                $richiesta = RichiestaFirma::query()->create(['associazione_id' => $t->associazione->id, 'titolo' => 'Privacy', 'impronta' => str_repeat('0', 64), 'scade_il' => '2026-12-31']);
                foreach ([now(), null] as $firmato) {
                    FirmaDocumento::query()->create(['associazione_id' => $t->associazione->id, 'richiesta_id' => $richiesta->id, 'socio_id' => $t->socio()->id, 'firmatario' => 'Mario Bassi', 'canale' => 'email', 'firmato_il' => $firmato]);
                }

                return route('firme.pdf', $richiesta);
            }],
            'prenotazioni' => ['Elenco delle prenotazioni', Evento::class, 1, ['stato'], static function (self $t): string {
                $evento = $t->evento();
                Prenotazione::factory()->create(['evento_id' => $evento->id]);
                Prenotazione::factory()->annullata()->create(['evento_id' => $evento->id]);

                return route('eventi.prenotazioni.export', [$evento, 'stato' => Prenotazione::STATO_CONFERMATA]);
            }],
            'risposte di un modulo' => ['Risposte del modulo', ModuloOnline::class, 1, [], static function (self $t): string {
                $modulo = ModuloOnline::query()->create(['associazione_id' => $t->associazione->id, 'titolo' => 'Gita', 'accesso' => 'pubblico', 'pubblicato' => true, 'informativa' => 'Per la gita.', 'giorni_conservazione' => 30,
                    'campi' => [['id' => 'c0000000a', 'tipo' => 'text', 'etichetta' => 'Nome', 'opzioni' => [], 'obbligatorio' => true, 'aiuto' => null]]]);
                RispostaModulo::query()->create(['associazione_id' => $t->associazione->id, 'modulo_id' => $modulo->id, 'dati' => ['c0000000a' => ['etichetta' => 'Nome', 'tipo' => 'text', 'valore' => 'Bassi']], 'informativa' => 'Per la gita.', 'elimina_il' => '2027-01-10']);

                return route('moduli-online.export', $modulo);
            }],
            'prese visione' => ['Elenco delle prese visione', VersioneTesto::class, null, [], static fn (self $t): string => route('privacy-registri.testi.esporta', $t->versione())],
            'protocollo' => ['Registro di protocollo 2026', RegistrazioneProtocollo::class, 2, [], static function (self $t): string {
                foreach ([[2026, 1], [2026, 2], [2025, 1]] as [$anno, $numero]) {
                    RegistrazioneProtocollo::query()->create(['associazione_id' => $t->associazione->id, 'anno' => $anno, 'numero' => $numero, 'verso' => 'entrata', 'mezzo' => 'pec', 'data' => "{$anno}-05-02", 'corrispondente' => 'Mario Bassi', 'oggetto' => 'Richiesta']);
                }

                return route('protocollo.pdf', ['anno' => 2026]);
            }],
            'registro dei volontari' => ['Registro dei volontari (PDF)', VolontarioRegistro::class, 2, [], static function (self $t): string {
                $t->volontari();

                return route('registro-volontari.pdf');
            }],
            'volontari attivi' => ['Volontari attivi per l\'assicurazione', VolontarioRegistro::class, 1, [], static function (self $t): string {
                $t->volontari();

                return route('registro-volontari.export');
            }],
            'storico del tesseramento' => ['Storico del tesseramento', Socio::class, null, [], static fn (self $t): string => route('soci.storico-tesseramento.export', $t->socio())],
            'estratto conto' => ['Estratto conto', Socio::class, null, [], static fn (self $t): string => route('soci.estratto-conto.export', $t->socio())],
            'stampa di tessere scelte' => ['Stampa delle tessere', Tessera::class, 1, ['tessere scelte'], static function (self $t): string {
                $t->tessera($t->socio());

                return route('tessere.stampa-massiva', ['ids' => [$t->tessera($t->socio())->id]]);
            }],
            'stampa di tessere cercate' => ['Stampa delle tessere', Tessera::class, 1, ['ricerca', 'stato'], static function (self $t): string {
                $t->tessera($t->socio());
                $t->tessera($t->socio(['cognome' => 'Verdi']));

                return route('tessere.stampa-massiva', ['anno' => 2026, 'search' => 'Bassi', 'stato' => Tessera::STATO_ATTIVA]);
            }],
            'certificati medici' => ['Certificati medici', DocumentoSocio::class, 1, ['stato', 'ricerca'], static function (self $t): string {
                $t->attivaAsd($t->associazione);
                $t->socio();
                $t->socio(['cognome' => 'Verdi']);

                return route('certificati-medici.export', ['stato' => 'mancante', 'cerca' => 'Bassi']);
            }],
            'compensi degli istruttori' => ['Compensi degli istruttori 2026', CompensoIstruttore::class, 1, [], static function (self $t): string {
                $t->attivaAsd($t->associazione);
                $istruttore = $t->nuovoIstruttore($t->associazione, ['cognome' => 'Bassi']);
                foreach ([2026, 2025] as $anno) {
                    CompensoIstruttore::query()->create(['associazione_id' => $t->associazione->id, 'istruttore_id' => $istruttore->id, 'periodo_dal' => "{$anno}-11-01", 'periodo_al' => "{$anno}-11-30", 'importo_totale' => 100]);
                }

                return route('compensi-istruttori.export', ['anno' => 2026]);
            }],
            'tesseramenti sportivi' => ['Tesseramenti sportivi 2026', TesseramentoSportivo::class, 1, ['ricerca', 'affiliazione'],
                static fn (self $t): string => route('tesseramenti-sportivi.export', ['stagione' => 2026, 'affiliazione' => $t->tesseramenti()->id, 'cerca' => 'Bassi'])],
            'conflitti di interesse' => ['Conflitti di interesse 2026', DichiarazioneInteressi::class, null, [], static fn (self $t): string => route('conflitti.pdf', ['anno' => 2026])],
            'lettere' => ['Lettere, parte 1', Lettera::class, 1, [], static fn (self $t): string => route('lettere.pdf', $t->lettera())],
            'etichette' => ['Etichette, parte 1', Lettera::class, null, [], static fn (self $t): string => route('lettere.etichette', [$t->lettera(), 'formato' => '3x8'])],
            'elenco di consegna' => ['Elenco di consegna, parte 1', Lettera::class, 1, [], static fn (self $t): string => route('lettere.consegna', $t->lettera())],
            'bozza della decadenza' => ['Bozza della delibera di decadenza', Quota::class, 1, [], static function (self $t): string {
                foreach (['2026-12-01', '2026-12-31'] as $entro) {
                    $t->quota($t->socio())->forceFill(['preavviso_decadenza_il' => '2026-11-01', 'preavviso_decadenza_entro' => $entro])->save();
                }

                return route('morosita.bozza');
            }],
            'domande della seduta' => ['Elenco delle domande della seduta', SedutaAmmissione::class, 1, [], static function (self $t): string {
                $riunione = Riunione::factory()->create(['associazione_id' => $t->associazione->id]);
                $seduta = SedutaAmmissione::query()->create(['associazione_id' => $t->associazione->id, 'riunione_id' => $riunione->id]);
                $domanda = RichiestaIscrizione::factory()->conSocio($t->socio(['stato' => Socio::STATO_IN_ATTESA]))->create(['associazione_id' => $t->associazione->id]);
                CandidatoSeduta::query()->create(['associazione_id' => $t->associazione->id, 'seduta_id' => $seduta->id, 'richiesta_id' => $domanda->id]);

                return route('riunioni.ammissioni.pdf', $riunione);
            }],
            // Sul foglio ci sono sia le prenotazioni sia i soci
            'registro modifiche' => ['Registro modifiche', Associazione::class, 1, ['tipo', 'dal'], static function (self $t): string {
                RichiestaFirma::query()->create(['associazione_id' => $t->associazione->id, 'titolo' => 'Privacy', 'impronta' => str_repeat('0', 64), 'scade_il' => '2026-12-31']);

                return route('registro-modifiche.export', ['modello' => 'Documento da firmare', 'dal' => '2026-12-01']);
            }],
            'distinta di gara' => ['Distinta di gara', Convocazione::class, 2, [], static fn (self $t): string => route('convocazioni.distinta', $t->gara())],
            'file SEPA' => ['File SEPA per la banca', DistintaSepa::class, 1, [], static function (self $t): string {
                $t->come($t->admin)->post(route('sepa.store'), $t->addebito())->assertSessionHasNoErrors();

                return route('sepa.file', DistintaSepa::query()->sole());
            }],
            'fascicolo della pratica' => ['Fascicolo della pratica', PraticaRegistro::class, 1, [], static function (self $t): string {
                return route('pratiche.fascicolo', PraticaRegistro::create(['associazione_id' => $t->associazione->id, 'tipo' => 'dati', 'evento_il' => '2026-12-15']));
            }],
            'file dei bonifici' => ['File dei bonifici per la banca', DistintaBonifici::class, 1, [], static function (self $t): string {
                $distinta = DistintaBonifici::query()->create(['associazione_id' => $t->associazione->id, 'iban' => self::IBAN, 'esecuzione_il' => '2026-12-28', 'messaggio' => 'GAPROVA', 'totale' => 12]);
                $distinta->bonifici()->create(['associazione_id' => $t->associazione->id, 'beneficiario' => 'Tipografia', 'iban' => self::IBAN, 'importo' => 12, 'causale' => 'Fattura 1']);

                return route('bonifici.file', $distinta);
            }],
            'righe scartate di un\'importazione' => ['Righe scartate di un\'importazione', Socio::class, 2, [], static function (self $t): string {
                $importazione = Importazione::query()->create(['associazione_id' => $t->associazione->id, 'utente_id' => $t->admin->id, 'tipo' => Importazione::TIPO_SOCI, 'stato' => Importazione::STATO_COMPLETATA, 'nome_file' => 'soci.csv', 'intestazioni' => ['cognome', 'email']]);
                // Una riga con due errori è una riga sola
                foreach ([[2, 'cognome'], [2, 'email'], [3, 'email']] as [$riga, $colonna]) {
                    ImportazioneErrore::query()->create(['importazione_id' => $importazione->id, 'riga' => $riga, 'colonna' => $colonna, 'motivo' => 'Manca', 'dati' => ['Bassi', 'x']]);
                }

                return route('importazioni.errori-csv', $importazione);
            }],
            'report economico' => ['Report economico', Movimento::class, 1, [], static function (self $t): string {
                $t->movimento();

                return route('report-economico.export', ['dal' => '2026-01-01', 'al' => '2026-12-31']);
            }],
            'giustificativi' => ['Giustificativi 2026', Movimento::class, null, [], static function (self $t): string {
                CaricaAllegato::su($t->movimento(), UploadedFile::fake()->createWithContent('scontrino.pdf', "%PDF-1.4\n%%EOF"));

                return route('prima-nota.giustificativi', ['anno' => 2026]);
            }],
            'foglio presenze' => ['Foglio presenze', Evento::class, 2, [], static function (self $t): string {
                $evento = $t->evento();
                $t->partecipa($evento, $t->socio());
                Prenotazione::factory()->create(['evento_id' => $evento->id]);

                return route('eventi.presenze.foglio', $evento);
            }],
            'attestati di un evento' => ['Attestati di partecipazione', Evento::class, 1, [], static function (self $t): string {
                $t->attestato($evento = $t->evento());

                return route('eventi.attestati.pdf', $evento);
            }],
            'attestati di un corso' => ['Attestati di partecipazione', Corso::class, 1, [], static function (self $t): string {
                $t->attivaAsd($t->associazione);
                $t->attestato($corso = $t->nuovoCorso($t->associazione));

                return route('corsi.attestati.pdf', $corso);
            }],
        ];
    }

    /**
     * @param  class-string  $tipo
     * @param  list<string>  $filtri
     * @param  Closure(self): string  $prepara
     */
    #[DataProvider('esportazioni')]
    public function test_ogni_esportazione_scrive_una_riga(string $testo, string $tipo, ?int $righe, array $filtri, Closure $prepara): void
    {
        $url = $prepara($this);
        $this->come($this->admin)->get($url)->assertOk();

        $riga = $this->sola('esportato');
        $this->assertSame([$testo, $righe, $filtri], [$riga->description, $riga->properties['righe'] ?? null, $riga->properties['filtri'] ?? []]);
        $this->controlla($riga, $tipo, $this->admin);
        $this->assertStringStartsWith($testo, (string) $this->nelRegistro($this->admin, $riga)['testo']);
    }

    /** @return array<string, array{0: list<string>, 1: Closure(self, string): string}> */
    public static function esportazioniConModello(): array
    {
        return [
            'soci' => [['ricerca'], static function (self $t, string $modello): string {
                $t->socio();

                return route('soci.export', ['modello' => $modello, 'search' => 'Bassi', 'tessera_stato' => 'all']);
            }],
            'tessere' => [['ricerca'], static function (self $t, string $modello): string {
                $t->tessera($t->socio());

                return route('tessere.export', ['modello' => $modello, 'anno' => 2026, 'search' => 'Bassi']);
            }],
            'tesseramenti sportivi' => [['ricerca', 'affiliazione'],
                static fn (self $t, string $modello): string => route('tesseramenti-sportivi.export', ['modello' => $modello, 'stagione' => 2026, 'affiliazione' => $t->tesseramenti()->id, 'cerca' => 'Bassi'])],
        ];
    }

    /**
     * @param  list<string>  $filtri
     * @param  Closure(self, string): string  $prepara
     */
    #[DataProvider('esportazioniConModello')]
    public function test_un_esportazione_con_modello_porta_righe_e_filtri(array $filtri, Closure $prepara): void
    {
        $modello = ModelloEsportazione::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ente', 'formato' => 'csv', 'colonne' => [['campo' => 'cognome', 'intestazione' => 'Cognome', 'valore' => null]]]);
        $this->socio(['cognome' => 'Neri']);
        $url = $prepara($this, $modello->id);
        $this->come($this->admin)->get($url)->assertOk();

        $riga = $this->sola('esportato');
        $this->assertSame([$modello->id, 1, $filtri], [$riga->subject_id, $riga->properties['righe'], $riga->properties['filtri']]);
        $this->controlla($riga, ModelloEsportazione::class, $this->admin);
    }

    public function test_senza_un_file_non_c_e_la_riga(): void
    {
        $evento = $this->evento();
        $this->come($this->admin)->get(route('eventi.attestati.pdf', $evento))->assertNotFound();
        $this->attestato($evento);
        $this->get(route('eventi.attestati.pdf', [$evento, 'gruppo' => 2]))->assertNotFound();

        // Troppe tessere per stamparle subito, e senza cron non vanno neanche in coda
        $quante = $this->tessereOltreIlMassimo();
        File::put($this->cartella.'/installed.lock', 'installata');
        Cache::forget('health:checks:schedule:latestHeartbeatAt');
        $this->get(route('tessere.stampa-massiva', ['anno' => 2026]))->assertRedirect()->assertSessionHas('warning', fn (string $m): bool => str_contains($m, "sono {$quante}") && str_contains($m, 'cron'));

        $this->assertSame(0, Activity::query()->where('event', 'esportato')->count());
    }

    public function test_la_stampa_in_coda_di_piu_di_500_tessere_lascia_una_riga_sola(): void
    {
        $quante = $this->tessereOltreIlMassimo();
        Cache::put('health:checks:schedule:latestHeartbeatAt', now()->timestamp);
        Bus::fake();

        $this->come($this->admin)->get(route('tessere.stampa-massiva', ['anno' => 2026]))->assertRedirect()->assertSessionHas('success', fn (string $m): bool => str_contains($m, "sono {$quante}") && str_contains($m, 'in coda'));

        Bus::assertDispatched(RenderBloccoTessere::class, fn (RenderBloccoTessere $primo): bool => $primo->queue === StampaMassivaInCoda::CODA);
        $riga = $this->sola('esportato');
        $this->assertSame($quante, $riga->properties['righe']);
        $this->controlla($riga, Tessera::class, $this->admin);
    }

    public function test_gli_attestati_oltre_500_lasciano_una_riga_per_ogni_file_con_i_suoi(): void
    {
        $evento = $this->evento();
        $attestato = ['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'titolo' => 'Ceramica', 'data_dal' => '2026-12-01', 'data_al' => '2026-12-01', 'created_at' => now(), 'updated_at' => now()];
        foreach (array_chunk($this->sociInBlocco(AttestatiPartecipazione::PER_SCARICO + 1), 100) as $blocco) {
            DB::table('attestati_partecipazione')->insert(array_map(fn (string $id): array => ['id' => (string) Str::uuid(), 'socio_id' => $id] + $attestato, $blocco));
        }
        // Il PDF vero di 500 pagine è lento e qui non serve: si guarda la riga
        $this->partialMock(AttestatiPartecipazione::class)->shouldReceive('scarica')->twice()->andReturn(new Response('pdf'));
        $this->come($this->admin);

        $this->get(route('eventi.attestati.pdf', $evento))->assertOk();
        $this->get(route('eventi.attestati.pdf', [$evento, 'gruppo' => 2]))->assertOk();

        $this->assertSame([AttestatiPartecipazione::PER_SCARICO, 1], Activity::query()->where('event', 'esportato')->orderBy('id')->get()->map(fn (Activity $r): int => $r->properties['righe'])->all());
    }

    public function test_il_csv_del_registro_non_contiene_la_sua_esportazione(): void
    {
        $this->come($this->admin);
        $csv = fn (): string => $this->get(route('registro-modifiche.export'))->assertOk()->streamedContent();
        $etichetta = 'Registro modifiche';

        $this->assertStringNotContainsString($etichetta, $csv());
        $this->assertSame(1, substr_count($csv(), $etichetta));
        $this->assertSame(2, Activity::query()->where('event', 'esportato')->count());
    }

    // ---- Invii ----

    /** @return array<string, array{0: string, 1: int, 2: class-string, 3: Closure(self): array{0: string, 1?: array<string, mixed>}}> oggetto, destinatari, tipo, indirizzo e dati */
    public static function invii(): array
    {
        $evento = static function (self $t): Evento {
            $evento = $t->evento();
            $t->partecipa($evento, $t->socio());
            Prenotazione::factory()->create(['evento_id' => $evento->id]);

            return $evento;
        };

        return [
            'messaggio al socio' => ['Orari di segreteria', 1, Socio::class, static fn (self $t): array => [route('soci.invia-email', $t->socio()), ['oggetto' => 'Orari di segreteria', 'corpo' => 'Testo riservato']]],
            'sollecito di una quota' => ['Sollecito della quota', 1, Quota::class, static fn (self $t): array => [route('solleciti-quote.invia', $t->quota($t->socio()))]],
            // Il terzo ha rifiutato le email
            'solleciti in blocco' => ['Sollecito delle quote', 2, Quota::class, static fn (self $t): array => [route('solleciti-quote.bulk'), ['quota_ids' => array_map(
                fn (bool $rifiuta): string => $t->quota($t->socio(['email_opt_out' => $rifiuta]))->id, [false, false, true])]]],
            'campagna rinnovi' => ['Campagna rinnovi 2026', 2, Tessera::class, static fn (self $t): array => [route('campagna-rinnovi.invia'), ['socio_ids' => [$t->socio()->id, $t->socio()->id]]]],
            'preavviso di decadenza' => ['Preavviso di decadenza per morosità', 1, Quota::class, static function (self $t): array {
                $t->associazione->impostazioni(MorositaSettings::class)->aggiorna(['attiva' => true, 'articolo' => 'art. 7', 'giorni_ritardo' => 60, 'giorni_termine' => 30]);
                $quote = [];
                foreach (['mario.bassi@example.com', null] as $email) {
                    $quote[] = $t->quota($socio = $t->socio(['email' => $email]))->id;
                    PromemoriaInviato::query()->create(['associazione_id' => $t->associazione->id, 'socio_id' => $socio->id, 'tipo' => SollecitoQuoteService::TIPO_SOLLECITO_QUOTA, 'step' => 2026, 'inviato_at' => now()->subMonth()]);
                }

                return [route('morosita.avvisa'), ['quote' => $quote]];
            }],
            'una tessera' => ['Invio delle tessere', 1, Tessera::class, static fn (self $t): array => [route('tessere.invia', $t->tessera($t->socio()))]],
            'più tessere' => ['Invio delle tessere', 2, Tessera::class, static fn (self $t): array => [route('tessere.invia-scelte'), ['tessere' => [$t->tessera($t->socio())->id, $t->tessera($t->socio())->id]]]],
            'attestati' => ['Attestati di partecipazione', 1, Evento::class, static function (self $t): array {
                $t->attestato($evento = $t->evento());

                return [route('eventi.attestati.invia', $evento)];
            }],
            // Chi ha una carica e l'amministratore
            'convocazione del direttivo' => ['Convocazione: Direttivo di gennaio', 2, Riunione::class, static function (self $t): array {
                Carica::factory()->create(['associazione_id' => $t->associazione->id, 'socio_id' => $t->socio()->id]);

                return [route('riunioni.convoca', Riunione::factory()->create(['associazione_id' => $t->associazione->id, 'titolo' => 'Direttivo di gennaio']))];
            }],
            'convocazione dell\'assemblea' => ['Convocazione: Assemblea dei soci', 1, Riunione::class, static function (self $t): array {
                $riunione = Riunione::factory()->create(['associazione_id' => $t->associazione->id, 'titolo' => 'Assemblea dei soci', 'organo' => Riunione::ORGANO_ASSEMBLEA_ORDINARIA]);
                $riunione->forceFill(['aventi_diritto_at' => now()])->save();
                foreach ([false, true] as $rifiuta) {
                    RiunionePartecipante::factory()->create(['associazione_id' => $t->associazione->id, 'riunione_id' => $riunione->id, 'socio_id' => $t->socio(['email_opt_out' => $rifiuta])->id]);
                }

                return [route('riunioni.convoca', $riunione)];
            }],
            'convocazione da un annuncio' => ['Convocazione: Assemblea di bilancio', 1, Annuncio::class, static function (self $t): array {
                $t->socio();

                return [route('annunci.invia-convocazione', Annuncio::factory()->create(['associazione_id' => $t->associazione->id, 'titolo' => 'Assemblea di bilancio', 'tipo' => Annuncio::TIPO_CONVOCAZIONE]))];
            }],
            // Chi partecipa e chi ha prenotato
            'annullo di un evento' => ['Annullamento dell\'evento', 2, Evento::class, static fn (self $t): array => [route('eventi.cambio.annulla', $evento($t)), ['motivo_annullo' => 'Testo riservato', 'avvisa' => '1']]],
            'rinvio di un evento' => ['Rinvio dell\'evento', 2, Evento::class, static fn (self $t): array => [route('eventi.cambio.rinvia', $evento($t)), ['nuova_data' => '2027-01-20 18:00:00', 'entro' => '2027-01-10', 'messaggio' => 'Testo riservato', 'avvisa' => '1']]],
            'presa visione' => ['Richiesta di presa visione', 1, VersioneTesto::class, static function (self $t): array {
                $t->socio();

                return [route('privacy-registri.testi.avvisa', $t->versione())];
            }],
            'documento da firmare' => ['Documento da firmare: Privacy', 2, RichiestaFirma::class, static function (self $t): array {
                foreach ([[], [], ['email' => null]] as $extra) {
                    $t->socio($extra);
                }

                return [route('firme.store'), ['titolo' => 'Privacy', 'scade_il' => '2026-12-31', 'chi' => 'tutti', 'file' => UploadedFile::fake()->createWithContent('privacy.pdf', "%PDF-1.4\n%%EOF")]];
            }],
            'altri soci per un documento da firmare' => ['Documento da firmare: Privacy', 1, RichiestaFirma::class, static function (self $t): array {
                $richiesta = RichiestaFirma::query()->create(['associazione_id' => $t->associazione->id, 'titolo' => 'Privacy', 'impronta' => str_repeat('0', 64), 'scade_il' => '2026-12-31']);
                // Chi l'ha già ricevuto non si conta
                FirmaDocumento::query()->create(['associazione_id' => $t->associazione->id, 'richiesta_id' => $richiesta->id, 'socio_id' => $t->socio()->id]);
                $t->socio();

                return [route('firme.invita', $richiesta), ['chi' => 'tutti']];
            }],
            'convocazione di una squadra' => ['Convocazione: Contro il Borgo', 1, Convocazione::class, static function (self $t): array {
                $squadra = $t->squadra();

                return [route('squadre.convocazioni.store', $squadra), $t->datiGara('2026-12-20T15:00') + ['soci' => $squadra->membri()->pluck('socio_id')->all()]];
            }],
            'convocazione cambiata' => ['Convocazione cambiata: Contro il Borgo', 1, Convocazione::class, static fn (self $t): array => [route('convocazioni.update', $t->gara()), $t->datiGara('2026-12-21T15:00') + ['_method' => 'PUT']]],
            'convocazione annullata' => ['Convocazione annullata: Contro il Borgo', 1, Convocazione::class, static fn (self $t): array => [route('convocazioni.annulla', $t->gara())]],
            'preavviso di addebito' => ['Preavviso di addebito', 1, DistintaSepa::class, static fn (self $t): array => [route('sepa.store'), $t->addebito() + ['avvisa' => '1']]],
            'apertura delle candidature' => ['Elezione: apertura delle candidature', 2, Elezione::class, static function (self $t): array {
                $t->socio();
                $t->socio();
                $riunione = Riunione::factory()->assemblea()->create(['associazione_id' => $t->associazione->id, 'data_ora' => '2026-12-20 18:00:00']);

                return [route('riunioni.elezioni.store', $riunione), ['organo' => 'direttivo', 'posti' => 3, 'max_preferenze' => 2, 'durata_mandato_mesi' => 36, 'candidature_dal' => '2026-12-10', 'candidature_al' => '2026-12-15', 'regola_parita' => 'anzianita_iscrizione']];
            }],
            'dichiarazioni di interessi' => ['Richiesta delle dichiarazioni di interessi 2026', 1, DichiarazioneInteressi::class, static function (self $t): array {
                Carica::factory()->create(['associazione_id' => $t->associazione->id, 'socio_id' => $t->socio()->id, 'inizio' => '2026-01-10', 'fine' => null]);

                return [route('conflitti.raccolta'), ['anno' => 2026]];
            }],
            'esito di una proposta' => ['Proposta dei soci: Corso di fotografia', 2, Proposta::class, static function (self $t): array {
                $proposta = Proposta::query()->create(['associazione_id' => $t->associazione->id, 'socio_id' => $t->socio()->id, 'titolo' => 'Corso di fotografia', 'testo' => 'Testo riservato', 'categoria' => 'attivita', 'destinatario' => 'direttivo', 'stato' => Proposta::STATO_DA_ESAMINARE]);
                $proposta->adesioni()->create(['associazione_id' => $t->associazione->id, 'socio_id' => $t->socio()->id]);

                return [route('proposte.esito', $proposta), ['esito' => 'accolta']];
            }],
            'riepilogo delle donazioni' => ['Riepilogo delle donazioni 2026', 1, Donazione::class, static function (self $t): array {
                Donazione::factory()->pagata()->create(['associazione_id' => $t->associazione->id, 'donatore_nome' => 'Mario Bassi', 'donatore_email' => 'mario.bassi@example.com', 'pagata_at' => '2026-03-10 10:00:00']);

                return [route('donazioni.invia'), ['anno' => 2026]];
            }],
        ];
    }

    /**
     * @param  class-string  $tipo
     * @param  Closure(self): array{0: string, 1?: array<string, mixed>}  $prepara
     */
    #[DataProvider('invii')]
    public function test_ogni_invio_scrive_una_riga_con_oggetto_e_destinatari(string $oggetto, int $destinatari, string $tipo, Closure $prepara): void
    {
        $this->configuraSmtp();
        [$url, $dati] = $prepara($this) + [1 => []];
        $this->come($this->admin)->post($url, $dati)->assertRedirect()->assertSessionHasNoErrors();

        $riga = $this->sola('inviato');
        $this->assertSame(['oggetto' => $oggetto, 'destinatari' => $destinatari], $riga->attribute_changes['attributes']);
        $this->controlla($riga, $tipo, $this->admin);
        $this->assertSame(['oggetto' => $oggetto, 'destinatari' => (string) $destinatari], array_column($this->nelRegistro($this->admin, $riga)['campi'], 'dopo', 'campo'));
    }

    public function test_se_non_parte_niente_non_c_e_la_riga(): void
    {
        $this->configuraSmtp();
        $rifiuta = $this->socio(['email_opt_out' => true]);
        $evento = $this->evento();
        $this->partecipa($evento, $this->socio());

        $this->come($this->admin)->post(route('solleciti-quote.invia', $this->quota($rifiuta)))->assertSessionHas('error');
        $this->post(route('soci.invia-email', $rifiuta), ['oggetto' => 'Orari', 'corpo' => 'Testo'])->assertSessionHas('warning');
        $this->post(route('eventi.attestati.invia', $evento))->assertSessionHasNoErrors();
        // Annullato senza avvisare i soci, e nessuno aveva prenotato
        $this->post(route('eventi.cambio.annulla', $evento), ['motivo_annullo' => 'Pioggia'])->assertSessionHas('success');

        $this->assertSame(0, Activity::query()->where('event', 'inviato')->count());
    }

    // ---- Cariche ----

    /** @return array<string, array{0: Closure(self): array{0: string, 1: array<string, mixed>}}> */
    public static function nuoviAmministratori(): array
    {
        $associazione = ['nome' => 'Circolo del Faro', 'email' => 'circolo@faro.it', 'attiva' => '1'];

        return [
            'creato dalla pagina Amministratori' => [static fn (self $t): array => [route('amministratori.store'), ['nome' => 'Ivo', 'cognome' => 'Sala', 'email' => 'ivo@faro.it', 'ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE,
                'associazione_id' => Associazione::factory()->create()->id, 'password' => self::PASSWORD]]],
            'creato con l\'associazione' => [static fn (self $t): array => [route('associazioni.store'), $associazione + ['create_admin' => '1', 'admin_nome' => 'Ivo', 'admin_cognome' => 'Sala', 'admin_email' => 'ivo@faro.it', 'admin_password' => self::PASSWORD]]],
            'collegato all\'associazione' => [static fn (self $t): array => [route('associazioni.store'), $associazione + ['link_admin_user_id' => Utente::factory()->operatore()->create(['associazione_id' => null, 'email' => 'ivo@faro.it'])->id]]],
            'con la richiesta approvata' => [static fn (self $t): array => [route('richieste-registrazione.approva', RichiestaRegistrazione::query()->create(['stato' => RichiestaRegistrazione::STATO_IN_ATTESA, 'nome' => 'Circolo del Faro', 'email' => 'circolo@faro.it',
                'admin_nome' => 'Ivo', 'admin_cognome' => 'Sala', 'admin_email' => 'ivo@faro.it', 'admin_password_hash' => bcrypt(self::PASSWORD), 'privacy_accettata_at' => now(), 'email_verificata_at' => now()])), []]],
        ];
    }

    /** @param  Closure(self): array{0: string, 1: array<string, mixed>}  $prepara */
    #[DataProvider('nuoviAmministratori')]
    public function test_un_nuovo_amministratore_si_registra_nella_sua_associazione(Closure $prepara): void
    {
        $super = Utente::factory()->superAdmin()->create();
        $super->assignRole('super_admin');
        [$url, $dati] = $prepara($this);
        $this->come($super)->post($url, $dati)->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');

        $nuovo = Utente::query()->withoutGlobalScopes()->where('email', 'ivo@faro.it')->sole();
        $this->assertNotNull($nuovo->associazione_id);
        $riga = $this->sola('cariche_cambiate');
        $this->assertSame([$nuovo->id, $super->id, $nuovo->associazione_id], [$riga->subject_id, $riga->causer_id, $riga->getAttribute('associazione_id')]);
        $this->assertSame('nessuna', $riga->attribute_changes['old']['cariche']);
        $this->assertNotSame('nessuna', $riga->attribute_changes['attributes']['cariche']);
        foreach ([self::PASSWORD, $nuovo->password_hash] as $segreto) {
            $this->assertStringNotContainsString($segreto, $riga->toJson());
        }
        $this->assertNotNull($this->nelRegistro($nuovo, $riga));
        $this->assertNull($this->nelRegistro($this->admin, $riga));
    }

    public function test_il_riallineamento_all_accesso_e_del_sistema_e_si_scrive_una_volta(): void
    {
        // Operatore nato senza nessuna carica: la riceve quando entra
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'email' => 'ivo@faro.it']);
        foreach ([1, 2] as $volta) {
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $this->post('/login', ['email' => 'ivo@faro.it', 'password' => 'password'])->assertRedirect(route('dashboard'));
            $riga = $this->sola('cariche_cambiate');
        }
        $this->assertSame([$operatore->id, null, $this->associazione->id], [$riga->subject_id, $riga->causer_id, $riga->getAttribute('associazione_id')]);
        $this->assertSame('nessuna', $riga->attribute_changes['old']['cariche']);
        $this->assertSame('Sistema', $this->nelRegistro($this->admin, $riga)['operatore'] ?? null);
    }

    // ---- Rifiuto in seduta ----

    public function test_un_rifiuto_in_seduta_mostra_la_delibera_anche_se_la_scheda_su_carta_resta(): void
    {
        $riunione = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Riunione::STATO_SVOLTA, 'data_ora' => '2026-12-08 21:00:00', 'odg' => [['punto' => 'Varie']]]);
        [$dalSito, $suCarta] = array_map(fn (string $cognome): Socio => $this->socio(['nome' => 'Ada', 'cognome' => $cognome, 'stato' => Socio::STATO_IN_ATTESA]), ['Dalsito', 'Sucarta']);
        $this->travelTo('2026-11-20 10:00:00');
        $web = RichiestaIscrizione::factory()->conSocio($dalSito)->create(['associazione_id' => $this->associazione->id, 'dati_form' => ['nome' => 'Ada', 'cognome' => 'Dalsito']]);
        $this->travelTo('2026-12-10 10:00:00');
        $this->come($this->admin)->post(route('richieste-iscrizione.cartacee'), ['date' => [$suCarta->id => '2026-11-20']])->assertSessionHas('success');
        $carta = RichiestaIscrizione::query()->where('socio_id', $suCarta->id)->sole();

        $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => $riunione->id, 'richieste' => [$web->id, $carta->id]])->assertSessionHasNoErrors();
        $esito = ['esito' => CandidatoSeduta::RESPINTO, 'motivo' => 'Manca un requisito', 'favorevoli' => 0, 'contrari' => 5, 'astenuti' => 0];
        $this->post(route('riunioni.ammissioni.delibera', $riunione), ['delibera_numero' => '7/2026', 'delibera_data' => '2026-12-08', 'favorevoli' => 0, 'contrari' => 5, 'astenuti' => 0, 'genera_tessera' => '0', 'genera_quota' => '0',
            'candidati' => CandidatoSeduta::query()->pluck('id')->mapWithKeys(fn (string $id): array => [$id => $esito])->all()])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame([null, Socio::STATO_NON_AMMESSO], [$dalSito->fresh(), $suCarta->fresh()?->stato]);
        foreach ([[$web, 'Ada Dalsito'], [$carta, 'Ada Sucarta']] as [$domanda, $nome]) {
            $riga = Activity::query()->where('event', 'domanda_rifiutata')->where('subject_id', $domanda->id)->sole();
            $vista = $this->nelRegistro($this->admin, $riga);
            $this->assertSame([$this->admin->nome_completo, 'Rifiuto', $nome, 'Delibera 7/2026 del 08/12/2026. Motivo: Manca un requisito'], [$vista['operatore'], $vista['azione'], $vista['nome'], $vista['testo']]);
            $this->assertStringNotContainsString('Manca un requisito', $riga->toJson());
        }
    }
}
