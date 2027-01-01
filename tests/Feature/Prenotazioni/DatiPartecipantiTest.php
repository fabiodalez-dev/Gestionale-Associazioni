<?php

namespace Tests\Feature\Prenotazioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\PrenotazionePartecipante;
use App\Models\RegolaConservazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Services\Prenotazioni\DatiPartecipanti;
use App\Services\Prenotazioni\PrenotazioneException;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Dati di chi partecipa e presa visione alla prenotazione (#291). */
class DatiPartecipantiTest extends TestCase
{
    use RefreshDatabase;

    private const TUTTO = ['raccogli' => '1', 'codice_fiscale' => '1', 'data_nascita' => '1', 'telefono' => '1', 'presa_visione' => 'Ho letto il regolamento e porterò gli scarponi.'];

    private Associazione $associazione;

    private Evento $evento;

    private Account $account;

    private Socio $socio;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->evento = Evento::factory()->pubblicato()->conCapienza(10)->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Uscita al rifugio', 'data_evento' => now()->addWeek(), 'data_fine' => null, 'max_posti_per_prenotazione' => 4, 'prezzo' => 0]);
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Mario', 'cognome' => 'Rossi', 'codice_fiscale' => 'RSSMRA80A01H501U', 'data_nascita' => '1980-01-01']);
        $this->account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'telefono' => '333 1234567']);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function sito(string $percorso = ''): string
    {
        return "/a/{$this->associazione->slug}/eventi/{$this->evento->id}{$percorso}";
    }

    private function segreteria(?Utente $utente = null): static
    {
        return $this->actingAs($utente ?? $this->admin, 'web')->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $scelte */
    private function chiedi(array $scelte = self::TUTTO): void
    {
        $this->segreteria()->put(route('eventi.dati-partecipanti.update', $this->evento), $scelte)->assertSessionHasNoErrors()->assertRedirect(route('eventi.dati-partecipanti.show', $this->evento));
        $this->evento->refresh();
    }

    private function regolamento(): int
    {
        $pdf = UploadedFile::fake()->createWithContent('Regolamento.pdf', "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF");
        $this->segreteria()->post(route('eventi.documenti.store', $this->evento), ['documenti' => [$pdf]])->assertSessionHasNoErrors();

        return (int) $this->evento->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI)->last()->id;
    }

    /** @return array<string, mixed> */
    private function modulo(int $posti = 2): array
    {
        $persone = [
            ['nome' => 'Mario', 'cognome' => 'Rossi', 'codice_fiscale' => 'rssmra80a01h501u', 'data_nascita' => '1980-01-01', 'tariffa_id' => ''],
            ['nome' => 'Anna', 'cognome' => 'Verdi', 'codice_fiscale' => 'VRDNNA85A41H501M', 'data_nascita' => '1985-01-01', 'tariffa_id' => ''],
        ];

        return ['dati' => '1', 'posti' => $posti, 'partecipanti' => array_slice($persone, 0, $posti), 'telefono' => '333 7654321', 'presa_visione' => '1', 'versione' => app(DatiPartecipanti::class)->versione($this->evento->fresh())];
    }

    public function test_senza_scelte_si_prenota_come_prima(): void
    {
        $this->assertFalse($this->evento->chiedeDati());
        $this->actingAs($this->account, 'account')->get($this->sito('/partecipanti?posti=1'))->assertRedirect($this->sito());
        $this->post($this->sito('/prenota'), ['posti' => 1])->assertSessionHasNoErrors();
        $prenotazione = Prenotazione::allTenants()->sole();
        $this->assertSame([null, null, 0], [$prenotazione->telefono, $prenotazione->presa_visione, PrenotazionePartecipante::allTenants()->count()]);
    }

    public function test_dalla_scelta_dei_posti_ai_dati_e_alla_prenotazione(): void
    {
        $this->chiedi(self::TUTTO + ['documento_id' => $this->regolamento()]);
        $this->actingAs($this->account, 'account')->get($this->sito())->assertOk()->assertSee('ti chiederemo gli ultimi dati');
        $this->post($this->sito('/prenota'), ['posti' => 2])->assertRedirect($this->sito('/partecipanti?posti=2'));
        $this->assertSame(0, Prenotazione::allTenants()->count());

        // Primo posto già scritto con la scheda del socio, il secondo no
        $this->get($this->sito('/partecipanti?posti=2'))->assertOk()->assertSee('value="RSSMRA80A01H501U"', false)->assertSee('value="1980-01-01"', false)
            ->assertSee('value="333 1234567"', false)->assertSee('Regolamento.pdf')->assertSee('porterò gli scarponi')->assertSee('Partecipante 2')->assertDontSee('Partecipante 3')
            // Il browser può proporre i dati di chi prenota solo per il primo
            ->assertSeeInOrder(['name="partecipanti[0][nome]"', 'autocomplete="given-name"', 'autocomplete="family-name"', 'name="partecipanti[0][codice_fiscale]"', 'autocomplete="off"', 'autocomplete="bday"', 'name="partecipanti[1][nome]"', 'autocomplete="off"'], false);
        $this->assertSame(1, substr_count((string) $this->get($this->sito('/partecipanti?posti=2'))->getContent(), 'autocomplete="given-name"'));

        $this->post($this->sito('/prenota'), $this->modulo())->assertSessionHasNoErrors();
        $prenotazione = Prenotazione::allTenants()->sole();
        $this->assertSame([Prenotazione::STATO_CONFERMATA, 2, '333 7654321'], [$prenotazione->stato, $prenotazione->posti, $prenotazione->telefono]);
        $this->assertSame(['Ho letto il regolamento e porterò gli scarponi.', 'Regolamento.pdf'], [$prenotazione->presa_visione['testo'], $prenotazione->presa_visione['documento']]);
        $this->assertSame(64, strlen($prenotazione->presa_visione['impronta']));
        $this->assertNotNull($prenotazione->presaVisioneIl());
        $this->assertSame([['Mario', 'RSSMRA80A01H501U', '1980-01-01'], ['Anna', 'VRDNNA85A41H501M', '1985-01-01']],
            PrenotazionePartecipante::allTenants()->orderBy('posto')->get()->map(fn ($p) => [$p->nome, $p->codice_fiscale, $p->data_nascita->toDateString()])->all());
        $this->get("/a/{$this->associazione->slug}/account/prenotazioni/{$prenotazione->id}")->assertOk()->assertSee('Mario Rossi, Anna Verdi')->assertSee('Condizioni confermate il');
    }

    public function test_dati_mancanti_o_sbagliati_non_prenotano(): void
    {
        $this->chiedi();
        $this->actingAs($this->account, 'account');
        $modulo = $this->modulo();
        $this->post($this->sito('/prenota'), array_diff_key($modulo, ['presa_visione' => 1]))->assertSessionHasErrors('presa_visione');
        $this->post($this->sito('/prenota'), ['telefono' => 'chiamami'] + $modulo)->assertSessionHasErrors('telefono');
        $sbagliato = $modulo;
        $sbagliato['partecipanti'][1] = ['nome' => '', 'codice_fiscale' => 'ABC', 'data_nascita' => OraItaliana::giorno()->addDay()->toDateString()] + $sbagliato['partecipanti'][1];
        $this->post($this->sito('/prenota'), $sbagliato)->assertSessionHasErrors(['partecipanti.1.nome', 'partecipanti.1.codice_fiscale', 'partecipanti.1.data_nascita']);
        // Una persona sola per due posti
        $this->post($this->sito('/prenota'), ['partecipanti' => [$modulo['partecipanti'][0]]] + $modulo)->assertSessionHasErrors('posti');
        // Il testo cambia mentre si compila: va riletto
        $this->evento->update(['dati_partecipanti' => ['presa_visione' => 'Servono anche i ramponi.'] + $this->evento->dati_partecipanti]);
        $this->post($this->sito('/prenota'), $modulo)->assertSessionHasErrors('posti');
        $this->assertSame(0, Prenotazione::allTenants()->count());
        $this->post($this->sito('/prenota'), $this->modulo())->assertSessionHasNoErrors();
        $this->assertSame('Servono anche i ramponi.', Prenotazione::allTenants()->sole()->presa_visione['testo']);
    }

    public function test_il_controllo_vale_anche_fuori_dal_modulo_e_per_la_lista_d_attesa(): void
    {
        $this->chiedi(['raccogli' => '1']);
        $this->evento->update(['capienza' => 1, 'lista_attesa_attiva' => true]);
        $altro = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $dati = fn (string $nome): array => ['partecipanti' => [['nome' => $nome, 'cognome' => 'Bianchi', 'codice_fiscale' => 'NONCHIESTO', 'data_nascita' => null, 'tariffa_id' => null]], 'telefono' => '333', 'versione' => null];
        $servizio = app(PrenotazioneService::class);
        $servizio->crea($this->account, $this->evento, 1, dati: $dati('Luca'));
        try {
            $servizio->crea($altro, $this->evento, 1);
            $this->fail('Prenotazione senza dati.');
        } catch (PrenotazioneException $e) {
            $this->assertStringContainsString('servono i dati di chi partecipa', $e->getMessage());
        }
        $inCoda = $servizio->crea($altro, $this->evento, 1, dati: $dati('Sara'));
        $this->assertSame(Prenotazione::STATO_LISTA_ATTESA, $inCoda->stato);
        $this->assertSame('Sara', $inCoda->partecipanti()->sole()->nome);
        // Ciò che l'evento non chiede non si salva
        $this->assertSame([null, null], [$inCoda->fresh()->telefono, $inCoda->partecipanti()->sole()->codice_fiscale]);
    }

    public function test_contatto_di_emergenza_facoltativo_ma_intero(): void
    {
        $this->chiedi(['raccogli' => '1', 'contatto_emergenza' => '1']);
        $this->actingAs($this->account, 'account')->get($this->sito('/partecipanti?posti=2'))->assertOk()
            ->assertSee('name="partecipanti[1][emergenza_telefono]"', false)->assertSee('si cancellano 7 giorni dopo');
        $modulo = $this->modulo();
        $modulo['partecipanti'][0] += ['emergenza_nome' => 'Lucia, sorella', 'emergenza_telefono' => ''];
        $modulo['partecipanti'][1] += ['emergenza_nome' => '', 'emergenza_telefono' => '333 5556667'];
        $this->post($this->sito('/prenota'), $modulo)->assertSessionHasErrors(['partecipanti.0.emergenza_telefono', 'partecipanti.1.emergenza_nome']);
        $modulo['partecipanti'][0]['emergenza_telefono'] = 'chiamala';
        $this->post($this->sito('/prenota'), $modulo)->assertSessionHasErrors('partecipanti.0.emergenza_telefono');
        $this->assertSame(0, Prenotazione::allTenants()->count());

        // Uno lo indica, l'altro no
        $modulo['partecipanti'][0]['emergenza_telefono'] = '+39 333 1112223';
        $modulo['partecipanti'][1]['emergenza_telefono'] = '';
        $this->post($this->sito('/prenota'), $modulo)->assertSessionHasNoErrors();
        $this->assertSame(['Lucia, sorella: +39 333 1112223', null], Prenotazione::allTenants()->sole()->partecipanti->map->contattoEmergenza()->all());
        $this->assertStringContainsString('+39 333 1112223', (string) json_encode(app(DatiPersonali::class)->account($this->account)));
        $this->get("/a/{$this->associazione->slug}/account/privacy/export")->assertOk()->assertJsonPath('prenotazioni.0.partecipanti.0.emergenza_nome', 'Lucia, sorella');
    }

    public function test_senza_la_scelta_il_contatto_di_emergenza_non_si_chiede_e_non_si_salva(): void
    {
        // Da solo non vale: serve anche il nome di chi partecipa
        $this->chiedi(['contatto_emergenza' => '1']);
        $this->assertFalse($this->evento->datiPartecipanti()['contatto_emergenza']);
        $this->assertFalse($this->evento->chiedeDati());

        $this->chiedi(['raccogli' => '1']);
        $this->actingAs($this->account, 'account')->get($this->sito('/partecipanti?posti=1'))->assertOk()->assertDontSee('emergenza');
        $modulo = $this->modulo(1);
        $modulo['partecipanti'][0] += ['emergenza_nome' => 'Lucia', 'emergenza_telefono' => '3331112223'];
        $this->post($this->sito('/prenota'), $modulo)->assertSessionHasNoErrors();
        $this->assertNull(PrenotazionePartecipante::allTenants()->sole()->emergenza_nome);
    }

    public function test_i_contatti_di_emergenza_si_cancellano_una_settimana_dopo(): void
    {
        $crea = function (array $evento, string $stato = Prenotazione::STATO_CONFERMATA): PrenotazionePartecipante {
            $evento = Evento::factory()->create($evento + ['associazione_id' => $this->associazione->id, 'data_fine' => null]);
            $prenotazione = Prenotazione::factory()->create(['evento_id' => $evento->id, 'associazione_id' => $this->associazione->id, 'account_id' => $this->account->id, 'stato' => $stato]);

            return $prenotazione->partecipanti()->create(['associazione_id' => $this->associazione->id, 'posto' => 1, 'nome' => 'Zoe', 'cognome' => 'Bianchi', 'codice_fiscale' => 'BNCZOE10E41H501A', 'emergenza_nome' => 'Lucia', 'emergenza_telefono' => '3335556667']);
        };
        $vecchio = $crea(['data_evento' => now()->subDays(9)]);
        $cestinato = $crea(['data_evento' => now()->subDays(9), 'deleted_at' => now()]);
        $annullata = $crea(['data_evento' => now()->addWeek()], Prenotazione::STATO_ANNULLATA);
        // Cominciato da molto, ma finito da poco
        $lungo = $crea(['data_evento' => now()->subDays(12), 'data_fine' => now()->subDays(5)]);
        $futuro = $crea(['data_evento' => now()->addWeek()]);
        // Un pagamento in ritardo può ancora riconfermarla
        $scaduta = $crea(['data_evento' => now()->addWeek()], Prenotazione::STATO_SCADUTA);

        $this->artisan('emergenza:pulisci')->expectsOutput('Contatti di emergenza cancellati: 3')->assertSuccessful();
        foreach ([$vecchio, $cestinato, $annullata] as $tolto) {
            $tolto->refresh();
            $this->assertSame([null, null, 'BNCZOE10E41H501A'], [$tolto->emergenza_nome, $tolto->emergenza_telefono, $tolto->codice_fiscale]);
        }
        $this->assertSame(['Lucia: 3335556667', 'Lucia: 3335556667'], [$lungo->refresh()->contattoEmergenza(), $futuro->refresh()->contattoEmergenza()]);
        $this->assertSame('Lucia: 3335556667', $scaduta->refresh()->contattoEmergenza());
        $this->artisan('emergenza:pulisci')->expectsOutput('Contatti di emergenza cancellati: 0');
        // Passata la settimana dall'evento va via anche questa
        $this->travel(15)->days();
        $this->artisan('emergenza:pulisci')->expectsOutput('Contatti di emergenza cancellati: 3');
        $this->assertNull($scaduta->refresh()->contattoEmergenza());
    }

    public function test_ogni_posto_ricorda_la_sua_tariffa(): void
    {
        $this->chiedi(['raccogli' => '1']);
        $tariffa = fn (string $nome, float $prezzo, bool $extra = false) => $this->evento->tariffe()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'prezzo' => $prezzo, 'extra' => $extra]);
        [$socio, $esterno, $pranzo] = [$tariffa('Socio', 0), $tariffa('Non socio con assicurazione', 8), $tariffa('Pranzo', 12, true)];
        $scelte = [$socio->id => 1, $esterno->id => 1, $pranzo->id => 1];
        $this->actingAs($this->account, 'account')->get($this->sito('/partecipanti?'.http_build_query(['tariffe' => $scelte])))->assertOk()
            ->assertSee('Partecipante 1, Non socio con assicurazione')->assertSee('Partecipante 2, Socio')->assertDontSee('Partecipante 3');
        $persona = fn (string $nome, string $id): array => ['nome' => $nome, 'cognome' => 'Neri', 'tariffa_id' => $id];
        // Due posti «Socio» al posto di uno per tariffa: non torna con ciò che si paga
        $this->post($this->sito('/prenota'), ['dati' => '1', 'tariffe' => $scelte, 'partecipanti' => [$persona('Ugo', $socio->id), $persona('Ida', $socio->id)]])->assertSessionHasErrors('posti');
        $this->post($this->sito('/prenota'), ['dati' => '1', 'tariffe' => $scelte, 'partecipanti' => [$persona('Ugo', $esterno->id), $persona('Ida', $socio->id)]])->assertSessionHasNoErrors();
        $this->assertSame(['Ugo' => 'Non socio con assicurazione', 'Ida' => 'Socio'], PrenotazionePartecipante::allTenants()->orderBy('posto')->pluck('tariffa', 'nome')->all());
        // Tariffa scelta male: si torna all'evento
        $this->get($this->sito('/partecipanti?posti=1'))->assertRedirect($this->sito())->assertSessionHasErrors('posti');
    }

    public function test_il_tutore_scrive_i_dati_del_minore(): void
    {
        $this->chiedi();
        $minore = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Gaia', 'cognome' => 'Rossi', 'data_nascita' => OraItaliana::giorno()->subYears(10), 'stato' => Socio::STATO_ATTIVO]);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $this->account->id, 'socio_id' => $minore->id, 'valida_dal' => OraItaliana::giorno()->subDay(), 'verificata_at' => now()]);
        $base = "/a/{$this->associazione->slug}/account/tutele/{$tutela->id}/eventi/{$this->evento->id}";
        $this->actingAs($this->account, 'account')->post($base.'/prenota')->assertRedirect($base.'/partecipanti?posti=1');
        $this->get($base.'/partecipanti?posti=1')->assertOk()->assertSee('value="Gaia"', false)->assertDontSee('value="Mario"', false);
        $modulo = $this->modulo(1);
        $modulo['partecipanti'][0]['nome'] = 'Gaia';
        $this->post($base.'/prenota', $modulo)->assertSessionHasNoErrors();
        $this->assertSame($minore->id, Prenotazione::allTenants()->sole()->socio_tutelato_id);
        $this->assertSame('Gaia', PrenotazionePartecipante::allTenants()->sole()->nome);
    }

    public function test_pagina_della_segreteria_ed_esportazione(): void
    {
        $this->segreteria()->put(route('eventi.dati-partecipanti.update', $this->evento), ['documento_id' => $this->regolamento()])->assertSessionHasErrors('presa_visione');
        $this->put(route('eventi.dati-partecipanti.update', $this->evento), ['presa_visione' => 'Ok', 'documento_id' => 999999])->assertSessionHasErrors('documento_id');
        $this->chiedi();
        $this->actingAs($this->account, 'account')->post($this->sito('/prenota'), $this->modulo())->assertSessionHasNoErrors();

        $this->segreteria()->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertSee('Verdi Anna')->assertSee('VRDNNA85A41H501M')->assertSee('333 7654321');
        $this->get(route('eventi.index'))->assertOk()->assertSee(route('eventi.dati-partecipanti.show', $this->evento), false);
        $this->get(route('eventi.prenotazioni.index', $this->evento))->assertOk()->assertSee('Dati dei partecipanti')->assertDontSee('VRDNNA85A41H501M');
        $csv = $this->get(route('eventi.dati-partecipanti.export', $this->evento))->assertOk()->streamedContent();
        $this->assertStringContainsString('Verdi;Anna;VRDNNA85A41H501M;01/01/1985', $csv);
        Prenotazione::allTenants()->update(['stato' => Prenotazione::STATO_ANNULLATA]);
        $this->assertStringNotContainsString('Verdi', $this->get(route('eventi.dati-partecipanti.export', $this->evento))->streamedContent());
    }

    public function test_chi_vede_soltanto_gli_eventi_non_vede_i_dati(): void
    {
        $revisore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $revisore->syncRoles(['revisore']);
        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        foreach ([[$revisore, $this->associazione, 403], [$estraneo, $altra, 404]] as [$utente, $associazione, $stato]) {
            $this->actingAs($utente, 'web')->withSession(['associazione_id' => $associazione->id]);
            $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertStatus($stato);
            $this->get(route('eventi.dati-partecipanti.export', $this->evento))->assertStatus($stato);
            $this->put(route('eventi.dati-partecipanti.update', $this->evento), self::TUTTO)->assertStatus($stato);
            $this->post(route('eventi.dati-partecipanti.copia', $this->evento))->assertStatus($stato);
        }
        $this->assertFalse($this->evento->fresh()->chiedeDati());
    }

    public function test_copia_sulle_altre_date_con_il_regolamento(): void
    {
        $serie = (string) str()->uuid();
        $this->evento->update(['serie_id' => $serie]);
        $data = fn (int $giorni) => Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'serie_id' => $serie, 'data_evento' => now()->addDays($giorni)]);
        [$futura, $passata] = [$data(14), $data(-7)];
        $documento = $this->regolamento();
        $this->chiedi(self::TUTTO + ['documento_id' => $documento]);
        foreach ([1, 2] as $volta) {
            $this->post(route('eventi.dati-partecipanti.copia', $this->evento))->assertSessionHas('success');
            $copia = $futura->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI)->sole();
        }
        $this->assertNotSame($documento, $copia->id);
        $this->assertSame([$copia->id, true, self::TUTTO['presa_visione']], [$futura->fresh()->regolamento()?->id, $futura->fresh()->datiPartecipanti()['data_nascita'], $futura->fresh()->datiPartecipanti()['presa_visione']]);
        $this->assertFalse($passata->fresh()->chiedeDati());

        // Il documento da leggere non si elimina finché serve
        $this->delete(route('eventi.documenti.destroy', [$this->evento, $documento]))->assertSessionHas('error');
        $this->assertNotNull($this->evento->fresh()->regolamento());
        $this->chiedi(['raccogli' => '1']);
        $this->delete(route('eventi.documenti.destroy', [$this->evento, $documento]))->assertSessionHas('success');
    }

    public function test_la_copia_non_si_ferma_a_meta_e_riconosce_l_originale(): void
    {
        $serie = (string) str()->uuid();
        $this->evento->update(['serie_id' => $serie]);
        [$seconda, $terza] = array_map(fn (int $giorni) => Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'serie_id' => $serie, 'data_evento' => now()->addDays($giorni)]), [14, 21]);
        $this->chiedi(self::TUTTO + ['documento_id' => $this->regolamento()]);
        foreach (range(1, Evento::DOCUMENTI_MAX) as $i) {
            $terza->addMediaFromString('%PDF-1.4 altro '.$i)->usingFileName("altro$i.pdf")->toMediaCollection(Evento::COLLEZIONE_DOCUMENTI);
        }

        // Una data piena: non cambia nemmeno quella prima
        $this->post(route('eventi.dati-partecipanti.copia', $this->evento))
            ->assertSessionHas('error', fn (string $e): bool => str_contains($e, 'Nessuna data è stata cambiata') && str_contains($e, $terza->data_evento->format('d/m/Y')));
        $this->assertFalse($seconda->fresh()->chiedeDati());
        $this->assertCount(0, $seconda->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI));

        $terza->getMedia(Evento::COLLEZIONE_DOCUMENTI)->last()->delete();
        $this->post(route('eventi.dati-partecipanti.copia', $this->evento))->assertSessionHas('success');
        // Copiando da una data che ha ricevuto la copia, l'originale basta
        $this->post(route('eventi.dati-partecipanti.copia', $seconda))->assertSessionHas('success');
        $this->assertSame($this->evento->fresh()->regolamento()?->id, $this->evento->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI)->sole()->id);
        $this->assertCount(Evento::DOCUMENTI_MAX, $terza->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI));
    }

    public function test_se_il_file_da_leggere_non_c_e_piu_si_dice_e_non_si_prenota(): void
    {
        $this->chiedi(self::TUTTO + ['documento_id' => $this->regolamento()]);
        $modulo = $this->modulo();
        $regolamento = $this->evento->regolamento();
        $this->assertFalse(app(DatiPartecipanti::class)->documentoPerso($this->evento));
        $this->segreteria()->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertDontSee("non c'è più", false);
        Storage::disk($regolamento->disk)->delete($regolamento->getPathRelativeToRoot());

        $this->assertTrue(app(DatiPartecipanti::class)->documentoPerso($this->evento));
        $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertSee("Il file del documento da leggere non c'è più", false);
        $this->evento->update(['serie_id' => (string) str()->uuid()]);
        $this->post(route('eventi.dati-partecipanti.copia', $this->evento))->assertSessionHas('error');
        $avviso = 'Il documento da leggere prima di prenotare non si apre: avvisa l\'associazione.';
        $this->actingAs($this->account, 'account')->get($this->sito('/partecipanti?posti=2'))->assertRedirect($this->sito())->assertSessionHasErrors(['posti' => $avviso]);
        $this->post($this->sito('/prenota'), $modulo)->assertSessionHasErrors(['posti' => $avviso]);
        $this->assertSame(0, Prenotazione::allTenants()->count());

        // Anche se non c'è più nemmeno la riga; scegliendo di nuovo si riparte
        $regolamento->delete();
        $this->assertTrue(app(DatiPartecipanti::class)->documentoPerso($this->evento->fresh()));
        $this->chiedi();
        $this->assertFalse(app(DatiPartecipanti::class)->documentoPerso($this->evento->fresh()));
    }

    public function test_dopo_un_errore_le_caselle_tolte_restano_tolte(): void
    {
        $this->chiedi();
        $pagina = route('eventi.dati-partecipanti.show', $this->evento);
        $documento = $this->regolamento();
        $casella = fn (string $campo): string => 'id="'.$campo.'" name="'.$campo.'" value="1" checked';
        $this->get($pagina)->assertSee($casella('codice_fiscale'), false)->assertSee($casella('telefono'), false);
        $this->from($pagina)->followingRedirects()->put(route('eventi.dati-partecipanti.update', $this->evento), ['raccogli' => '1', 'codice_fiscale' => '0', 'data_nascita' => '0', 'telefono' => '0', 'presa_visione' => '', 'documento_id' => $documento])
            ->assertSee($casella('raccogli'), false)->assertDontSee($casella('codice_fiscale'), false)->assertDontSee($casella('data_nascita'), false)->assertDontSee($casella('telefono'), false);
        $this->assertTrue($this->evento->fresh()->datiPartecipanti()['codice_fiscale']);
        $this->chiedi(['raccogli' => '1', 'codice_fiscale' => '0', 'telefono' => '0']);
        $this->assertSame([true, false, false], [$this->evento->datiPartecipanti()['raccogli'], $this->evento->datiPartecipanti()['codice_fiscale'], $this->evento->datiPartecipanti()['telefono']]);
    }

    public function test_conservazione_dopo_l_evento(): void
    {
        $this->chiedi();
        $this->assertSame(24, RegolaConservazione::allTenants()->where('categoria', 'partecipanti_eventi')->sole()->mesi);
        RegolaConservazione::allTenants()->update(['mesi' => 6]);
        $this->chiedi();
        $this->assertSame(6, RegolaConservazione::allTenants()->sole()->mesi);
        $this->actingAs($this->account, 'account')->post($this->sito('/prenota'), $this->modulo())->assertSessionHasNoErrors();

        $servizio = app(Conservazione::class);
        $this->travelTo($this->evento->data_evento->copy()->addMonths(6)->subDay());
        $this->assertSame(0, $servizio->anteprima($this->associazione->id)['partecipanti_eventi']['totale']);
        $this->travelTo($this->evento->data_evento->copy()->addMonths(6)->addDays(2));
        $anteprima = $servizio->anteprima($this->associazione->id);
        $this->assertSame('Uscita al rifugio', $anteprima['partecipanti_eventi']['righe'][0]['nome']);
        $this->assertSame(1, $servizio->applica($this->associazione->id, $anteprima)['partecipanti_eventi']);
        $prenotazione = Prenotazione::allTenants()->sole();
        $this->assertSame([0, null, 2], [PrenotazionePartecipante::allTenants()->count(), $prenotazione->telefono, $prenotazione->posti]);
        $this->assertNotNull($prenotazione->presa_visione);
        $this->assertSame(0, $servizio->anteprima($this->associazione->id)['partecipanti_eventi']['totale']);
    }

    public function test_dati_personali_e_cancellazione(): void
    {
        $this->chiedi();
        $prenota = function (): void {
            $this->actingAs($this->account, 'account')->post($this->sito('/prenota'), $this->modulo())->assertSessionHasNoErrors();
        };
        $prenota();
        $archivio = (string) json_encode(app(DatiPersonali::class)->account($this->account));
        $this->assertStringContainsString('VRDNNA85A41H501M', $archivio);
        $this->get("/a/{$this->associazione->slug}/account/privacy/export")->assertOk()
            ->assertJsonPath('prenotazioni.0.partecipanti.1.data_nascita', '1985-01-01')->assertJsonPath('prenotazioni.0.telefono', '333 7654321');

        app(AnonimizzaSocio::class)->riduci($this->socio);
        $this->assertSame([0, null], [PrenotazionePartecipante::allTenants()->count(), Prenotazione::allTenants()->sole()->telefono]);

        Prenotazione::allTenants()->delete();
        $prenota();
        $this->assertSame(2, PrenotazionePartecipante::allTenants()->count());
        $this->account->fresh()->anonimizza();
        $this->assertSame([0, null], [PrenotazionePartecipante::allTenants()->count(), Prenotazione::allTenants()->sole()->telefono]);
    }

    public function test_il_tutore_torna_alla_scelta_se_i_dati_non_servono_o_i_posti_non_vanno(): void
    {
        $minore = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_nascita' => OraItaliana::giorno()->subYears(10), 'stato' => Socio::STATO_ATTIVO]);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $this->account->id, 'socio_id' => $minore->id, 'valida_dal' => OraItaliana::giorno()->subDay(), 'verificata_at' => now()]);
        $elenco = route('pubblico.account.tutele.prenotazioni', [$this->associazione->slug, $tutela]);
        $pagina = "/a/{$this->associazione->slug}/account/tutele/{$tutela->id}/eventi/{$this->evento->id}/partecipanti";
        $this->actingAs($this->account, 'account')->get($pagina)->assertRedirect($elenco);

        $this->chiedi();
        $tariffa = $this->evento->tariffe()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Bambini', 'prezzo' => 0]);
        $this->actingAs($this->account, 'account')->get($pagina.'?'.http_build_query(['tariffe' => [$tariffa->id => 2]]))->assertRedirect($elenco)->assertSessionHasErrors('evento');
        $this->get($pagina.'?'.http_build_query(['tariffe' => [$tariffa->id => 1]]))->assertOk();
    }

    public function test_per_un_minore_si_prenota_un_posto_solo_e_finche_la_tutela_vale(): void
    {
        $minore = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_nascita' => OraItaliana::giorno()->subYears(10), 'stato' => Socio::STATO_ATTIVO]);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $this->account->id, 'socio_id' => $minore->id, 'valida_dal' => OraItaliana::giorno()->subDay(), 'verificata_at' => now()]);
        $rifiutata = function (int $posti) use ($tutela): void {
            try {
                app(PrenotazioneService::class)->crea($this->account, $this->evento, $posti, $tutela);
                $this->fail('Prenotato');
            } catch (PrenotazioneException $e) {
                $this->assertSame(PrenotazioneException::nonAutorizzato()->getMessage(), $e->getMessage());
            }
        };
        $rifiutata(2);
        $minore->update(['stato' => Socio::STATO_SOSPESO]);
        $rifiutata(1);
        $minore->update(['stato' => Socio::STATO_ATTIVO]);
        $tutela->forceFill(['revocata_at' => now()])->save();
        $rifiutata(1);
        $this->assertSame(0, Prenotazione::allTenants()->count());
        $tutela->forceFill(['revocata_at' => null])->save();
        $this->assertSame($minore->id, app(PrenotazioneService::class)->crea($this->account, $this->evento, 1, $tutela)->socio_tutelato_id);
    }

    public function test_chi_ha_prenotato_prima_delle_scelte_resta_nel_file_con_una_riga_vuota(): void
    {
        $this->actingAs($this->account, 'account')->post($this->sito('/prenota'), ['posti' => 2])->assertSessionHasNoErrors();
        $this->chiedi();
        $righe = explode("\n", trim($this->segreteria()->get(route('eventi.dati-partecipanti.export', $this->evento))->assertOk()->streamedContent()));
        $this->assertCount(2, $righe);
        $this->assertStringStartsWith(Prenotazione::allTenants()->sole()->codice.';', $righe[1]);
        $this->assertStringContainsString(';;;;;', $righe[1]);
    }

    public function test_senza_il_file_da_leggere_la_versione_non_si_calcola(): void
    {
        $this->chiedi(['documento_id' => $this->regolamento()] + self::TUTTO);
        $documento = $this->evento->fresh()->regolamento();
        $this->assertNotSame('', app(DatiPartecipanti::class)->versione($this->evento->fresh()));
        Storage::disk($documento->disk)->delete($documento->getPathRelativeToRoot());
        $this->expectExceptionObject(PrenotazioneException::documentoMancante());
        app(DatiPartecipanti::class)->versione($this->evento->fresh());
    }

    public function test_nella_scheda_del_socio_l_account_non_ripete_l_intestazione(): void
    {
        $dati = app(DatiPersonali::class);
        $this->assertArrayHasKey('esportato_at', $dati->account($this->account));
        $this->assertArrayNotHasKey('esportato_at', $dati->account($this->account, conIntestazione: false));
        $this->assertStringContainsString($this->account->email, (string) json_encode($dati->account($this->account, conIntestazione: false)));
    }

    public function test_una_riga_cambiata_dopo_l_anteprima_non_si_riduce(): void
    {
        $this->chiedi();
        $this->actingAs($this->account, 'account')->post($this->sito('/prenota'), $this->modulo())->assertSessionHasNoErrors();
        RegolaConservazione::query()->withoutGlobalScopes()->updateOrCreate(['associazione_id' => $this->associazione->id, 'categoria' => 'partecipanti_eventi'], ['mesi' => 1]);
        $this->travelTo(now()->addMonths(3));
        $conservazione = app(Conservazione::class);
        $anteprima = $conservazione->anteprima($this->associazione->id);
        $this->assertSame(1, $anteprima['partecipanti_eventi']['totale']);
        // Nel frattempo l'evento viene rimandato
        $this->evento->forceFill(['data_evento' => now()->addMonth()])->save();
        $this->assertSame(['partecipanti_eventi' => 0], $conservazione->applica($this->associazione->id, $anteprima));
        $this->assertSame(2, PrenotazionePartecipante::allTenants()->count());
    }

    public function test_si_chiede_solo_cio_che_l_evento_vuole_e_tutto_e_obbligatorio(): void
    {
        $senza = function (string $campo): array {
            $modulo = $this->modulo();
            unset($modulo['partecipanti'][1][$campo]);

            return $modulo;
        };
        foreach (['codice_fiscale' => 'data_nascita', 'data_nascita' => 'codice_fiscale'] as $chiesto => $altro) {
            $this->chiedi(array_diff_key(self::TUTTO, [$altro => 1]));
            $this->actingAs($this->account, 'account');
            foreach (['nome', 'cognome', $chiesto] as $campo) {
                $this->post($this->sito('/prenota'), $senza($campo))->assertSessionHasErrors("partecipanti.1.{$campo}");
            }
            $this->post($this->sito('/prenota'), $senza($altro))->assertSessionHasNoErrors();
            $prenotazione = Prenotazione::allTenants()->sole();
            // I posti sono numerati da uno, e il dato non chiesto non si salva nemmeno se il modulo lo manda
            $this->assertSame([[1, true, true], [2, true, true]], $prenotazione->partecipanti()->withoutGlobalScopes()->orderBy('posto')->get()
                ->map(fn (PrenotazionePartecipante $p): array => [$p->posto, $p->{$chiesto} !== null, $p->{$altro} === null])->all());
            $prenotazione->partecipanti()->withoutGlobalScopes()->delete();
            $prenotazione->delete();
        }
        $this->chiedi();
        $this->actingAs($this->account, 'account')->post($this->sito('/prenota'), ['partecipanti' => []] + $this->modulo())->assertSessionHasErrors();
        $this->post($this->sito('/prenota'), array_diff_key($this->modulo(), ['telefono' => 1]))->assertSessionHasErrors('telefono');
        $this->assertSame(0, Prenotazione::allTenants()->count());
    }

    public function test_il_file_dei_partecipanti_riga_per_riga(): void
    {
        $this->evento->update(['titolo' => 'Uscita al rifugio']);
        $this->chiedi(self::TUTTO + ['documento_id' => $this->regolamento()]);
        $this->travelTo(now()->startOfMinute());
        $this->actingAs($this->account, 'account')->post($this->sito('/prenota'), $this->modulo())->assertSessionHasNoErrors();
        $prenotazione = Prenotazione::allTenants()->sole();
        $letta = $prenotazione->presaVisioneIl().' (Regolamento.pdf)';
        $file = fn (): TestResponse => $this->segreteria()->get(route('eventi.dati-partecipanti.export', $this->evento))->assertOk();
        $righe = fn (): array => array_map(fn (string $r): array => str_getcsv($r, ';', '"', ''), explode("\n", trim(substr($file()->streamedContent(), 3))));

        $file()->assertDownload('partecipanti-uscita-al-rifugio.csv');
        $this->assertStringStartsWith("\xEF\xBB\xBFPrenotazione;", $file()->streamedContent());
        $riga = fn (string $stato, array $persona, string $email): array => [$prenotazione->codice, $stato, ...$persona, '', '333 7654321', $letta, $email, $persona[0] === 'Rossi' ? 'Socio senza tessera valida' : 'Esterno'];
        [$mario, $anna] = [['Rossi', 'Mario', 'RSSMRA80A01H501U', '01/01/1980'], ['Verdi', 'Anna', 'VRDNNA85A41H501M', '01/01/1985']];
        $testata = ['Prenotazione', 'Stato', 'Cognome', 'Nome', 'Codice fiscale', 'Data di nascita', 'Tariffa', 'Telefono', 'Presa visione', 'Email di chi ha prenotato', 'Posizione'];
        $this->assertSame([$testata, $riga('confermata', $mario, $this->account->email), $riga('confermata', $anna, $this->account->email)], $righe());
        $this->assertSame(2, Activity::query()->where('event', 'esportato')->where('description', 'Dati dei partecipanti')->latest('id')->firstOrFail()->properties['righe']);

        // La lista d'attesa c'è, chi ha lasciato scadere no; di un account eliminato non si dà l'email
        Prenotazione::allTenants()->update(['stato' => Prenotazione::STATO_LISTA_ATTESA]);
        $this->account->delete();
        $this->assertSame([$testata, $riga('lista_attesa', $mario, ''), $riga('lista_attesa', $anna, '')], $righe());
        Prenotazione::allTenants()->update(['stato' => Prenotazione::STATO_SCADUTA]);
        $this->assertSame([$testata], $righe());
    }

    public function test_messaggi_e_regola_di_conservazione_secondo_le_scelte(): void
    {
        $salva = fn (array $scelte) => $this->segreteria()->put(route('eventi.dati-partecipanti.update', $this->evento), $scelte)->assertSessionHasNoErrors();
        $pagina = 'Salvato: chi prenota trova una pagina in più, prima di confermare.';
        // Senza dati personali non serve una regola
        $salva([])->assertSessionHas('success', 'Salvato: chi prenota non deve scrivere altro.');
        $salva(['presa_visione' => 'Porto gli scarponi.'])->assertSessionHas('success', $pagina);
        $this->assertSame(0, RegolaConservazione::allTenants()->count());
        // Basta il telefono, e lo si dice una volta sola
        $salva(['telefono' => '1'])->assertSessionHas('success', $pagina.' I dati si potranno cancellare 24 mesi dopo l\'evento: il tempo si cambia in «Conservazione dei dati».');
        $this->assertSame([$this->associazione->id, 24], [RegolaConservazione::allTenants()->sole()->associazione_id, RegolaConservazione::allTenants()->sole()->mesi]);
        $salva(['raccogli' => '1'])->assertSessionHas('success', $pagina);
    }

    public function test_si_copia_solo_in_una_serie_e_solo_sulle_date_che_si_possono_cambiare(): void
    {
        $this->segreteria()->post(route('eventi.dati-partecipanti.copia', $this->evento))->assertNotFound();
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $serie = (string) str()->uuid();
        $this->evento->update(['serie_id' => $serie, 'sede_id' => $sede->id]);
        $this->chiedi();
        // Una data di tutta l'associazione: chi segue solo la sede di Vicenza non la può cambiare
        $generale = Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'serie_id' => $serie, 'sede_id' => null, 'data_evento' => now()->addDays(14)]);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $operatore->givePermissionTo(['eventi.view', 'eventi.update']);
        $operatore->sedi()->attach($sede->id);
        $this->segreteria($operatore)->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertViewHas('altreDate', 1);
        $this->post(route('eventi.dati-partecipanti.copia', $this->evento))->assertForbidden();
        $this->assertFalse($generale->fresh()->chiedeDati());

        $this->segreteria()->post(route('eventi.dati-partecipanti.copia', $this->evento))->assertSessionHas('success', 'Copiato sulle altre date: 1.');
        $this->assertTrue($generale->fresh()->chiedeDati());
    }
}
