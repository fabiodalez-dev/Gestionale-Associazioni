<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\Evento;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Asd\CertificatiDigestNotification;
use App\Notifications\Asd\CertificatoMedicoInScadenzaNotification;
use App\Services\Asd\CertificatiMedici;
use App\Services\Tessere\SocioNonAmmessoException;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — correzioni dalla revisione CodeRabbit della PR #87
 * (certificati medici): API, validazione, promemoria, riepiloghi, viste.
 */
class CertificatiRevisioneTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 07:45:00');
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
            'data_nascita' => '1990-05-01',
        ]);
    }

    private function come(Utente $utente): self
    {
        return $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /**
     * Token personale con soci:read: il motivo sanitario arriva solo se anche
     * il proprietario può leggere i soci (le abilities non superano i ruoli).
     */
    public function test_api_token_con_soci_read_ma_proprietario_senza_soci_view_riceve_il_rifiuto_generico(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $socio = $this->socio();
        $tessera = Tessera::factory()->create(['socio_id' => $socio->id]);

        Role::findOrCreate('solo_eventi', 'web')->syncPermissions(['eventi.view', 'eventi.update']);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles(['solo_eventi']);

        $checkin = fn (Utente $utente) => $this->postJson("/api/v1/eventi/{$evento->id}/checkin", ['tessera_id' => $tessera->id], [
            'Authorization' => 'Bearer '.$utente->createToken('scanner', ['eventi:read', 'eventi.checkin:write', 'soci:read'])->plainTextToken,
            'Accept' => 'application/json',
        ]);

        $risposta = $checkin($operatore)->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::NON_CONSENTITO)
            ->assertJsonPath('error', SocioNonAmmessoException::MESSAGGIO_NON_CONSENTITO);
        $this->assertStringNotContainsString('ertificato', (string) $risposta->getContent());

        $checkin($this->admin)->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);

        // In modalità avviso: ingresso registrato, avvisi solo per l'admin
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'avviso']);
        $checkin($operatore)->assertOk()->assertJsonMissingPath('avvisi');
        $checkin($this->admin)->assertOk()->assertJsonCount(1, 'avvisi');
    }

    /** Il rilascio nascosto nel form non blocca un documento che non è un certificato. */
    public function test_rilascio_inviato_per_un_documento_non_certificato_non_conta(): void
    {
        Storage::fake('local');
        Storage::fake('media_private');
        $socio = $this->socio();

        $this->come($this->admin)->post(route('soci.documenti.store', $socio), [
            'file' => UploadedFile::fake()->create('identita.pdf', 10, 'application/pdf'),
            'tipo_documento' => 'documento_identita',
            'data_rilascio' => '2026-12-01',
            'data_scadenza' => '2026-11-01',
        ])->assertSessionHasNoErrors();

        $documento = DocumentoSocio::query()->where('tipo_documento', 'documento_identita')->sole();
        $this->assertNull($documento->data_rilascio);
        $this->assertSame('2026-11-01', $documento->data_scadenza->toDateString());

        // Per un certificato il confronto resta
        $this->come($this->admin)->post(route('soci.documenti.store', $socio), [
            'file' => UploadedFile::fake()->create('certificato.pdf', 10, 'application/pdf'),
            'tipo_documento' => DocumentoSocio::TIPO_CERTIFICATO_MEDICO,
            'sottotipo' => 'agonistico',
            'data_rilascio' => '2026-12-01',
            'data_scadenza' => '2026-11-01',
        ])->assertSessionHasErrors('data_scadenza');
    }

    public function test_giorni_dei_promemoria_fuori_intervallo_rifiutati(): void
    {
        $dati = [
            'attiva' => '1',
            'tipo_ente' => 'asd',
            'certificato_blocco_checkin' => 'avviso',
            'certificato_eta_esenzione' => '6',
        ];

        $this->come($this->admin)->from(route('configurazioni.index', ['section' => 'asd']))
            ->post(route('configurazioni.asd'), $dati + ['certificati_promemoria_prima' => '30, 366', 'certificati_promemoria_dopo' => '0'])
            ->assertSessionHasErrors([
                'certificati_promemoria_prima' => 'Ogni valore di promemoria prima della scadenza deve essere tra 0 e 365 giorni.',
                'certificati_promemoria_dopo' => 'Ogni valore di promemoria dopo la scadenza deve essere tra 1 e 365 giorni.',
            ]);
        $this->assertSame([30, 7], $this->associazione->fresh()->asd()->certificati_promemoria_prima);

        // Vuoto resta una disattivazione voluta; 365 è ammesso
        $this->come($this->admin)->post(route('configurazioni.asd'), $dati + ['certificati_promemoria_prima' => '365', 'certificati_promemoria_dopo' => ''])
            ->assertSessionHasNoErrors();
        $asd = $this->associazione->fresh()->asd();
        $this->assertSame([365], $asd->certificati_promemoria_prima);
        $this->assertSame([], $asd->certificati_promemoria_dopo);
    }

    /** Due caricamenti in parità su scadenza e data: elenco e scanner scelgono lo stesso. */
    public function test_certificati_in_parita_elenco_e_corrente_scelgono_lo_stesso(): void
    {
        $socio = $this->socio();
        $uno = $this->certificato($socio, ['data_scadenza' => '2027-06-30', 'sottotipo' => 'agonistico']);
        $due = $this->certificato($socio, ['data_scadenza' => '2027-06-30', 'sottotipo' => DocumentoSocio::SOTTOTIPO_ESENZIONE]);
        // Stessa data di caricamento, e id in ordine inverso rispetto
        // all'inserimento: senza spareggio i due percorsi divergono
        $alto = 'ffffffff-ffff-7fff-bfff-ffffffffffff';
        $basso = '00000000-0000-7000-8000-000000000000';
        DB::table('documenti_socio')->where('id', $uno->id)->update(['id' => $alto, 'created_at' => '2026-12-01 10:00:00']);
        DB::table('documenti_socio')->where('id', $due->id)->update(['id' => $basso, 'created_at' => '2026-12-01 10:00:00']);

        $servizio = app(CertificatiMedici::class);
        $corrente = $servizio->documentoCorrente($socio);
        $this->assertSame($alto, $corrente->id);

        $this->come($this->admin);
        $riga = $servizio->elenco($this->associazione->asd())->firstWhere(fn ($r) => $r->socio->id === $socio->id);
        $this->assertSame($corrente->id, $riga->documento->id);
    }

    /**
     * chunkById pagina con id > ultimo id: con l'ordine per scadenza un
     * certificato con id basso e scadenza lontana veniva saltato.
     */
    public function test_promemoria_non_salta_certificati_oltre_la_prima_pagina(): void
    {
        Notification::fake();
        $soci = collect(range(1, 202))->map(fn () => $this->socio());
        $documenti = $soci->map(fn (Socio $s) => $this->certificato($s, ['data_scadenza' => '2026-12-30']));
        // Id più basso con la scadenza più lontana nella finestra
        $primo = $documenti->sortBy('id')->first();
        DB::table('documenti_socio')->where('id', $primo->id)->update(['data_scadenza' => '2027-01-08']);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        Notification::assertSentTo($soci->firstWhere('id', $primo->socio_id), CertificatoMedicoInScadenzaNotification::class);
        Notification::assertSentTimes(CertificatoMedicoInScadenzaNotification::class, 202);
    }

    /** Un'esenzione valida non riceve il promemoria di rinnovo; scaduta sì. */
    public function test_esenzione_dichiarata_valida_niente_promemoria(): void
    {
        Notification::fake();
        $socio = $this->socio();
        $this->certificato($socio, ['data_scadenza' => '2026-12-20', 'sottotipo' => DocumentoSocio::SOTTOTIPO_ESENZIONE]);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        Notification::assertNothingSentTo($socio);

        Carbon::setTestNow('2026-12-21 07:45:00');
        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        Notification::assertSentTo($socio, CertificatoMedicoInScadenzaNotification::class);
    }

    /** Un errore sull'email del socio non salta quella al tutore. */
    public function test_errore_sul_socio_non_salta_il_tutore(): void
    {
        $socio = $this->socio([
            'data_nascita' => '2014-02-01',
            'email' => 'rifiutata@example.test',
            'tutore_email' => 'genitore@example.test',
        ]);
        $this->certificato($socio, ['data_scadenza' => '2026-12-20']);

        $inviati = [];
        Notification::fake();
        Notification::swap(new class($inviati) extends NotificationFake
        {
            public function __construct(private array &$registro) {}

            public function send($notifiables, $notification): void
            {
                $this->sendNow($notifiables, $notification);
            }

            public function sendNow($notifiables, $notification, ?array $channels = null): void
            {
                foreach (Collection::wrap($notifiables) as $destinatario) {
                    if ($destinatario instanceof Socio) {
                        throw new \RuntimeException('Indirizzo rifiutato');
                    }
                    $this->registro[] = $destinatario instanceof AnonymousNotifiable ? $destinatario->routes['mail'] : get_class($destinatario);
                }
            }
        });

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        $this->assertContains('genitore@example.test', $inviati);
    }

    /** Con l'opt-out il riepilogo non parla di "promemoria inviato" e segna la riga. */
    public function test_riepilogo_con_opt_out_segna_nessuna_email(): void
    {
        Notification::fake();
        $socio = $this->socio(['email_opt_out' => true, 'cognome' => 'Rinuncia', 'nome' => 'Rita']);
        $this->certificato($socio, ['data_scadenza' => '2026-12-20']);
        $altro = $this->socio(['cognome' => 'Avvisato', 'nome' => 'Aldo']);
        $this->certificato($altro, ['data_scadenza' => '2026-12-21']);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        Notification::assertSentTo($this->admin, CertificatiDigestNotification::class, function (CertificatiDigestNotification $n) {
            $mail = $n->toMail($this->admin);
            $righe = implode("\n", $mail->introLines);

            return $mail->subject === 'Certificati medici: 2 certificati in scadenza — '.$this->associazione->nome
                && str_contains($righe, 'Rita Rinuncia')
                && preg_match('/Rita.*— nessuna email/', $righe) === 1
                && preg_match('/Aldo.*— nessuna email/', $righe) === 0;
        });

        // Tutti con l'email partita: il testo di sempre
        Carbon::setTestNow('2027-01-01 07:45:00');
        $this->certificato($this->socio(), ['data_scadenza' => '2027-01-31']);
        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
        Notification::assertSentTo($this->admin, CertificatiDigestNotification::class, fn (CertificatiDigestNotification $n) => str_contains($n->toMail($this->admin)->subject, 'promemoria inviat'));
    }

    /** Import da file in modalità avviso: l'ingresso è registrato e l'avviso resta nel riepilogo. */
    public function test_import_da_file_conserva_gli_avvisi_del_certificato(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'avviso']);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $socio = $this->socio(['numero_socio' => 'S-9', 'cognome' => 'Senzacert', 'nome' => 'Sara']);
        $addetto = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $addetto->syncRoles(['addetto_checkin']);

        $importa = fn (Utente $u) => $this->come($u)->post(route('tessere.checkin.file'), [
            'evento_id' => $evento->id,
            'file' => UploadedFile::fake()->createWithContent('letture.txt', "S-9\n"),
        ]);

        $importa($this->admin)->assertRedirect();
        $esito = session('esito_file');
        $this->assertSame(1, $esito['conteggi']['registrato']);
        $this->assertCount(1, $esito['avvisi']);
        $this->assertSame('Senzacert Sara', $esito['avvisi'][0]['socio']);
        $this->assertStringContainsString('Certificato medico mancante', $esito['avvisi'][0]['avviso']);
        $this->come($this->admin)->get(route('tessere.checkin'))->assertSee('Ingressi registrati con un avviso');

        // Chi non vede il socio non riceve il dato sanitario
        $importa($addetto)->assertRedirect();
        $this->assertSame([], session('esito_file')['avvisi']);
    }

    /** Ricerca "0": i link di esportazione e dei filtri la conservano. */
    public function test_ricerca_zero_conservata_nei_link(): void
    {
        $this->come($this->admin)->get(route('certificati-medici.index', ['cerca' => '0']))
            ->assertOk()
            ->assertSee(route('certificati-medici.export', ['cerca' => '0']))
            ->assertSee(route('certificati-medici.index', ['cerca' => '0']))
            ->assertSee(route('certificati-medici.index', ['stato' => 'scaduto', 'cerca' => '0']));
    }

    /** Sottotipo e rilascio del certificato solo a chi può vedere il documento. */
    public function test_dettagli_del_certificato_nascosti_senza_accesso_ai_documenti(): void
    {
        $socio = $this->socio();
        $this->certificato($socio, ['sottotipo' => 'agonistico', 'data_rilascio' => '2026-10-05']);
        $lettore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $lettore->syncRoles([]);
        $lettore->givePermissionTo(['soci.view']);

        $this->come($lettore)->get(route('soci.show', [$socio, 'tab' => 'documenti']))->assertOk()
            ->assertDontSee('data-dettagli-certificato', false)
            ->assertDontSee('rilasciato il 05/10/2026');
        $this->come($this->admin)->get(route('soci.show', [$socio, 'tab' => 'documenti']))->assertOk()
            ->assertSee('Agonistico')
            ->assertSee('rilasciato il 05/10/2026');
    }

    public function test_impostazioni_spiegano_che_conta_il_valore_piu_alto(): void
    {
        $this->come($this->admin)->get(route('configurazioni.index', ['section' => 'asd']))
            ->assertOk()
            ->assertSee('Il valore più alto decide anche da quando')
            ->assertDontSee('Il primo valore decide');
    }
}
