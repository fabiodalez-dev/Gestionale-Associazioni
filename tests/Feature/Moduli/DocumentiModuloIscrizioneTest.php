<?php

namespace Tests\Feature\Moduli;

use App\Models\Associazione;
use App\Models\Consenso;
use App\Models\Documento;
use App\Models\IscrizioneDaConfermare;
use App\Models\RichiestaIscrizione;
use App\Models\Utente;
use App\Notifications\Iscrizioni\ConfermaEmailIscrizioneNotification;
use App\Notifications\Iscrizioni\ConfermaRichiestaInviataNotification;
use App\Services\Moduli\DocumentiModulo;
use App\Services\Moduli\RegistroConsensi;
use App\Settings\ModuliSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Honeypot\ProtectAgainstSpam;
use Tests\Concerns\ConfermaIscrizioneOspite;
use Tests\TestCase;

/** Statuto e informativa collegati ai moduli, registrati con i consensi e allegati all'email (#212). */
class DocumentiModuloIscrizioneTest extends TestCase
{
    use ConfermaIscrizioneOspite;
    use RefreshDatabase;

    private const DATI = [
        'nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia.neri@example.com',
        'telefono' => '+39 333 0000001', 'data_nascita' => '1992-03-15', 'privacy' => '1',
    ];

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->withoutMiddleware(ProtectAgainstSpam::class);
        $this->associazione = Associazione::factory()->create(['slug' => 'faro', 'frontend_pubblico_attivo' => true, 'iscrizioni_socio_aperte' => true]);
    }

    private function documento(string $nome, string $contenuto = "%PDF-1.4\n1 0 obj\nendobj\n", bool $pubblico = true, ?Associazione $di = null): Documento
    {
        Storage::disk('local')->put('prova/'.$nome, $contenuto);

        return Documento::query()->create([
            'associazione_id' => ($di ?? $this->associazione)->id, 'nome_file' => $nome, 'percorso_file' => 'prova/'.$nome,
            'pubblico' => $pubblico, 'categoria_pubblica' => $pubblico ? 'statuto' : null,
        ]);
    }

    /** @param  array<string, mixed>  $valori */
    private function impostazioni(array $valori): void
    {
        ModuliSettings::per($this->associazione)->aggiorna($valori);
    }

    private function riepilogo(): MailMessage
    {
        return (new ConfermaRichiestaInviataNotification(RichiestaIscrizione::withoutGlobalScopes()->sole()->fresh()))->toMail(new \stdClass);
    }

    public function test_dal_modulo_all_accettazione_registrata_e_ai_pdf_nell_email(): void
    {
        $statuto = $this->documento('statuto-2026.pdf', "%PDF-1.4\nstatuto\n");
        $informativa = $this->documento('informativa.pdf', "%PDF-1.4\ninformativa\n");
        $this->impostazioni(['documento_statuto' => $statuto->id, 'accetta_statuto' => true, 'documento_informativa' => $informativa->id]);
        $linkStatuto = route('pubblico.trasparenza.apri', ['faro', $statuto->id]);
        $linkInformativa = route('pubblico.trasparenza.apri', ['faro', $informativa->id]);

        $this->get('/a/faro/iscriviti')->assertOk()
            ->assertSee('Ho letto e accetto lo Statuto')->assertSee($linkStatuto)->assertSee($linkInformativa)
            ->assertSee('Ho letto l&#039;<a', false)->assertDontSee('Ho letto e accetto l&#039;', false);

        // Senza accettare non si va avanti
        $this->post('/a/faro/iscriviti', self::DATI)->assertSessionHasErrors('consensi.'.RegistroConsensi::CHIAVE_STATUTO);
        $this->assertDatabaseCount('iscrizioni_da_confermare', 0);

        $dati = self::DATI + [
            'consensi' => [RegistroConsensi::CHIAVE_STATUTO => '1'],
            RegistroConsensi::CAMPO_DOCUMENTI => ['statuto' => $statuto->id, 'informativa' => $informativa->id],
        ];
        $this->post('/a/faro/iscriviti', $dati)->assertSessionHasNoErrors();

        // La prima email va a un indirizzo non confermato: solo i link
        Notification::assertSentOnDemand(ConfermaEmailIscrizioneNotification::class, function (ConfermaEmailIscrizioneNotification $n) use ($linkStatuto, $linkInformativa): bool {
            $mail = $n->toMail(new \stdClass);
            $testo = implode("\n", $mail->outroLines);

            return $mail->rawAttachments === [] && str_contains($testo, $linkStatuto) && str_contains($testo, $linkInformativa);
        });

        // Prima del clic l'associazione cambia statuto: resta registrato quello letto
        $nuovo = $this->documento('statuto-2027.pdf', "%PDF-1.4\naltro\n");
        $this->impostazioni(['documento_statuto' => $nuovo->id]);
        $this->confermaIscrizioneOspite(self::DATI['email'])->assertRedirect('/a/faro/iscriviti/ricevuta');

        $consensi = Consenso::query()->withoutGlobalScopes()->get()->keyBy('chiave');
        $this->assertCount(2, $consensi);
        $accettato = $consensi[RegistroConsensi::CHIAVE_STATUTO];
        $this->assertTrue($accettato->accettato);
        $this->assertSame('statuto-2026.pdf', $accettato->documento_nome);
        $this->assertSame(hash('sha256', "%PDF-1.4\nstatuto\n"), $accettato->documento_impronta);
        $this->assertSame('informativa.pdf', $consensi[Consenso::CHIAVE_PRIVACY]->documento_nome);
        $this->assertStringNotContainsString('accetto', $consensi[Consenso::CHIAVE_PRIVACY]->testo);
        $this->assertArrayNotHasKey('documenti', RichiestaIscrizione::withoutGlobalScopes()->sole()->dati_form);

        // Dopo la conferma: PDF allegati, con i link
        $mail = $this->riepilogo();
        $this->assertSame(['statuto-2027.pdf', 'informativa.pdf'], array_column($mail->rawAttachments, 'name'));
        $this->assertSame("%PDF-1.4\ninformativa\n", $mail->rawAttachments[1]['data']);
        $righe = implode("\n", $mail->introLines);
        $this->assertStringContainsString('(anche in allegato)', $righe);
        $this->assertStringContainsString('hai accettato la versione precedente (statuto-2026.pdf)', $righe);
        $this->impostazioni(['documento_statuto' => $statuto->id]);
        $this->assertStringNotContainsString('versione precedente', implode("\n", $this->riepilogo()->introLines));

        // La segreteria vede quale documento è stato accettato
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('soci.show', $accettato->socio_id))->assertOk()->assertSee('Documento: statuto-2026.pdf');
    }

    public function test_resta_registrato_il_testo_nella_lingua_letta_anche_se_il_link_si_apre_in_un_altra(): void
    {
        $this->impostazioni(['documento_statuto' => $this->documento('statuto.pdf')->id, 'accetta_statuto' => true, 'lingue' => ['de']]);
        $tedesco = 'Ich habe die Satzung des Vereins gelesen und akzeptiere sie.';
        $this->get('/a/faro/iscriviti?lang=de')->assertOk()->assertSee($tedesco);
        $this->post('/a/faro/iscriviti', self::DATI + ['consensi' => [RegistroConsensi::CHIAVE_STATUTO => '1']])->assertSessionHasNoErrors();

        $this->flushSession();
        app()->setLocale('it');
        $this->confermaIscrizioneOspite(self::DATI['email']);
        $this->assertSame($tedesco, Consenso::query()->withoutGlobalScopes()->where('chiave', RegistroConsensi::CHIAVE_STATUTO)->sole()->testo);
    }

    public function test_chi_crea_un_account_legge_l_informativa_scelta(): void
    {
        $informativa = $this->documento('informativa.pdf');
        $this->impostazioni(['documento_informativa' => $informativa->id]);
        $this->get('/a/faro/registrati')->assertOk()->assertSee(route('pubblico.trasparenza.apri', ['faro', $informativa->id]));
    }

    public function test_documento_cambiato_mentre_si_compila_va_riletto(): void
    {
        $vecchio = $this->documento('vecchio.pdf');
        $nuovo = $this->documento('nuovo.pdf');
        $this->impostazioni(['documento_statuto' => $nuovo->id, 'accetta_statuto' => true]);
        $dati = self::DATI + ['consensi' => [RegistroConsensi::CHIAVE_STATUTO => '1']];

        $this->from('/a/faro/iscriviti')->post('/a/faro/iscriviti', $dati + [RegistroConsensi::CAMPO_DOCUMENTI => ['statuto' => $vecchio->id]])
            ->assertRedirect('/a/faro/iscriviti');
        $this->get('/a/faro/iscriviti')->assertSee('Un documento è cambiato mentre compilavi');
        $this->assertDatabaseCount('iscrizioni_da_confermare', 0);
    }

    public function test_solo_collegato_senza_accettazione(): void
    {
        $statuto = $this->documento('statuto.pdf');
        $this->impostazioni(['documento_statuto' => $statuto->id]);

        $this->get('/a/faro/iscriviti')->assertOk()->assertSee('Leggi lo Statuto dell\'associazione')
            ->assertDontSee('consenso_documento_statuto')->assertSee(route('privacy-policy.show', $this->associazione->id));
        $this->inviaEConfermaIscrizioneOspite('/a/faro/iscriviti', self::DATI)->assertRedirect('/a/faro/iscriviti/ricevuta');
        $this->assertSame([Consenso::CHIAVE_PRIVACY], Consenso::query()->withoutGlobalScopes()->pluck('chiave')->all());
        $this->assertCount(1, $this->riepilogo()->rawAttachments);
    }

    public function test_documento_non_piu_pubblico_eliminato_o_senza_file_il_modulo_continua(): void
    {
        $statuto = $this->documento('statuto.pdf');
        $informativa = $this->documento('informativa.pdf');
        $this->impostazioni(['documento_statuto' => $statuto->id, 'accetta_statuto' => true, 'documento_informativa' => $informativa->id]);
        $this->post('/a/faro/iscriviti', self::DATI + ['consensi' => [RegistroConsensi::CHIAVE_STATUTO => '1']])->assertSessionHasNoErrors();

        // Il file sparisce: il link resta, l'email parte lo stesso
        Storage::disk('local')->delete('prova/statuto.pdf');
        $this->confermaIscrizioneOspite(self::DATI['email'])->assertRedirect('/a/faro/iscriviti/ricevuta');
        $this->assertSame(['informativa.pdf'], array_column($this->riepilogo()->rawAttachments, 'name'));

        $statuto->update(['pubblico' => false]);
        $informativa->delete();
        $this->get('/a/faro/iscriviti')->assertOk()->assertDontSee('Statuto')->assertSee(route('privacy-policy.show', $this->associazione->id));
        $this->post('/a/faro/iscriviti', ['email' => 'anna@example.com'] + self::DATI)->assertRedirect('/a/faro/iscriviti/inviata');
        $this->assertSame(1, IscrizioneDaConfermare::query()->withoutGlobalScopes()->count());
        $this->assertSame([], $this->riepilogo()->rawAttachments);

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('configurazioni.index', ['section' => 'moduli']))->assertOk()->assertSee('non è più pubblico');
    }

    public function test_oltre_il_peso_e_per_i_formati_diversi_dal_pdf_restano_solo_i_link(): void
    {
        $meta = intdiv(DocumentiModulo::PESO_ALLEGATI, 2);
        $statuto = $this->documento('grande.pdf', "%PDF-1.4\n".str_repeat('a', $meta));
        $informativa = $this->documento('grande2.pdf', "%PDF-1.4\n".str_repeat('b', $meta));
        $servizio = app(DocumentiModulo::class);

        $this->impostazioni(['documento_statuto' => $statuto->id, 'documento_informativa' => $informativa->id]);
        $mail = $servizio->nellEmail(new MailMessage, $this->associazione, allega: true);
        $this->assertSame([], $mail->rawAttachments);
        $this->assertCount(2, $mail->introLines);

        $testo = $this->documento('statuto.docx', 'testo semplice');
        $this->impostazioni(['documento_statuto' => $testo->id]);
        $this->assertSame(['grande2.pdf'], array_column($servizio->nellEmail(new MailMessage, $this->associazione, allega: true)->rawAttachments, 'name'));
    }

    public function test_si_scelgono_solo_documenti_pubblici_della_propria_associazione(): void
    {
        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $salva = fn (string $id) => $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.moduli'), ['colore_primario' => '#112233', 'documento_statuto' => $id, 'documento_informativa' => $id, 'accetta_statuto' => '1']);

        foreach ([$this->documento('altrui.pdf', di: $altra)->id, $this->documento('interno.pdf', pubblico: false)->id, 'non-un-id'] as $sbagliato) {
            $salva($sbagliato)->assertSessionHasErrors(['documento_statuto', 'documento_informativa']);
        }

        $giusto = $this->documento('statuto.pdf');
        $salva($giusto->id)->assertSessionHasNoErrors();
        $mod = ModuliSettings::per($this->associazione->fresh());
        $this->assertSame([$giusto->id, true], [$mod->documento_statuto, $mod->accetta_statuto]);

        // Un id altrui finito nelle impostazioni resta muto
        $this->impostazioni(['documento_statuto' => $this->documento('altrui2.pdf', di: $altra)->id]);
        $this->assertNull(app(DocumentiModulo::class)->statuto($this->associazione));
    }

    public function test_la_pre_iscrizione_chiede_lo_statuto_e_registra_il_documento(): void
    {
        $statuto = $this->documento('statuto.pdf');
        $this->impostazioni(['documento_statuto' => $statuto->id, 'accetta_statuto' => true]);
        $url = route('preiscrizione.show', ['associazione' => $this->associazione->id]);
        $this->get($url)->assertOk()->assertSee('Ho letto e accetto lo Statuto')->assertSee('Ho letto l&#039;informativa sulla privacy', false);

        $dati = ['nome' => 'Ada', 'cognome' => 'Blu', 'email' => 'ada@example.com', 'privacy_consenso' => '1'];
        $this->post($url, $dati)->assertSessionHasErrors('consensi.'.RegistroConsensi::CHIAVE_STATUTO);
        $this->post($url, $dati + ['consensi' => [RegistroConsensi::CHIAVE_STATUTO => '1']])->assertSessionHasNoErrors();
        $this->assertSame('statuto.pdf', Consenso::query()->withoutGlobalScopes()->where('chiave', RegistroConsensi::CHIAVE_STATUTO)->sole()->documento_nome);

        // Con il mini-sito spento il documento non si aprirebbe: la casella non c'è
        $this->associazione->update(['frontend_pubblico_attivo' => false]);
        $this->get($url)->assertOk()->assertDontSee('Statuto');
    }

    public function test_i_documenti_pubblici_si_aprono_nel_browser_solo_se_sicuri(): void
    {
        $pdf = $this->documento('statuto.pdf');
        $apri = fn (Documento $d) => $this->get('/a/faro/trasparenza/'.$d->id.'/file');

        $risposta = $apri($pdf)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline;', (string) $risposta->headers->get('Content-Disposition'));
        $this->assertStringContainsString("script-src 'none'", (string) $risposta->headers->get('Content-Security-Policy'));
        $this->get('/a/faro/trasparenza/'.$pdf->id.'/download')->assertOk()->assertDownload('statuto.pdf');
        $this->get('/a/faro/trasparenza')->assertOk()->assertSee('/trasparenza/'.$pdf->id.'/file')->assertSee('/trasparenza/'.$pdf->id.'/download');

        $png = $this->documento('logo.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $this->assertStringContainsString('sandbox', (string) $apri($png)->assertHeader('Content-Type', 'image/png')->headers->get('Content-Security-Policy'));

        // HTML con il nome di un PDF: conta il contenuto, si scarica
        $finto = $this->documento('finto.pdf', '<!DOCTYPE html><html><script>alert(1)</script></html>');
        $this->assertStringStartsWith('attachment;', (string) $apri($finto)->assertOk()->headers->get('Content-Disposition'));

        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $apri($this->documento('interno.pdf', pubblico: false))->assertNotFound();
        $apri($this->documento('altrui.pdf', di: $altra))->assertNotFound();
        Storage::disk('local')->delete('prova/statuto.pdf');
        $apri($pdf)->assertNotFound();
    }
}
