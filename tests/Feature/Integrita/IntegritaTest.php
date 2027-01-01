<?php

namespace Tests\Feature\Integrita;

use App\Health\IntegritaDatiCheck;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Integrita\IntegritaService;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Health\Enums\Status;
use Tests\TestCase;

/**
 * Issue #67: controllo unificato dell'integrità dei dati.
 */
class IntegritaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private IntegritaService $servizio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $this->servizio = app(IntegritaService::class);
    }

    private function conteggio(string $codice, ?string $associazioneId = null): int
    {
        return $this->servizio->rileva($associazioneId ?? $this->associazione->id)[$codice]['conteggio'];
    }

    private function comeAdmin(): self
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    public function test_prenotazione_su_evento_eliminato_rilevata_e_riparata(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $prenotazione = Prenotazione::factory()->create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $evento->id,
            'stato' => Prenotazione::STATO_CONFERMATA,
        ]);
        $this->assertSame(0, $this->conteggio('prenotazioni-evento-eliminato'));

        $evento->delete();
        $this->assertSame(1, $this->conteggio('prenotazioni-evento-eliminato'));

        $this->comeAdmin()->get(route('integrita.index'))
            ->assertOk()
            ->assertSee('data-conteggio="1"', false)
            ->assertSee('Ripara');

        $this->comeAdmin()->post(route('integrita.ripara'), ['codice' => 'prenotazioni-evento-eliminato'])
            ->assertRedirect(route('integrita.index'))
            ->assertSessionHas('success');

        $this->assertSame(Prenotazione::STATO_ANNULLATA, DB::table('prenotazioni')->where('id', $prenotazione->id)->value('stato'));
        $this->assertSame(0, $this->conteggio('prenotazioni-evento-eliminato'));
    }

    public function test_quote_doppie_riparate_solo_se_copie_da_pagare_con_stesso_importo(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $base = ['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2026, 'tipo' => 'Tesseramento', 'importo' => 30];
        Quota::factory()->create($base + ['data_pagamento' => '2026-01-10', 'metodo_pagamento' => 'contanti']);
        $copia = Quota::factory()->create($base);
        $this->assertSame(1, $this->conteggio('quote-doppie'));

        $this->assertSame(1, $this->servizio->ripara('quote-doppie', $this->associazione->id));
        $this->assertNull(Quota::allTenants()->find($copia->id));
        $this->assertSame(0, $this->conteggio('quote-doppie'));

        // Importo diverso: resta da guardare a mano
        Quota::factory()->create(array_merge($base, ['importo' => 45]));
        $this->assertSame(0, $this->servizio->ripara('quote-doppie', $this->associazione->id));
        $this->assertSame(1, $this->conteggio('quote-doppie'));
    }

    public function test_tessere_di_soci_nel_cestino_non_riparabili(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'stato' => Tessera::STATO_ATTIVA]);
        $this->assertSame(0, $this->conteggio('tessere-senza-socio'));

        $socio->delete();
        $this->assertSame(1, $this->conteggio('tessere-senza-socio'));

        $this->comeAdmin()->get(route('integrita.index'))
            ->assertOk()
            ->assertSee('Ripristina il socio dal cestino');
        $this->comeAdmin()->post(route('integrita.ripara'), ['codice' => 'tessere-senza-socio'])
            ->assertSessionHas('error');
    }

    public function test_tessere_doppie_rimandano_alla_pagina_tessere(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $anno = (int) OraItaliana::oggi()->year;
        // La tabella può avere il vincolo socio/anno: si inserisce la copia
        // solo se il database lo permette, come le tessere legacy
        Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno_validita' => $anno, 'stato' => Tessera::STATO_ATTIVA]);

        try {
            Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno_validita' => $anno, 'stato' => Tessera::STATO_ATTIVA]);
        } catch (\Throwable) {
            $this->markTestSkipped('Il vincolo socio/anno impedisce di creare il doppione.');
        }

        $this->assertSame(1, $this->conteggio('tessere-doppie'));
        $this->assertFalse($this->servizio->rileva($this->associazione->id)['tessere-doppie']['riparabile']);
    }

    public function test_movimento_con_origine_inesistente(): void
    {
        DB::table('movimenti')->insert([
            'id' => (string) Str::uuid(),
            'associazione_id' => $this->associazione->id,
            'tipo' => 'entrata',
            'importo' => 20,
            'data' => '2026-03-01',
            'descrizione' => 'Quota 2026',
            'origine_type' => (new Quota)->getMorphClass(),
            'origine_id' => (string) Str::uuid(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(1, $this->conteggio('movimenti-senza-origine'));
    }

    public function test_posti_oltre_capienza_rilevati_e_non_riparabili(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'capienza' => 2]);
        $base = ['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'stato' => Prenotazione::STATO_CONFERMATA];
        Prenotazione::factory()->create($base + ['posti' => 2]);
        $this->assertSame(0, $this->conteggio('posti-oltre-capienza'));

        // Pagamento arrivato dopo la scadenza: riconfermata anche se pieno
        Prenotazione::factory()->create($base + ['posti' => 1]);
        $esito = $this->servizio->rileva($this->associazione->id)['posti-oltre-capienza'];
        $this->assertSame(1, $esito['conteggio']);
        $this->assertStringContainsString('3 posti occupati su 2', $esito['esempi'][0]);
        $this->assertFalse($esito['riparabile']);

        // Gli eventi già passati non contano più
        $evento->forceFill(['data_evento' => now()->subDay()])->save();
        $this->assertSame(0, $this->conteggio('posti-oltre-capienza'));
    }

    public function test_lista_attesa_con_posti_liberi_rilevata_e_promossa(): void
    {
        Notification::fake();
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'capienza' => 2, 'lista_attesa_attiva' => true]);
        $base = ['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id];
        Prenotazione::factory()->create($base + ['stato' => Prenotazione::STATO_CONFERMATA, 'posti' => 2]);
        $inAttesa = Prenotazione::factory()->create($base + ['stato' => Prenotazione::STATO_LISTA_ATTESA, 'posti' => 1]);
        $this->assertSame(0, $this->conteggio('lista-attesa-promuovibile'));

        // La capienza sale ma la coda resta ferma
        $evento->forceFill(['capienza' => 3])->save();
        $this->assertSame(1, $this->conteggio('lista-attesa-promuovibile'));

        $this->comeAdmin()->post(route('integrita.ripara'), ['codice' => 'lista-attesa-promuovibile'])
            ->assertRedirect(route('integrita.index'))
            ->assertSessionHas('success', 'Sistemata 1 anomalia.');

        $this->assertSame(Prenotazione::STATO_CONFERMATA, DB::table('prenotazioni')->where('id', $inAttesa->id)->value('stato'));
        $this->assertSame(0, $this->conteggio('lista-attesa-promuovibile'));
    }

    public function test_promozione_fallita_non_invia_notifiche_di_promozioni_annullate(): void
    {
        Notification::fake();
        $inAttesa = [];
        foreach (['2027-01-10', '2027-01-20'] as $data) {
            $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'capienza' => 3, 'lista_attesa_attiva' => true, 'data_evento' => $data]);
            $base = ['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id];
            Prenotazione::factory()->create($base + ['stato' => Prenotazione::STATO_CONFERMATA, 'posti' => 2]);
            $inAttesa[] = Prenotazione::factory()->create($base + ['stato' => Prenotazione::STATO_LISTA_ATTESA, 'posti' => 1]);
        }
        $this->assertSame(2, $this->conteggio('lista-attesa-promuovibile'));

        // La promozione del secondo evento fallisce: la riparazione torna indietro
        $this->app->bind(PrenotazioneService::class, fn () => new class extends PrenotazioneService
        {
            private int $chiamate = 0;

            public function promuoviListaAttesa(string $eventoId): array
            {
                if (++$this->chiamate === 2) {
                    throw new RuntimeException('Promozione fallita');
                }

                return parent::promuoviListaAttesa($eventoId);
            }
        });

        try {
            app(IntegritaService::class)->ripara('lista-attesa-promuovibile', $this->associazione->id);
            $this->fail('La riparazione doveva fallire');
        } catch (RuntimeException) {
        }

        // Il primo evento è tornato in lista d'attesa e nessuno ha ricevuto l'avviso di promozione
        $this->assertSame(Prenotazione::STATO_LISTA_ATTESA, DB::table('prenotazioni')->where('id', $inAttesa[0]->id)->value('stato'));
        Notification::assertNothingSent();
    }

    public function test_lista_attesa_ferma_se_il_primo_non_entra(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'capienza' => 3, 'lista_attesa_attiva' => true]);
        $base = ['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id];
        Prenotazione::factory()->create($base + ['stato' => Prenotazione::STATO_CONFERMATA, 'posti' => 2]);
        // FIFO stretto: il primo chiede 2 posti e ne resta 1, il secondo entrerebbe ma aspetta
        Prenotazione::factory()->create($base + ['stato' => Prenotazione::STATO_LISTA_ATTESA, 'posti' => 2, 'created_at' => now()->subMinutes(5)]);
        Prenotazione::factory()->create($base + ['stato' => Prenotazione::STATO_LISTA_ATTESA, 'posti' => 1]);

        $this->assertSame(0, $this->conteggio('lista-attesa-promuovibile'));
    }

    public function test_file_allegato_mancante_su_disco(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('media_private');

        app(LogoAssociazione::class)->salva($this->associazione, UploadedFile::fake()->image('logo.png', 300, 300));
        $media = $this->associazione->fresh()->getFirstMedia('logo');
        $this->assertNotNull($media);
        $this->assertSame(0, $this->conteggio('file-allegati-mancanti'));

        Storage::disk($media->disk)->delete($media->getPathRelativeToRoot());

        $esito = $this->servizio->rileva($this->associazione->id)['file-allegati-mancanti'];
        $this->assertSame(1, $esito['conteggio']);
        $this->assertStringContainsString($media->file_name, $esito['esempi'][0]);
        $this->assertFalse($esito['riparabile']);

        // Un'altra associazione non lo vede
        $altra = Associazione::factory()->create();
        $this->assertSame(0, $this->conteggio('file-allegati-mancanti', $altra->id));

        $this->comeAdmin()->get(route('integrita.index'))
            ->assertOk()
            ->assertSee('Allegati senza file su disco')
            ->assertSee('Ricarica il file');
    }

    public function test_permessi_e_isolamento_tra_associazioni(): void
    {
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assignRole(Utente::RUOLO_OPERATORE);
        $this->actingAs($operatore)->get(route('integrita.index'))->assertForbidden();
        $this->actingAs($operatore)->post(route('integrita.ripara'), ['codice' => 'quote-doppie'])->assertForbidden();

        // Anomalia in un'altra associazione: non si vede né si ripara da qui
        $altra = Associazione::factory()->create();
        $socio = Socio::factory()->create(['associazione_id' => $altra->id]);
        $base = ['associazione_id' => $altra->id, 'socio_id' => $socio->id, 'anno' => 2026, 'tipo' => 'Tesseramento', 'importo' => 30];
        Quota::factory()->create($base);
        Quota::factory()->create($base);

        $this->assertSame(0, $this->conteggio('quote-doppie'));
        $this->assertSame(1, $this->conteggio('quote-doppie', $altra->id));

        $this->comeAdmin()->post(route('integrita.ripara'), ['codice' => 'quote-doppie'])->assertSessionHas('success');
        $this->assertSame(2, Quota::allTenants()->where('associazione_id', $altra->id)->count());
    }

    public function test_comando_notturno_e_check_di_salute(): void
    {
        $this->assertSame(Status::ok()->value, IntegritaDatiCheck::new()->run()->status->value);

        $this->artisan('integrita:verifica')->assertSuccessful();
        $this->assertSame(Status::ok()->value, IntegritaDatiCheck::new()->run()->status->value);

        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $base = ['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2026, 'tipo' => 'Tesseramento', 'importo' => 30];
        Quota::factory()->create($base);
        Quota::factory()->create($base);

        $this->artisan('integrita:verifica')->assertSuccessful();
        $risultato = IntegritaDatiCheck::new()->run();
        $this->assertSame(Status::warning()->value, $risultato->status->value);
        $this->assertSame(1, $risultato->meta['totale']);
    }
}
