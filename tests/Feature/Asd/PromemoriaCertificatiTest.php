<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\PromemoriaInviato;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\AnagraficaPro\DocumentiInScadenzaNotification;
use App\Notifications\Asd\CertificatiDigestNotification;
use App\Notifications\Asd\CertificatoMedicoInScadenzaNotification;
use App\Services\Asd\PromemoriaCertificatiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — promemoria dei certificati medici nelle associazioni in
 * modalità ASD (documenti:promemoria-scadenze): step prima e dopo la
 * scadenza, una email per esecuzione, tutore, opt-out, riepilogo agli admin.
 * Le altre associazioni restano sul digest dei documenti di sempre.
 */
class PromemoriaCertificatiTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 07:45:00');
        Notification::fake();

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create($attributi + ['associazione_id' => $this->associazione->id, 'data_nascita' => '1990-05-01']);
    }

    private function esegui(): void
    {
        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();
    }

    /**
     * @return list<string>
     */
    private function stepRegistrati(DocumentoSocio $documento): array
    {
        return PromemoriaInviato::allTenants()
            ->where('riferimento_id', $documento->id)
            ->orderBy('tipo')->orderBy('step')
            ->get()
            ->map(fn (PromemoriaInviato $p) => $p->tipo.':'.$p->step)
            ->all();
    }

    private function inviiAlSocio(Socio $socio): int
    {
        return Notification::sent($socio, CertificatoMedicoInScadenzaNotification::class)->count();
    }

    public function test_step_meno_30_meno_7_e_piu_1_una_email_ciascuno_senza_doppioni(): void
    {
        $socio = $this->socio();
        $documento = $this->certificato($socio, ['data_scadenza' => '2027-01-08']); // tra 30 giorni

        $this->esegui();
        $this->assertSame(1, $this->inviiAlSocio($socio));
        $this->assertSame(['certificato_scadenza:30'], $this->stepRegistrati($documento));
        Notification::assertSentTo($this->admin, CertificatiDigestNotification::class);
        // Il certificato non passa più dal digest generico dei documenti
        Notification::assertNotSentTo($this->admin, DocumentiInScadenzaNotification::class);
        Notification::assertNotSentTo($socio, DocumentiInScadenzaNotification::class);

        // Stesso giorno: niente di nuovo, né al socio né agli admin
        $this->esegui();
        $this->assertSame(1, $this->inviiAlSocio($socio));
        Notification::assertSentToTimes($this->admin, CertificatiDigestNotification::class, 1);

        Carbon::setTestNow('2027-01-01 07:45:00'); // -7
        $this->esegui();
        $this->assertSame(2, $this->inviiAlSocio($socio));
        $this->assertSame(['certificato_scadenza:7', 'certificato_scadenza:30'], $this->stepRegistrati($documento));

        Carbon::setTestNow('2027-01-08 07:45:00'); // giorno della scadenza: nessuno step
        $this->esegui();
        $this->assertSame(2, $this->inviiAlSocio($socio));

        Carbon::setTestNow('2027-01-09 07:45:00'); // +1
        $this->esegui();
        $this->assertSame(3, $this->inviiAlSocio($socio));
        $this->assertContains('certificato_scaduto:1', $this->stepRegistrati($documento));

        $this->esegui();
        $this->assertSame(3, $this->inviiAlSocio($socio));
        Notification::assertSentToTimes($this->admin, CertificatiDigestNotification::class, 3);
    }

    public function test_giorni_saltati_una_sola_email_e_tutti_gli_step_registrati(): void
    {
        $socio = $this->socio();
        $documento = $this->certificato($socio, ['data_scadenza' => '2026-12-14']); // tra 5 giorni, mai avvisato

        $this->esegui();

        $this->assertSame(1, $this->inviiAlSocio($socio));
        $this->assertSame(['certificato_scadenza:7', 'certificato_scadenza:30'], $this->stepRegistrati($documento));
    }

    public function test_certificato_superato_socio_non_attivo_ed_esente_saltati(): void
    {
        $rinnovato = $this->socio();
        $vecchio = $this->certificato($rinnovato, ['data_scadenza' => '2026-12-15']);
        $this->certificato($rinnovato, ['data_scadenza' => '2027-12-15']);

        $sospeso = $this->socio(['stato' => Socio::STATO_SOSPESO]);
        $this->certificato($sospeso, ['data_scadenza' => '2026-12-15']);

        $bambino = $this->socio(['data_nascita' => '2022-03-01']);
        $this->certificato($bambino, ['data_scadenza' => '2026-12-15']);

        // Scaduto da troppo tempo (oltre il recupero): nessun promemoria all'attivazione
        $storico = $this->socio();
        $this->certificato($storico, ['data_scadenza' => '2025-03-01']);

        $this->esegui();

        $this->assertSame([], $this->stepRegistrati($vecchio));
        Notification::assertNothingSentTo($rinnovato);
        Notification::assertNothingSentTo($sospeso);
        Notification::assertNothingSentTo($bambino);
        Notification::assertNothingSentTo($storico);
        Notification::assertNotSentTo($this->admin, CertificatiDigestNotification::class);
    }

    public function test_minorenne_email_anche_al_tutore(): void
    {
        $minore = $this->socio([
            'data_nascita' => '2014-02-01',
            'email' => 'ragazzo@example.test',
            'tutore_nome' => 'Paola Verdi',
            'tutore_email' => 'genitore@example.test',
        ]);
        $this->certificato($minore, ['data_scadenza' => '2026-12-20']);

        $this->esegui();

        $this->assertSame(1, $this->inviiAlSocio($minore));
        Notification::assertSentOnDemand(
            CertificatoMedicoInScadenzaNotification::class,
            function (CertificatoMedicoInScadenzaNotification $notifica, array $canali, AnonymousNotifiable $destinatario) use ($minore): bool {
                $mail = $notifica->toMail($destinatario);

                return $destinatario->routes['mail'] === 'genitore@example.test'
                    && $notifica->perTutore
                    && str_contains(implode(' ', $mail->introLines), $minore->nome_completo);
            },
        );
    }

    public function test_indirizzo_che_non_funziona_scrive_solo_al_tutore_e_la_segreteria_lo_sa(): void
    {
        $minore = $this->socio(['data_nascita' => '2014-02-01', 'email' => 'ragazzo@example.test', 'tutore_nome' => 'Paola Verdi', 'tutore_email' => 'genitore@example.test']);
        $adulto = $this->socio(['email' => 'adulto@example.test']);
        foreach ([$minore, $adulto] as $socio) {
            $socio->forceFill(['email_errori' => Socio::EMAIL_ERRORI_MASSIMI])->saveQuietly();
            $this->certificato($socio, ['data_scadenza' => '2026-12-20']);
        }

        $this->esegui();

        Notification::assertNothingSentTo($minore);
        Notification::assertNothingSentTo($adulto);
        Notification::assertSentOnDemandTimes(CertificatoMedicoInScadenzaNotification::class, 1);
        Notification::assertSentTo($this->admin, CertificatiDigestNotification::class, fn (CertificatiDigestNotification $n): bool => str_contains(json_encode($n->toMail($this->admin)->toArray(), JSON_UNESCAPED_UNICODE), $adulto->nome_completo));
    }

    public function test_opt_out_nessuna_email_al_socio_ne_al_tutore(): void
    {
        $socio = $this->socio([
            'data_nascita' => '2014-02-01',
            'email_opt_out' => true,
            'tutore_nome' => 'Paola Verdi',
            'tutore_email' => 'genitore@example.test',
        ]);
        $documento = $this->certificato($socio, ['data_scadenza' => '2026-12-20']);

        $this->esegui();

        Notification::assertNothingSentTo($socio);
        Notification::assertSentOnDemandTimes(CertificatoMedicoInScadenzaNotification::class, 0);
        // Lo step è comunque consumato e la segreteria lo vede nel riepilogo
        $this->assertNotSame([], $this->stepRegistrati($documento));
        Notification::assertSentTo($this->admin, CertificatiDigestNotification::class);
    }

    public function test_testo_dell_email_scaduto_e_in_scadenza(): void
    {
        $socio = $this->socio(['nome' => 'Marta']);
        $documento = $this->certificato($socio, ['data_scadenza' => '2026-12-16']);

        $mail = (new CertificatoMedicoInScadenzaNotification($socio, $documento))->toMail($socio);
        $this->assertStringContainsString('in scadenza il 16/12/2026', $mail->subject);
        $this->assertStringContainsString('Il tuo certificato medico scade il 16/12/2026 (tra 7 giorni).', implode(' ', $mail->introLines));

        $documento->data_scadenza = Carbon::parse('2026-12-01');
        $mail = (new CertificatoMedicoInScadenzaNotification($socio, $documento))->toMail($socio);
        $this->assertStringContainsString('Certificato medico scaduto', $mail->subject);
        $this->assertStringContainsString('è scaduto il 01/12/2026', implode(' ', $mail->introLines));
    }

    public function test_associazione_senza_modalita_asd_resta_sul_digest_dei_documenti(): void
    {
        $altra = Associazione::factory()->create();
        $adminAltra = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $socio = Socio::factory()->create(['associazione_id' => $altra->id]);
        $documento = $this->certificato($socio, ['data_scadenza' => '2026-12-20']);

        $this->esegui();

        Notification::assertSentTo($adminAltra, DocumentiInScadenzaNotification::class);
        Notification::assertSentTo($socio, DocumentiInScadenzaNotification::class);
        Notification::assertNotSentTo($socio, CertificatoMedicoInScadenzaNotification::class);
        $this->assertSame([], $this->stepRegistrati($documento));
    }

    public function test_in_modalita_asd_gli_altri_documenti_restano_sul_digest(): void
    {
        $socio = $this->socio();
        DocumentoSocio::withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'nome_file' => 'carta.pdf',
            'percorso_file' => 'documenti-soci/test/carta.pdf',
            'tipo_documento' => 'documento_identita',
            'data_scadenza' => '2026-12-20',
        ]);

        $this->esegui();

        Notification::assertSentTo($this->admin, DocumentiInScadenzaNotification::class,
            fn (DocumentiInScadenzaNotification $n) => $n->documenti->pluck('nome_file')->all() === ['carta.pdf']);
        Notification::assertNotSentTo($this->admin, CertificatiDigestNotification::class);
    }

    public function test_step_configurati_vuoti_nessun_promemoria(): void
    {
        $this->associazione->asd()->aggiorna(['certificati_promemoria_prima' => [], 'certificati_promemoria_dopo' => []]);
        $socio = $this->socio();
        $this->certificato($socio, ['data_scadenza' => '2026-12-10']);

        $this->esegui();

        Notification::assertNothingSentTo($socio);
    }

    public function test_un_errore_in_un_associazione_non_ferma_le_altre_ne_il_digest(): void
    {
        $seconda = Associazione::factory()->create();
        $this->attivaAsd($seconda);
        $socio = $this->socio();
        DocumentoSocio::withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'nome_file' => 'carta.pdf',
            'percorso_file' => 'documenti-soci/test/carta.pdf',
            'tipo_documento' => 'documento_identita',
            'data_scadenza' => '2026-12-20',
        ]);

        $this->mock(PromemoriaCertificatiService::class, function ($mock) use ($seconda): void {
            $mock->shouldReceive('processa')->twice()->andReturnUsing(
                fn (Associazione $associazione): int => $associazione->is($seconda) ? 2 : throw new \RuntimeException('Promemoria non inviati'),
            );
        });

        $this->artisan('documenti:promemoria-scadenze')
            ->expectsOutputToContain('Promemoria certificati medici (modalità ASD): 2')
            ->assertSuccessful();

        Notification::assertSentTo($this->admin, DocumentiInScadenzaNotification::class,
            fn (DocumentiInScadenzaNotification $n) => $n->documenti->pluck('nome_file')->all() === ['carta.pdf']);
    }
}
