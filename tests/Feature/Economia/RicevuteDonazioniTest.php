<?php

namespace Tests\Feature\Economia;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\DocumentoVerificabile;
use App\Models\Donazione;
use App\Models\RaccoltaFondi;
use App\Models\Ricevuta;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Economia\RicevutaDonazioneNotification;
use App\Services\Economia\DonazioneService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Verifica\DocumentoVerificaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/** Ricevuta numerata di una donazione, con il suo codice di verifica (#379). */
class RicevuteDonazioniTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-10 10:00:00');
        $this->configuraTenant();
        $this->withoutMiddleware(ThrottleRequests::class);
        Notification::fake();
    }

    private function accendi(string $testo = ''): void
    {
        $this->associazione->datiDonazioni()->aggiorna(['ricevute' => true, 'testo_attestazione' => $testo]);
    }

    /** @param  array<string, mixed>  $dati */
    private function donazione(array $dati = [], bool $email = false): Donazione
    {
        return app(DonazioneService::class)->registraPagata($dati + ['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Mario Rossi', 'donatore_email' => 'mario@example.com',
            'importo' => 50, 'gateway' => 'bonifico', 'pagata_at' => '2026-05-08'], $email);
    }

    private function ricevuta(Donazione $donazione): ?Ricevuta
    {
        return Ricevuta::query()->withoutGlobalScopes()->where('donazione_id', $donazione->id)->first();
    }

    private function staff(?Utente $utente = null): self
    {
        return $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** L'HTML da cui nasce il PDF. */
    private function testo(Ricevuta $ricevuta): string
    {
        $dati = [];
        View::composer('email-conferme.ricevuta-pdf', function ($view) use (&$dati): void {
            $dati = $view->getData();
        });
        $this->assertStringStartsWith('%PDF', app(RicevutaService::class)->pdfContent($ricevuta));

        return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(view('email-conferme.ricevuta-pdf', $dati)->render())));
    }

    public function test_nasce_da_sola_solo_se_l_associazione_l_ha_scelto(): void
    {
        $this->assertNull($this->ricevuta($this->donazione()));
        $this->accendi();
        $prima = $this->ricevuta($this->donazione());
        $this->assertSame(['1/2026', '50.00', 'Mario Rossi', 'Donazione', 'bonifico', '2026-05-08'],
            [$prima?->numero_completo, $prima?->importo, $prima?->intestatario_nome, $prima?->tipo_quota, $prima?->metodo_pagamento, $prima?->data_pagamento?->toDateString()]);

        // La serie è una sola, anche con le quote; l'anno è quello del pagamento
        $quota = PaymentService::createQuotaForSocio(Socio::factory()->create(['associazione_id' => $this->associazione->id]), 20);
        app(PaymentService::class)->registerOfflinePayment($quota, 'contanti', '2026-05-09');
        $this->assertSame('2/2026', Ricevuta::query()->withoutGlobalScopes()->where('quota_id', $quota->id)->sole()->numero_completo);
        $this->assertSame('3/2026', $this->ricevuta($this->donazione())?->numero_completo);
        $this->assertSame('1/2025', $this->ricevuta($this->donazione(['pagata_at' => '2025-12-30']))?->numero_completo);

        // Senza un nome non si sa a chi intestarla
        $this->assertNull($this->ricevuta($this->donazione(['donatore_nome' => null])));
    }

    public function test_donazione_dal_sito_con_la_ricevuta_in_allegato(): void
    {
        $this->accendi();
        $donazione = Donazione::create(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Ada Ferri', 'donatore_email' => 'ada@example.com', 'importo' => 30]);
        foreach ([1, 2] as $volta) {
            app(DonazioneService::class)->onPagamentoCompletato($donazione->id, $this->associazione->id, 'stripe', 'pi_1');
        }
        $this->assertSame(1, Ricevuta::query()->withoutGlobalScopes()->count());

        Notification::assertSentOnDemandTimes(RicevutaDonazioneNotification::class, 1);
        $email = (new RicevutaDonazioneNotification($donazione->fresh()))->toMail(new \stdClass);
        $this->assertContains('In allegato trovi la ricevuta n. 1/2026.', $email->introLines);
        $this->assertSame('ricevuta-1-2026.pdf', $email->rawAttachments[0]['name']);
        $this->assertStringStartsWith('%PDF', $email->rawAttachments[0]['data']);
    }

    public function test_senza_ricevuta_o_senza_pdf_l_email_parte_lo_stesso(): void
    {
        $donazione = $this->donazione(['transaction_id' => 'pi_2']);
        $email = fn () => (new RicevutaDonazioneNotification($donazione))->toMail(new \stdClass);
        $this->assertSame([], $email()->rawAttachments);
        $this->assertContains('Questa email vale come ricevuta del pagamento effettuato online.', $email()->introLines);

        app(RicevutaService::class)->emettiPerDonazione($donazione);
        $this->partialMock(RicevutaService::class, fn ($m) => $m->shouldReceive('pdfContent')->andThrow(new \RuntimeException('spazio finito')));
        $this->assertSame([], $email()->rawAttachments);
        $this->assertContains('Questa email vale come ricevuta del pagamento effettuato online.', $email()->introLines);
    }

    public function test_che_cosa_c_e_scritto(): void
    {
        $this->accendi('Erogazione deducibile secondo la legge.');
        $raccolta = RaccoltaFondi::create(['associazione_id' => $this->associazione->id, 'nome' => 'Un pulmino nuovo', 'dal' => '2026-05-01', 'al' => '2026-05-31']);
        $testo = $this->testo($this->ricevuta($this->donazione(['raccolta_id' => $raccolta->id, 'donatore_codice_fiscale' => 'RSSMRA80A01H501U'])));
        foreach (['Ricevuta di donazione n. 1/2026', 'Mario Rossi', 'C.F. RSSMRA80A01H501U', "ha donato l'importo", 'Donazione per «Un pulmino nuovo»', 'Erogazione deducibile secondo la legge.', 'Codice di verifica'] as $frase) {
            $this->assertStringContainsString($frase, $testo);
        }
        $this->assertStringNotContainsString('quota', $testo);
        $this->assertStringContainsString('Da conservare con la prova del pagamento', $testo);
        $this->assertStringNotContainsString('fini fiscali', $testo);

        // In contanti il testo dell'associazione sarebbe falso
        $contanti = $this->testo($this->ricevuta($this->donazione(['gateway' => 'contanti'])));
        $this->assertStringContainsString('senza diritto a detrazione o deduzione', $contanti);
        $this->assertStringNotContainsString('Erogazione deducibile', $contanti);
        $this->assertStringNotContainsString('Da conservare con la prova', $contanti);
        $this->assertStringNotContainsString('fini fiscali', $contanti);
    }

    public function test_una_ricevuta_emessa_non_cambia_ma_prende_il_codice_fiscale_che_mancava(): void
    {
        $this->accendi();
        $donazione = $this->donazione();
        $ricevuta = $this->ricevuta($donazione);
        $donazione->update(['donatore_nome' => 'Altro Nome', 'importo' => 99, 'donatore_codice_fiscale' => 'RSSMRA80A01H501U']);
        $testo = $this->testo($ricevuta);
        $this->assertStringContainsString('Mario Rossi', $testo);
        $this->assertStringContainsString('50,00', $testo);
        $this->assertStringContainsString('RSSMRA80A01H501U', $testo);

        // Quello che c'è già resta
        $donazione->update(['donatore_codice_fiscale' => 'VRDLGU80A01H501X']);
        $this->assertStringContainsString('RSSMRA80A01H501U', $this->testo($ricevuta->fresh()));
    }

    public function test_la_verifica_segue_il_codice_fiscale_arrivato_dopo(): void
    {
        $this->accendi();
        foreach ([[[], '01234567890', 'Bianchi Srl'], [[], 'RSSMRA80A01H501U', 'B. S.'], [['anonimo' => true], '01234567890', 'Anonimo']] as [$dati, $codice, $atteso]) {
            $donazione = $this->donazione($dati + ['donatore_nome' => 'Bianchi Srl']);
            $ricevuta = $this->ricevuta($donazione);
            $donazione->update(['donatore_codice_fiscale' => $codice]);
            $this->testo($ricevuta);
            $this->assertSame($atteso, DocumentoVerificabile::query()->withoutGlobalScopes()->where('origine_id', $ricevuta?->id)->sole()->nominativo_abbreviato);
        }
    }

    public function test_verifica_pubblica_senza_dire_chi_ha_donato(): void
    {
        $this->accendi();
        $lungo = str_repeat('Fondazione per la ricerca ', 5).'di Roma';
        $casi = [[[], 'M. R.'], [['donatore_nome' => 'Rossi Mario'], 'R. M.'], [['anonimo' => true], 'Anonimo'], [['donatore_nome' => 'Bianchi S.r.l.', 'donatore_codice_fiscale' => '01234567890'], 'Bianchi S.r.l.'], [['donatore_nome' => $lungo, 'donatore_codice_fiscale' => '01234567890'], mb_substr($lungo, 0, 120)]];
        foreach ($casi as [$dati, $atteso]) {
            $ricevuta = $this->ricevuta($this->donazione($dati));
            $documento = DocumentoVerificabile::query()->withoutGlobalScopes()->where('origine_id', $ricevuta?->id)->sole();
            $this->assertSame([DocumentoVerificabile::TIPO_RICEVUTA_DONAZIONE, $atteso], [$documento->tipo, $documento->nominativo_abbreviato]);
            $this->get(app(DocumentoVerificaService::class)->url($documento))->assertOk()->assertSee('Documento valido')->assertSee('Ricevuta di donazione')
                ->assertSee($ricevuta?->numero_completo)->assertSee('50,00')->assertDontSee('Mario')->assertDontSee('01234567890');
        }
    }

    public function test_una_donazione_restituita_annulla_la_ricevuta(): void
    {
        $this->accendi();
        $donazione = $this->donazione();
        $ricevuta = $this->ricevuta($donazione);
        app(DonazioneService::class)->rimborsa($donazione, '2026-05-10', null);

        $documento = DocumentoVerificabile::query()->withoutGlobalScopes()->where('origine_id', $ricevuta->id)->sole();
        $this->assertNotNull($documento->annullato_at);
        $this->get(app(DocumentoVerificaService::class)->url($documento))->assertOk()->assertSee('Documento annullato');
        $this->assertStringContainsString('Ricevuta annullata', $this->testo($ricevuta));

        // Senza ricevuta il rimborso resta quello di sempre, e dopo non se ne emettono
        $this->associazione->datiDonazioni()->aggiorna(['ricevute' => false]);
        $altra = $this->donazione();
        app(DonazioneService::class)->rimborsa($altra, '2026-05-10', null);
        $this->assertNull(app(RicevutaService::class)->emettiPerDonazione($altra->fresh()));
    }

    public function test_dal_pannello_si_emette_al_primo_scarico(): void
    {
        $donazione = $this->donazione(['anonimo' => true]);
        $url = route('donazioni.ricevuta', $donazione);
        $this->staff()->get(route('donazioni.index'))->assertOk()->assertSee('Emetti la ricevuta');
        foreach ([1, 2] as $volta) {
            $risposta = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringContainsString('ricevuta-1-2026.pdf', (string) $risposta->headers->get('Content-Disposition'));
        }
        // Anonima per il pubblico, non sulla sua ricevuta
        $this->assertSame('Mario Rossi', $this->ricevuta($donazione)?->intestatario_nome);
        $this->get(route('donazioni.index'))->assertSee('Ricevuta 1/2026')->assertDontSee('Emetti la ricevuta');

        foreach ([['donatore_nome' => null], ['stato' => Donazione::STATO_IN_ATTESA, 'pagata_at' => null]] as $dati) {
            $senza = Donazione::create($dati + ['associazione_id' => $this->associazione->id, 'donatore_nome' => 'X', 'importo' => 5, 'stato' => Donazione::STATO_PAGATA, 'pagata_at' => '2026-05-01']);
            $this->get(route('donazioni.ricevuta', $senza))->assertRedirect(route('donazioni.index'))->assertSessionHasErrors('ricevuta');
        }

        // Il revisore vede le donazioni, non i codici fiscali; un'altra associazione niente
        $revisore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $revisore->syncRoles(['revisore']);
        $this->staff($revisore)->get($url)->assertForbidden();
        $altrui = Donazione::create(['associazione_id' => Associazione::factory()->create()->id, 'donatore_nome' => 'X', 'importo' => 5, 'stato' => Donazione::STATO_PAGATA, 'pagata_at' => '2026-05-01']);
        $this->staff()->get(route('donazioni.ricevuta', $altrui))->assertNotFound();
    }

    public function test_si_accende_dalle_impostazioni_delle_donazioni(): void
    {
        $acceso = fn (): bool => Associazione::query()->findOrFail($this->associazione->id)->datiDonazioni()->ricevute;
        $this->staff()->get(route('donazioni.riepilogo'))->assertOk()->assertSee('name="ricevute"', false);
        $this->put(route('donazioni.impostazioni'), ['tipologia' => '8', 'ricevute' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($acceso());
        $this->put(route('donazioni.impostazioni'), ['tipologia' => '8'])->assertSessionHasNoErrors();
        $this->assertFalse($acceso());
    }

    public function test_api_con_il_suo_permesso(): void
    {
        foreach (['elenco' => 'donazioni:read', 'pdf' => 'donazioni.ricevute:read'] as $chiave => $permesso) {
            ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => $chiave, 'nome' => $chiave, 'permessi' => [$permesso], 'attiva' => true]);
        }
        $leggi = fn (Donazione $d, array $con = ['X-API-Key' => 'pdf']) => $this->getJson("/api/v1/donazioni/{$d->id}/ricevuta.pdf", $con);
        $donazione = $this->donazione();
        $leggi($donazione)->assertStatus(409)->assertJsonPath('code', 'receipt_not_issued');
        $this->assertNull($this->ricevuta($donazione));

        app(RicevutaService::class)->emettiPerDonazione($donazione);
        $this->assertStringStartsWith('%PDF', (string) $leggi($donazione)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent());
        $this->assertDatabaseHas('activity_log', ['event' => 'scaricato', 'subject_id' => $donazione->id]);
        $leggi($donazione, ['X-API-Key' => 'elenco'])->assertForbidden();

        $this->accendi();
        $leggi($this->donazione(['anonimo' => true]))->assertStatus(409)->assertJsonPath('code', 'anonymous_donation');
        $altrui = Donazione::create(['associazione_id' => Associazione::factory()->create()->id, 'donatore_nome' => 'X', 'importo' => 5, 'stato' => Donazione::STATO_PAGATA, 'pagata_at' => '2026-05-01']);
        $leggi($altrui)->assertNotFound();

        // Con un token vale ciò che può chi lo possiede: i dati dei donatori, e tutte le sedi
        $token = function (Utente $utente): array {
            $this->app['auth']->forgetGuards();

            return ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['donazioni.ricevute:read'])->plainTextToken];
        };
        $leggi($donazione, $token($this->admin))->assertOk();
        $revisore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $revisore->syncRoles(['revisore']);
        $leggi($donazione, $token($revisore))->assertForbidden();
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $limitato->syncRoles(['tesoriere']);
        $limitato->assegnaSedi([Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro'])->id]);
        $leggi($donazione, $token($limitato->fresh()))->assertForbidden();
    }
}
