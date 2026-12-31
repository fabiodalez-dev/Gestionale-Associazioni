<?php

namespace Tests\Feature\Struttura;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\BilancioSociale;
use App\Models\Convenzione;
use App\Models\Discussione;
use App\Models\DiscussioneMessaggio;
use App\Models\DiscussioneSpazio;
use App\Models\DocumentoSocio;
use App\Models\Esportazione;
use App\Models\Evento;
use App\Models\FeedbackEvento;
use App\Models\MandatoSepa;
use App\Models\ModelloEsportazione;
use App\Models\Movimento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\SavedFilter;
use App\Models\Socio;
use App\Models\Tag;
use App\Models\Tessera;
use App\Models\TesseraTemplate;
use App\Models\Utente;
use App\Services\Esportazione\EsportaAssociazione;
use App\Services\Esportazione\ImportaAssociazione;
use App\Services\Esportazione\MappaDati;
use App\Services\Esportazione\PulisciImportati;
use App\Services\Prenotazioni\DatiPartecipanti;
use App\Services\Sistema\CronDiRiserva;
use App\Services\Tessere\Disegno\SfondoTessera;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Settings\BonificoSettings;
use App\Support\SpazioDisco;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;
use Throwable;
use ZipArchive;

/** Da un archivio completo a una nuova associazione, anche con un archivio manomesso. */
class ImportaAssociazioneTest extends TestCase
{
    use RefreshDatabase;

    private const CONFERMA = ['password' => 'Password-di-prova-1', 'codice' => '123456'];

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    private DocumentoSocio $documento;

    private DiscussioneMessaggio $messaggio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('media_private');
        Notification::fake();
        $this->mock(TwoFactorAuthenticationProvider::class, fn (MockInterface $m) => $m->shouldReceive('verify')->andReturn(true));

        $this->associazione = Associazione::factory()->create(['nome' => 'Gli Amici', 'slug' => 'gli-amici']);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id, 'password_hash' => 'Password-di-prova-1']);
        $this->admin->syncRoles(['admin_associazione']);
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Anna']);
        Quota::factory()->count(2)->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        MandatoSepa::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'intestatario' => 'Anna', 'iban' => 'IT60X0542811101000000123456', 'riferimento' => 'M1', 'firmato_il' => '2027-01-01']);
        $this->documento = DocumentoSocio::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'nome_file' => 'carta.pdf', 'percorso_file' => '', 'tipo_documento' => 'Altro']);
        $media = $this->documento->addMedia(UploadedFile::fake()->createWithContent('carta.pdf', 'contenuto'))->toMediaCollection(DocumentoSocio::COLLEZIONE_FILE);
        $this->documento->forceFill(['percorso_file' => $media->getPathRelativeToRoot()])->save();
        $this->associazione->addMedia(UploadedFile::fake()->image('logo.png', 60, 60))->toMediaCollection('logo');
        Movimento::factory()->create(['associazione_id' => $this->associazione->id]);
        Convenzione::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Bar Sport', 'vantaggio' => '10%', 'sito' => 'https://bar.example']);
        $spazio = DiscussioneSpazio::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Piazza']);
        $discussione = Discussione::query()->create(['associazione_id' => $this->associazione->id, 'spazio_id' => $spazio->id, 'socio_id' => $this->socio->id, 'titolo' => 'Gita', 'ultima_attivita_at' => now()]);
        $this->messaggio = DiscussioneMessaggio::query()->create(['associazione_id' => $this->associazione->id, 'discussione_id' => $discussione->id, 'socio_id' => $this->socio->id, 'testo' => 'Ecco la foto']);
        $this->messaggio->update(['allegati' => [UploadedFile::fake()->image('mare.jpg', 20, 20)->store($this->messaggio->cartellaAllegati(), 'local')]]);
    }

    private function superAdmin(): void
    {
        $super = Utente::factory()->superAdmin()->create(['password_hash' => 'Password-di-prova-1']);
        $super->forceFill(['two_factor_secret' => encrypt('SEGRETO'), 'two_factor_confirmed_at' => now()])->save();
        $super->syncRoles(['super_admin']);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($super);
    }

    /** Esporta, poi svuota tutto come se fosse un'altra installazione. */
    private function archivio(bool $svuota = true): string
    {
        app(EsportaAssociazione::class)->avvia($this->associazione, $this->admin);
        $esportazione = Esportazione::query()->withoutGlobalScopes()->sole();
        $this->assertSame('pronta', $esportazione->stato);
        $zip = Storage::disk('local')->path(ImportaAssociazione::CARTELLA.'/parte.zip');
        Storage::disk('local')->makeDirectory(ImportaAssociazione::CARTELLA);
        copy(Storage::disk('local')->path($esportazione->cartella().'/parte-1.zip'), $zip);
        if ($svuota) {
            DB::table('media')->delete();
            foreach (array_reverse(app(MappaDati::class)->tabelle()) as $tabella) {
                if ($tabella !== 'associazioni' && $tabella !== 'utenti') {
                    app(MappaDati::class)->query($tabella, $this->associazione->id)->delete();
                }
            }
            Storage::disk('local')->deleteDirectory('discussioni');
            DB::table('utenti')->where('associazione_id', $this->associazione->id)->delete();
            DB::table('associazioni')->where('id', $this->associazione->id)->delete();
            Storage::disk('local')->deleteDirectory('esportazioni');
        }

        return $zip;
    }

    /** @param  callable(array<string, mixed>): array<string, mixed>  $modifica */
    private function manometti(string $percorso, string $file, callable $modifica): void
    {
        $zip = new ZipArchive;
        $zip->open($percorso);
        $righe = array_filter(explode("\n", (string) $zip->getFromName($file)));
        $zip->addFromString($file, implode("\n", array_map(fn (string $r): string => (string) json_encode($modifica(json_decode($r, true))), $righe))."\n");
        $zip->close();
    }

    /** @param  array<string, mixed>  $dati */
    private function manomettiManifesto(string $percorso, array $dati): void
    {
        $zip = new ZipArchive;
        $zip->open($percorso);
        $zip->addFromString('manifesto.json', (string) json_encode($dati + json_decode((string) $zip->getFromName('manifesto.json'), true)));
        $zip->close();
    }

    public function test_l_associazione_torna_com_era_senza_password(): void
    {
        // Chi entrava solo con l'SSO qui non ha più il collegamento: riparte dalla password
        DB::table('utenti')->where('id', $this->admin->id)->update(['senza_password' => true]);
        $numeri = array_filter(array_map(fn (string $t): int => app(MappaDati::class)->query($t, $this->associazione->id)->count(), array_combine(app(MappaDati::class)->tabelle(), app(MappaDati::class)->tabelle())));
        $this->archivio();
        $occupato = Associazione::factory()->create(['slug' => 'gli-amici']);

        $this->superAdmin();
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('Gli Amici');
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('è stata importata');

        foreach ($numeri as $tabella => $quante) {
            $this->assertSame($quante, app(MappaDati::class)->query($tabella, $this->associazione->id)->count(), $tabella);
        }
        $nuova = Associazione::query()->findOrFail($this->associazione->id);
        $this->assertSame('gli-amici-2', $nuova->slug);
        $this->assertNotNull($nuova->getFirstMedia('logo'));
        $this->assertSame('IT60X0542811101000000123456', MandatoSepa::query()->withoutGlobalScopes()->where('associazione_id', $nuova->id)->sole()->iban);
        $documento = DocumentoSocio::query()->withoutGlobalScopes()->findOrFail($this->documento->id);
        $media = $documento->getFirstMedia(DocumentoSocio::COLLEZIONE_FILE);
        $this->assertSame($documento->percorso_file, $media->getPathRelativeToRoot());
        $this->assertSame('contenuto', Storage::disk($media->disk)->get($documento->percorso_file));
        $admin = Utente::query()->findOrFail($this->admin->id);
        $this->assertTrue($admin->hasRole('admin_associazione'));
        $this->assertNotSame($this->admin->password_hash, $admin->password_hash);
        $this->assertFalse($admin->senza_password);
        $foto = DiscussioneMessaggio::query()->withoutGlobalScopes()->findOrFail($this->messaggio->id);
        $this->assertCount(1, $foto->percorsiAllegati());
        Storage::disk('local')->assertExists($foto->percorsiAllegati()[0]);
        // L'archivio caricato non resta sul server
        $this->assertSame([ImportaAssociazione::CARTELLA.'/stato.json'], Storage::disk('local')->allFiles(ImportaAssociazione::CARTELLA));
        $this->delete(route('associazioni.importa.annulla'))->assertRedirect();
        $this->assertSame([], Storage::disk('local')->allFiles(ImportaAssociazione::CARTELLA));
        $this->assertNotNull($occupato->fresh());
    }

    public function test_il_disegno_della_tessera_torna_con_la_sua_immagine(): void
    {
        $modello = TesseraTemplate::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Tessera', 'contenuto' => '', 'attivo' => true]);
        $nome = app(SfondoTessera::class)->salva($modello, UploadedFile::fake()->image('sfondo.png', 1100, 700))->file_name;
        $modello->update(['disegno' => ['fronte' => ['colore' => '#ffffff', 'immagine' => $nome, 'elementi' => []], 'retro' => null]]);
        $this->archivio();
        Storage::disk('media_private')->delete(Storage::disk('media_private')->allFiles());
        $this->superAdmin();
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasNoErrors();

        $tornato = TesseraTemplate::allTenants()->findOrFail($modello->id);
        $this->assertSame($nome, $tornato->disegno['fronte']['immagine']);
        $this->assertSame([$nome], array_keys(app(SfondoTessera::class)->file($tornato)));
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        $card = app(TesseraPdfRenderer::class)->datiCard($tessera, Associazione::query()->findOrFail($this->associazione->id));
        $this->assertSame('immagine', $card['disegno']['fronte']['pezzi'][0]['tipo'] ?? null);
    }

    public function test_il_documento_da_leggere_prima_di_prenotare_torna_al_suo_evento(): void
    {
        $evento = fn (): Evento => Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        [$uscita, $senza] = [$evento(), $evento()];
        $pdf = $uscita->addMediaFromString('%PDF-1.4 regolamento')->usingFileName('regolamento.pdf')->toMediaCollection(Evento::COLLEZIONE_DOCUMENTI);
        $uscita->update(['dati_partecipanti' => ['raccogli' => true, 'presa_visione' => 'Letto', 'documento_id' => $pdf->id]]);
        // Un numero che non c'è nell'archivio non può diventare il file di un altro
        $senza->update(['dati_partecipanti' => ['presa_visione' => 'Letto', 'documento_id' => 999999]]);
        $this->archivio();
        $this->superAdmin();
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasNoErrors();

        $tornato = Evento::allTenants()->findOrFail($uscita->id);
        $this->assertNotSame($pdf->id, $tornato->regolamento()?->id);
        $this->assertSame('regolamento.pdf', $tornato->regolamento()?->file_name);
        $this->assertSame([true, 'Letto'], [$tornato->datiPartecipanti()['raccogli'], $tornato->datiPartecipanti()['presa_visione']]);
        $this->assertSame('%PDF-1.4 regolamento', Storage::disk('media_private')->get($tornato->regolamento()->getPathRelativeToRoot()));
        $this->assertFalse(app(DatiPartecipanti::class)->documentoPerso($tornato));
        $this->assertTrue(app(DatiPartecipanti::class)->documentoPerso(Evento::allTenants()->findOrFail($senza->id)));
    }

    public function test_i_modelli_e_i_filtri_personali_di_chi_non_c_e_non_diventano_di_tutti(): void
    {
        $super = Utente::factory()->superAdmin()->create();
        foreach (['Di chi non c\'è' => $super->id, 'Mio' => $this->admin->id, 'Di tutti' => null] as $nome => $utente) {
            ModelloEsportazione::query()->create(['associazione_id' => $this->associazione->id, 'user_id' => $utente, 'nome' => $nome, 'colonne' => []]);
            SavedFilter::query()->create(['associazione_id' => $this->associazione->id, 'user_id' => $utente, 'scope' => 'soci', 'name' => $nome, 'params_json' => []]);
        }
        $this->archivio();
        $this->superAdmin();
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasNoErrors();

        $attesi = ['Di tutti' => null, 'Mio' => $this->admin->id];
        $this->assertSame($attesi, ModelloEsportazione::query()->withoutGlobalScopes()->orderBy('nome')->pluck('user_id', 'nome')->all());
        $this->assertSame($attesi, SavedFilter::query()->withoutGlobalScopes()->orderBy('name')->pluck('user_id', 'name')->all());
    }

    public function test_un_archivio_manomesso_non_tocca_le_altre_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $vittima = Socio::factory()->create(['associazione_id' => $altra->id]);
        $zip = $this->archivio();
        $sua = Quota::factory()->create(['associazione_id' => $altra->id, 'socio_id' => $vittima->id]);
        $this->manometti($zip, 'dati/movimenti.jsonl', fn (array $r): array => ['origine_type' => $sua->getMorphClass(), 'origine_id' => $sua->id] + $r);
        $prime = true;
        $this->manometti($zip, 'dati/quote.jsonl', function (array $r) use (&$prime, $vittima, $altra): array {
            $r = $prime ? ['socio_id' => $vittima->id, 'associazione_id' => $altra->id] + $r : $r;
            $prime = false;

            return $r;
        });
        $this->manometti($zip, 'dati/associazioni.jsonl', fn (array $r): array => ['privacy_policy_html' => '<p>Ciao</p><script>alert(1)</script>'] + $r);
        $this->manometti($zip, 'dati/convenzioni.jsonl', fn (array $r): array => ['sito' => "java\tscript:alert(1)"] + $r);
        $this->manometti($zip, 'dati/utenti.jsonl', fn (array $r): array => ['ruolo' => 'super_admin', 'associazione_id' => null] + $r);
        $this->manometti($zip, 'dati/utenti_ruoli.jsonl', fn (array $r): array => ['ruolo' => 'super_admin'] + $r);
        $this->manometti($zip, 'dati/documenti_socio.jsonl', fn (array $r): array => ['percorso_file' => '../../.env'] + $r);
        $this->manometti($zip, 'dati/file.jsonl', fn (array $r): array => ($r['media'] === null ? [] : ($r['disco'] === 'public' ? ['media' => ['file_name' => '../shell.php'] + $r['media']] : ['media' => ['model_id' => $vittima->id] + $r['media']])) + $r);

        $this->superAdmin();
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasNoErrors();
        $this->assertSame('fatta', app(ImportaAssociazione::class)->stato()['fase'] ?? null, (string) json_encode(app(ImportaAssociazione::class)->stato()));

        $this->assertSame(0, Quota::query()->withoutGlobalScopes()->where('id', '!=', $sua->id)->where(fn ($q) => $q->where('associazione_id', $altra->id)->orWhere('socio_id', $vittima->id))->count());
        $movimento = Movimento::query()->withoutGlobalScopes()->where('associazione_id', $this->associazione->id)->sole();
        $this->assertSame([null, null], [$movimento->origine_type, $movimento->origine_id]);
        $this->assertSame(1, Quota::query()->withoutGlobalScopes()->where('associazione_id', $this->associazione->id)->count());
        $nuova = Associazione::query()->findOrFail($this->associazione->id);
        $this->assertSame(['<p>Ciao</p>', ''], [trim((string) $nuova->privacy_policy_html), Convenzione::query()->withoutGlobalScopes()->sole()->sito]);
        $admin = Utente::query()->findOrFail($this->admin->id);
        $this->assertSame(['operatore', $this->associazione->id, []], [$admin->ruolo, $admin->associazione_id, $admin->getRoleNames()->all()]);
        $this->assertSame('', DocumentoSocio::query()->withoutGlobalScopes()->findOrFail($this->documento->id)->percorso_file);
        $this->assertSame(0, DB::table('media')->count());
        $this->assertSame([], array_filter([...Storage::disk('public')->allFiles(), ...Storage::disk('local')->allFiles()], fn (string $f): bool => str_contains($f, '.php')));
    }

    public function test_i_file_passano_solo_se_sono_quello_che_dicono(): void
    {
        $zip = $this->archivio();
        $archivio = new ZipArchive;
        $archivio->open($zip);
        for ($i = 0; $i < $archivio->numFiles; $i++) {
            $nome = (string) $archivio->getNameIndex($i);
            if (str_starts_with($nome, 'file/')) {
                $archivio->addFromString($nome, '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>');
            }
        }
        $archivio->close();
        $this->superAdmin();
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasNoErrors();
        $stato = app(ImportaAssociazione::class)->stato();
        $this->assertSame(['fatta', 0, 3], [$stato['fase'] ?? null, $stato['file'] ?? null, $stato['saltati'] ?? null]);
        $this->assertSame(0, DB::table('media')->count());
    }

    public function test_ogni_colonna_html_passa_dal_filtro(): void
    {
        $mancano = [];
        foreach (app(MappaDati::class)->tabelle() as $tabella) {
            foreach (Schema::getColumnListing($tabella) as $colonna) {
                if (str_ends_with($colonna, '_html') && ! array_key_exists($tabella.'.'.$colonna, PulisciImportati::HTML) && ! in_array($colonna, MappaDati::SEGRETE[$tabella] ?? [], true)) {
                    $mancano[] = $tabella.'.'.$colonna;
                }
            }
        }
        $this->assertSame([], $mancano);
    }

    public function test_si_ferma_se_c_e_gia_o_la_versione_e_diversa_o_manca_un_file(): void
    {
        $zip = $this->archivio(svuota: false);
        $this->superAdmin();
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('Questa associazione c\'è già.');
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasErrors('archivio');

        $archivio = new ZipArchive;
        $archivio->open($zip);
        $archivio->addFromString('manifesto.json', (string) json_encode(['formato' => 1, 'versione' => '0.1.0', 'migrazione' => 'vecchia', 'associazione_id' => $this->associazione->id]));
        $archivio->close();
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('versione 0.1.0');

        $this->delete(route('associazioni.importa.annulla'))->assertRedirect(route('associazioni.index'));
        $this->post(route('associazioni.importa.carica'), ['parti' => [UploadedFile::fake()->createWithContent('x.txt', 'ciao')]])->assertSessionHasErrors('parti.0');
        $this->assertNull(app(ImportaAssociazione::class)->esamina());
    }

    public function test_manifesto_e_righe_enormi_non_riempiono_la_memoria(): void
    {
        $zip = $this->archivio();
        $buono = (string) file_get_contents($zip);
        $servizio = app(ImportaAssociazione::class);
        $this->superAdmin();

        // Pochi KB compressi, decine di MB una volta aperti
        $this->manomettiManifesto($zip, ['riempi' => str_repeat('a', 6 * 1024 * 1024)]);
        $this->assertSame(["L'archivio non è valido: manifesto.json è troppo grande."], $servizio->esamina()['problemi'] ?? null);
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('manifesto.json è troppo grande');
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasErrors('archivio');

        file_put_contents($zip, $buono);
        $archivio = new ZipArchive;
        $archivio->open($zip);
        $archivio->addFromString('dati/associazioni.jsonl', str_repeat('a', 17 * 1024 * 1024));
        $archivio->close();
        $this->assertSame(["L'archivio non è valido: una riga di associazioni è troppo lunga."], $servizio->esamina()['problemi'] ?? null);

        // Un testo lungo ma credibile passa
        file_put_contents($zip, $buono);
        $this->manometti($zip, 'dati/associazioni.jsonl', fn (array $r): array => ['chiave_in_piu' => str_repeat('a', 2 * 1024 * 1024)] + $r);
        $this->assertSame([], $servizio->esamina()['problemi'] ?? null);
    }

    public function test_senza_spazio_sul_disco_non_si_comincia(): void
    {
        $this->archivio();
        $this->superAdmin();
        $this->mock(SpazioDisco::class, fn (MockInterface $m) => $m->shouldReceive('libero')->andReturn(50.0 * 1024 * 1024, null));
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('Spazio insufficiente sul server');
        // Dove l'hosting non dice quanto spazio c'è, si prova
        $this->assertSame([], app(ImportaAssociazione::class)->esamina()['problemi'] ?? null);
    }

    public function test_i_dati_di_un_plugin_che_qui_manca_fermano_l_importazione(): void
    {
        $zip = $this->archivio();
        $righe = json_decode((string) (function () use ($zip): string|false {
            $archivio = new ZipArchive;
            $archivio->open($zip);

            return $archivio->getFromName('manifesto.json');
        })(), true)['righe'];
        $this->superAdmin();

        // Vuota non perde niente: si può importare
        $this->manomettiManifesto($zip, ['righe' => $righe + ['plugin_visite_visite' => 0]]);
        $this->assertSame([], app(ImportaAssociazione::class)->esamina()['problemi'] ?? null);

        $this->manomettiManifesto($zip, ['righe' => $righe + ['plugin_visite_visite' => 3]]);
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('plugin_visite_visite');
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasErrors('archivio');
    }

    public function test_un_indirizzo_gia_usato_si_dice_prima(): void
    {
        $this->archivio();
        Utente::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'email' => $this->admin->email]);
        $this->superAdmin();
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('Già usati')->assertSee($this->admin->email);
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasErrors('archivio');
        $this->assertNull(Associazione::query()->find($this->associazione->id));
    }

    public function test_un_testo_che_comincia_con_data_resta_com_e(): void
    {
        $pulisci = app(PulisciImportati::class);
        $riga = ['note' => 'Data: 12 marzo, ore 21', 'extra' => json_encode(['a' => 'data: da decidere', 'b' => 'data:text/html,<script>'])];
        $this->assertSame(['note' => $riga['note'], 'extra' => json_encode(['a' => 'data: da decidere', 'b' => ''])], $pulisci->riga('eventi', $riga));
        foreach (["da\tta:text/html;base64,xx", 'data:,alert(1)', 'DATA:;base64,xx', 'javascript:alert(1)'] as $link) {
            $this->assertSame('', $pulisci->riga('eventi', ['note' => $link])['note'], $link);
        }
    }

    public function test_due_archivi_insieme_no_e_le_tabelle_omesse_si_dicono(): void
    {
        $zip = $this->archivio();
        $this->manomettiManifesto($zip, ['omesse' => ['sinistri']]);
        $this->superAdmin();
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('non poteva leggere sinistri');
        copy($zip, dirname($zip).'/altro.zip');
        $this->get(route('associazioni.importa'))->assertOk()->assertSee('Ci sono due archivi insieme');
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasErrors('archivio');
    }

    public function test_se_un_file_non_si_scrive_ci_si_ferma_e_si_riprova(): void
    {
        $this->archivio();
        $this->superAdmin();
        $vero = Storage::disk('public');
        $pieno = Mockery::mock($vero)->makePartial();
        $pieno->shouldReceive('put')->andReturn(false);
        Storage::set('public', $pieno);
        try {
            $this->post(route('associazioni.importa.avvia'), self::CONFERMA);
        } catch (Throwable) {
            // Con la coda immediata l'errore arriva fin qui
        }
        $this->assertSame('errore', app(ImportaAssociazione::class)->stato()['fase'] ?? null);
        Storage::set('public', $vero);
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasNoErrors();
        $this->assertSame('fatta', app(ImportaAssociazione::class)->stato()['fase'] ?? null);
        $logo = Associazione::query()->findOrFail($this->associazione->id)->getFirstMedia('logo');
        $this->assertNotNull($logo);
        $vero->assertExists($logo->getPathRelativeToRoot());
        $documento = DocumentoSocio::query()->withoutGlobalScopes()->findOrFail($this->documento->id);
        $this->assertSame('contenuto', Storage::disk('local')->get($documento->percorso_file));
    }

    public function test_torna_anche_il_logo_di_prima_della_libreria_dei_file(): void
    {
        $this->associazione->clearMediaCollection('logo');
        Storage::disk('public')->put('vecchi/logo.png', (string) UploadedFile::fake()->image('logo.png', 60, 60)->getContent());
        $this->associazione->forceFill(['logo_url' => '/vecchi/logo.png'])->save();
        $this->archivio();
        Storage::disk('public')->deleteDirectory('vecchi');
        $this->superAdmin();
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasNoErrors();
        $logo = (string) Associazione::query()->findOrFail($this->associazione->id)->logo_url;
        $this->assertStringStartsWith('loghi/importati/'.$this->associazione->id.'/', $logo);
        Storage::disk('public')->assertExists($logo);
    }

    public function test_senza_cron_l_importazione_non_si_mette_in_coda(): void
    {
        $this->archivio();
        $this->superAdmin();
        $this->partialMock(CronDiRiserva::class, fn (MockInterface $m) => $m->shouldReceive('necessario')->andReturn(true));
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertRedirect(route('associazioni.importa'))->assertSessionHas('error');
        $this->assertNull(app(ImportaAssociazione::class)->stato());
    }

    public function test_solo_il_super_admin(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('associazioni.importa'))->assertForbidden();
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertForbidden();
        $this->post(route('associazioni.importa.carica'))->assertForbidden();
        $this->delete(route('associazioni.importa.annulla'))->assertForbidden();
    }

    public function test_account_etichette_impostazioni_e_immagini_tornano_senza_segreti(): void
    {
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $foto = $evento->addMedia(UploadedFile::fake()->image('festa.jpg', 60, 60))->toMediaCollection(Evento::COLLEZIONE_GALLERIA);
        $prenotazione = Prenotazione::factory()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'account_id' => $account->id]);
        $feedback = FeedbackEvento::factory()->create(['prenotazione_id' => $prenotazione->id, 'voto' => 5]);
        $tag = Tag::query()->create(['associazione_id' => $this->associazione->id, 'nome_tag' => 'Volontari']);
        $this->socio->tags()->attach($tag);
        $bilancio = BilancioSociale::query()->create(['associazione_id' => $this->associazione->id, 'anno' => 2026, 'stato' => 'bozza', 'dati' => [], 'immagini' => ['attivita' => [$foto->id, 999999]]]);
        BonificoSettings::per($this->associazione)->aggiorna(['iban' => 'IT60X0542811101000000123456']);
        $altra = Associazione::factory()->create();
        $estraneo = Socio::factory()->create(['associazione_id' => $altra->id]);

        $zip = $this->archivio();
        // Righe aggiunte a mano: un segreto escluso, l'etichetta a un socio di altri, un numero che non è un UUID
        $this->aggiungi($zip, 'dati/settings.jsonl', fn (array $r): array => ['group' => 'telegram', 'name' => 'canale'] + $r);
        $this->aggiungi($zip, 'dati/socio_tags.jsonl', fn (array $r): array => ['socio_id' => $estraneo->id] + $r);
        $this->aggiungi($zip, 'dati/tags.jsonl', fn (array $r): array => ['id' => '../../x'] + $r);
        $this->superAdmin();
        $this->post(route('associazioni.importa.avvia'), self::CONFERMA)->assertSessionHasNoErrors();

        $tornato = Account::allTenants()->findOrFail($account->id);
        $this->assertNotSame($account->password, $tornato->password);
        $this->assertFalse(Hash::check('password', (string) $tornato->password));
        $this->assertNotSame($feedback->token, DB::table('feedback_eventi')->where('id', $feedback->id)->value('token'));
        $this->assertSame([$this->socio->id], DB::table('socio_tags')->pluck('socio_id')->all());
        $this->assertSame([$tag->id], DB::table('tags')->pluck('id')->all());
        $this->assertSame(0, DB::table('settings')->where('group', 'telegram')->count());
        $this->assertSame('IT60X0542811101000000123456', BonificoSettings::per(Associazione::query()->findOrFail($this->associazione->id))->iban);
        // Le immagini seguono il nuovo numero del file; quelle che mancano si tolgono
        $nuova = Evento::allTenants()->findOrFail($evento->id)->getMedia(Evento::COLLEZIONE_GALLERIA)->sole();
        $this->assertSame(['attivita' => [$nuova->id]], BilancioSociale::allTenants()->findOrFail($bilancio->id)->immagini);
    }

    /** Aggiunge in fondo una copia modificata della prima riga. */
    private function aggiungi(string $percorso, string $file, callable $modifica): void
    {
        $zip = new ZipArchive;
        $zip->open($percorso);
        $righe = array_values(array_filter(explode("\n", (string) $zip->getFromName($file))));
        $zip->addFromString($file, implode("\n", [...$righe, (string) json_encode($modifica(json_decode($righe[0], true)))])."\n");
        $zip->close();
    }
}
