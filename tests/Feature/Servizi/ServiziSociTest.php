<?php

namespace Tests\Feature\Servizi;

use App\Models\ArticoloMateriale;
use App\Models\ConsegnaMateriale;
use App\Models\Convenzione;
use App\Models\FirmaDocumento;
use App\Models\IscrizionePush;
use App\Models\RichiestaFirma;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Moduli\CodiceFirmaNotification;
use App\Notifications\Moduli\DocumentoDaFirmareNotification;
use App\Notifications\Moduli\DocumentoFirmatoNotification;
use App\Services\Comunicazione\NotifichePush;
use App\Services\Privacy\DatiPersonali;
use App\Services\Tessere\TesseraQrService;
use App\Services\Tessere\TesseraWallet;
use App\Settings\SmsSettings;
use App\Settings\WalletSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;
use ZipArchive;

class ServiziSociTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id, 'numero_socio' => '12', 'email' => 'ada@example.com', 'telefono' => '333 1234567']);
    }

    private function staff(): static
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    public function test_convenzioni_in_area_soci_e_sul_sito(): void
    {
        $sito = route('pubblico.convenzioni', $this->associazione->slug);
        $this->get($sito)->assertNotFound();
        $dati = ['nome' => 'Libreria', 'vantaggio' => '10% di sconto', 'al' => OraItaliana::giorno()->addMonth()->toDateString()];
        $this->staff()->post(route('convenzioni.store'), ['sito' => 'javascript:alert(1)'] + $dati)->assertSessionHasErrors('sito');
        $this->post(route('convenzioni.store'), $dati)->assertSessionHasNoErrors();
        $this->post(route('convenzioni.store'), ['nome' => 'Scaduta', 'al' => OraItaliana::giorno()->subDay()->toDateString()] + $dati)->assertSessionHasNoErrors();
        $convenzione = Convenzione::query()->where('nome', 'Libreria')->firstOrFail();
        $this->get($sito)->assertNotFound();
        $this->put(route('convenzioni.update', $convenzione), ['sul_sito' => 1] + $dati)->assertSessionHasNoErrors();
        $this->get($sito)->assertOk()->assertSee('10% di sconto')->assertDontSee('Scaduta');
        $this->get(route('convenzioni.edit', $convenzione))->assertOk();
        $this->get(route('scadenzario.index'))->assertSee('Scade la convenzione con Libreria');

        Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'stato' => Tessera::STATO_ATTIVA, 'data_scadenza' => OraItaliana::giorno()->addMonths(3)]);
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.convenzioni'))->assertOk()->assertSee('Libreria')->assertDontSee('Scaduta')->assertSee('data:image/png', false);
        $this->staff()->delete(route('convenzioni.destroy', $convenzione))->assertSessionHasNoErrors();
    }

    public function test_materiale_taglie_consegne_e_pezzi_da_ordinare(): void
    {
        $this->staff()->post(route('materiale.store'), ['nome' => 'Maglia', 'taglie' => 'S 1, M due pezzi'])->assertSessionHasErrors('taglie');
        $this->post(route('materiale.store'), ['nome' => 'Maglia', 'taglie' => 'S 1, 44 0', 'da_restituire' => 1])->assertSessionHasNoErrors();
        $maglia = ArticoloMateriale::query()->firstOrFail();
        $this->assertSame(['S', '44'], $maglia->nomiTaglie());
        $altro = $this->creaSocio(['numero_socio' => '13', 'stato' => Socio::STATO_ATTIVO]);

        $this->post(route('materiale.assegna', $maglia), ['chi' => 'numeri', 'numeri' => '12, 99', 'quantita' => 1])->assertSessionHasErrors('numeri');
        $this->post(route('materiale.assegna', $maglia), ['chi' => 'numeri', 'numeri' => '12', 'quantita' => 1])->assertSessionHasNoErrors();
        $this->post(route('materiale.assegna', $maglia), ['chi' => 'numeri', 'numeri' => '12 13', 'quantita' => 1, 'taglia' => 'S'])->assertSessionHas('success', 'Assegnato a 1 soci; 1 lo avevano già.');
        $sua = ConsegnaMateriale::query()->where('socio_id', $this->socio->id)->firstOrFail();
        $sue = ConsegnaMateriale::query()->where('socio_id', $altro->id)->firstOrFail();

        // Senza taglia non si consegna; la sceglie il socio, solo per il proprio materiale
        $this->put(route('materiale.consegne.update', [$maglia, $sua]), ['consegnato_il' => OraItaliana::oggi()->toDateString()])->assertSessionHasErrors('taglia');
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.materiale'))->assertOk()->assertSee('Maglia');
        $this->put(route('area-soci.materiale.taglia', $sua->id), ['taglia' => 'XXL'])->assertSessionHasErrors('taglia');
        $this->put(route('area-soci.materiale.taglia', $sua->id), ['taglia' => 'S'])->assertSessionHasNoErrors();
        $this->put(route('area-soci.materiale.taglia', $sue->id), ['taglia' => 'S'])->assertNotFound();

        $this->assertSame(['taglia' => 'S', 'acquistati' => 1, 'fuori' => 0, 'prenotati' => 2, 'da_ordinare' => 1], $maglia->fresh()->riepilogo()[0]);
        $this->staff()->put(route('materiale.consegne.update', [$maglia, $sua]), ['taglia' => 'S', 'consegnato_il' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
        $this->delete(route('materiale.consegne.destroy', [$maglia, $sua]))->assertNotFound();
        $this->delete(route('materiale.consegne.destroy', [$maglia, $sue]))->assertSessionHasNoErrors();
        $this->put(route('materiale.consegne.update', [$maglia, $sua]), ['taglia' => 'S', 'consegnato_il' => OraItaliana::oggi()->toDateString(), 'reso_il' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(0, $maglia->fresh()->riepilogo()[0]['fuori']);
        $this->get(route('materiale.show', $maglia))->assertOk()->assertSee('S 1, 44 0');
        $this->get(route('materiale.index'))->assertOk();
        $this->delete(route('materiale.destroy', $maglia))->assertSessionHas('error');
        $this->put(route('materiale.update', $maglia), ['nome' => 'Chiavi', 'taglie' => '15'])->assertSessionHasNoErrors();
        $this->assertSame([], $maglia->fresh()->nomiTaglie());
        $this->assertSame('Chiavi', app(DatiPersonali::class)->socio($this->socio)['materiale'][0]['articolo']);
    }

    public function test_firma_con_codice(): void
    {
        Storage::fake('media_private');
        Notification::fake();
        $pdf = UploadedFile::fake()->createWithContent('regolamento.pdf', "%PDF-1.4\n%prova\n%%EOF");
        $this->staff()->post(route('firme.store'), ['titolo' => 'Regolamento', 'scade_il' => OraItaliana::giorno()->addWeek()->toDateString(), 'file' => $pdf, 'chi' => 'numeri', 'numeri' => '12'])->assertSessionHasNoErrors();
        $firma = FirmaDocumento::query()->firstOrFail();
        Notification::assertSentTo($this->socio, DocumentoDaFirmareNotification::class);
        $richiesta = RichiestaFirma::query()->firstOrFail();
        $this->get(route('firme.show', $richiesta))->assertOk()->assertSee('In attesa');

        $link = fn (string $azione) => URL::temporarySignedRoute('firma.'.$azione, now()->addDay(), ['firma' => $firma->id]);
        $this->get(route('firma.show', $firma->id))->assertForbidden();
        $this->get($link('show'))->assertOk()->assertSee('Regolamento')->assertDontSee('per SMS');
        $this->get($link('documento'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->post($link('codice'), ['canale' => 'sms'])->assertSessionHasErrors('canale');
        $this->post($link('codice'), ['canale' => 'email'])->assertRedirect()->assertSessionHas('success', 'Codice inviato per email.');
        $codice = null;
        Notification::assertSentOnDemand(CodiceFirmaNotification::class, function (CodiceFirmaNotification $n, array $canali, AnonymousNotifiable $a) use (&$codice): bool {
            $codice = $n->codice;

            return $a->routes['mail'] === 'ada@example.com';
        });
        $this->assertStringNotContainsString($codice, (string) $firma->fresh()->codice);

        $dati = ['firmatario' => 'Ada Neri', 'in_qualita_di' => 'interessato', 'letto' => 1];
        $sbagliato = $codice === '000000' ? '111111' : '000000';
        // L'errore torna al modulo anche se l'ultima pagina aperta è il PDF
        $this->get($link('documento'));
        $this->assertStringContainsString('/firma/'.$firma->id.'?', (string) $this->post($link('firma'), ['codice' => $sbagliato] + $dati)->headers->get('Location'));
        for ($i = 0; $i < 4; $i++) {
            $this->post($link('firma'), ['codice' => $sbagliato] + $dati)->assertSessionHasErrors('codice');
        }
        // Dopo cinque errori il codice giusto non vale più
        $this->post($link('firma'), ['codice' => $codice] + $dati)->assertSessionHasErrors('codice');
        $this->travel(2)->minutes();
        $this->post($link('codice'), ['canale' => 'email'])->assertSessionHasNoErrors();
        $codice = Notification::sent(new AnonymousNotifiable, CodiceFirmaNotification::class)->last()->codice;
        $this->post($link('firma'), ['codice' => $codice, 'letto' => 0] + $dati)->assertSessionHasErrors('letto');
        // Chi firma può essere collegato come staff di un'altra associazione
        $altrove = Utente::factory()->adminAssociazione()->create();
        $this->actingAs($altrove)->withSession(['associazione_id' => $altrove->associazione_id]);
        $this->post($link('firma'), ['codice' => $codice] + $dati)->assertSessionHasNoErrors();
        Notification::assertSentTo($this->socio, DocumentoFirmatoNotification::class);
        $this->assertNotNull($firma->fresh()->firmato_il);
        // Salvata in UTC, la firma si legge all'ora italiana: qui è già il giorno dopo
        $firma->fresh()->forceFill(['firmato_il' => '2027-07-10 22:30:15'])->save();
        $this->get($link('show'))->assertSee('11/07/2027 00:30');
        $this->staff()->get(route('firme.show', $richiesta))->assertSee('Firmato il 11/07/2027 00:30');
        $this->assertStringContainsString('11/07/2027 00:30:15', view('documenti-verbali-scadenze.firme.pdf', ['richiesta' => $richiesta, 'firme' => $richiesta->firme()->get(), 'associazione' => $this->socio->associazione, 'logoImg' => ''])->render());
        $this->assertStringContainsString('11/07/2027 alle 00:30', implode(' ', (new DocumentoFirmatoNotification($firma->fresh()))->toMail($this->socio)->introLines));
        $this->post($link('rifiuta'))->assertNotFound();

        $this->staff()->get(route('firme.pdf', $richiesta))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('firme.download', $richiesta))->assertOk();
        $this->delete(route('firme.destroy', $richiesta))->assertSessionHas('error');
        $this->get(route('firme.index'))->assertSee('1 su 1');
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.firme'))->assertOk()->assertSee('Firmato il');
        $esportati = app(DatiPersonali::class)->socio($this->socio)['documenti_firmati'][0];
        $this->assertSame('Regolamento', $esportati['documento']);
        $this->assertArrayNotHasKey('codice', $esportati);

        // Un file cambiato dopo l'invio non si mostra né si firma
        $richiesta->update(['impronta' => str_repeat('0', 64)]);
        $this->get($link('documento'))->assertNotFound();
    }

    public function test_codice_di_firma_per_sms(): void
    {
        $this->staff()->post(route('configurazioni.sms'), ['account' => 'AC'.str_repeat('a', 32), 'token' => 'segreto', 'mittente' => 'Circolo'])->assertSessionHasNoErrors();
        $this->get(route('configurazioni.index', ['section' => 'sms']))->assertOk()->assertDontSee('segreto');
        $this->assertTrue($this->associazione->fresh()->impostazioni(SmsSettings::class)->configurata());
        $richiesta = RichiestaFirma::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Privacy', 'impronta' => str_repeat('0', 64), 'scade_il' => OraItaliana::giorno()->addDay()]);
        $firma = FirmaDocumento::create(['associazione_id' => $this->associazione->id, 'richiesta_id' => $richiesta->id, 'socio_id' => $this->socio->id]);

        Http::fake(['api.twilio.com/*' => Http::sequence()->push(['sid' => 'SM1'], 201)->push(['code' => 21211], 400)]);
        $link = URL::temporarySignedRoute('firma.codice', now()->addDay(), ['firma' => $firma->id]);
        $this->post($link, ['canale' => 'sms'])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => $r['To'] === '+393331234567' && $r['From'] === 'Circolo' && preg_match('/Codice \d{6} /', $r['Body']) === 1 && $r->hasHeader('Authorization', 'Basic '.base64_encode('AC'.str_repeat('a', 32).':segreto')));
        $this->post($link, ['canale' => 'sms'])->assertSessionHasErrors('canale');
    }

    /** Vettore di prova della RFC 8291, sezione 5. */
    public function test_cifratura_push_come_nella_rfc(): void
    {
        $b = NotifichePush::daBase64(...);
        $corpo = NotifichePush::cifra(
            'When I grow up, I want to be a watermelon',
            $b('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'),
            $b('BTBZMqHH6r4Tts7J_aSIgg'),
            $b('DGv6ra1nlYgDCS1FRnbzlw'),
            NotifichePush::privata($b('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw')),
        );

        $this->assertSame('DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN', rtrim(strtr(base64_encode($corpo), '+/', '-_'), '='));
    }

    public function test_push_insieme_alle_email(): void
    {
        $chiavi = ['p256dh' => 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', 'auth' => 'BTBZMqHH6r4Tts7J_aSIgg'];
        $this->actingAs($this->socio, 'socio');
        // Il server chiama solo i servizi push dei browser
        foreach (['https://169.254.169.254/x', 'http://fcm.googleapis.com/x', 'https://fcm.googleapis.com.esempio.it/x', 'https://fcm.googleapis.com:8080/x', 'https://a@fcm.googleapis.com/x'] as $falso) {
            $this->postJson(route('area-soci.push.store'), ['endpoint' => $falso, 'keys' => $chiavi])->assertUnprocessable();
        }
        $this->postJson(route('area-soci.push.store'), ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => $chiavi])->assertOk();
        $this->get(route('area-soci.profilo'))->assertOk()->assertSee('Disattiva ovunque (1)');

        Http::fake(['fcm.googleapis.com/*' => Http::sequence()->push('', 201)->push('', 410)]);
        $richiesta = RichiestaFirma::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Statuto', 'impronta' => str_repeat('0', 64), 'scade_il' => OraItaliana::giorno()->addDay()]);
        $firma = FirmaDocumento::create(['associazione_id' => $this->associazione->id, 'richiesta_id' => $richiesta->id, 'socio_id' => $this->socio->id]);
        $this->socio->notify(new DocumentoDaFirmareNotification($firma));

        // Una sola per dispositivo
        Http::assertSentCount(1);
        Http::assertSent(function (Request $r): bool {
            $this->assertSame('aes128gcm', $r->header('Content-Encoding')[0]);
            $this->assertMatchesRegularExpression('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]{86}), k=([\w-]{87})$/', $r->header('Authorization')[0]);
            preg_match('/t=([\w-]+\.[\w-]+)\.([\w-]+), k=([\w-]+)/', $r->header('Authorization')[0], $m);
            // La firma ES256 torna con la chiave pubblica dichiarata
            $firma = NotifichePush::daBase64($m[2]);
            $intero = function (string $v): string {
                $v = ltrim($v, "\0");
                $v = ord($v[0]) > 127 ? "\0".$v : $v;

                return "\x02".chr(strlen($v)).$v;
            };
            $corpo = $intero(substr($firma, 0, 32)).$intero(substr($firma, 32));
            $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').NotifichePush::daBase64($m[3])), 64, "\n").'-----END PUBLIC KEY-----';

            return openssl_verify($m[1], "\x30".chr(strlen($corpo)).$corpo, $pem, OPENSSL_ALGO_SHA256) === 1;
        });
        // Dispositivo sparito: l'iscrizione si cancella
        $this->socio->notify(new DocumentoDaFirmareNotification($firma));
        $this->assertSame(0, IscrizionePush::allTenants()->count());
    }

    public function test_tessera_nei_wallet(): void
    {
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'stato' => Tessera::STATO_ATTIVA, 'data_scadenza' => OraItaliana::giorno()->addMonths(3)]);
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.tessere'))->assertOk()->assertDontSee('Wallet');
        $this->get(route('area-soci.tessere.wallet', $tessera))->assertNotFound();

        [$google, $intermedio, $p12] = $this->chiavi();
        $json = json_encode(['type' => 'service_account', 'client_email' => 'wallet@example.iam.gserviceaccount.com', 'private_key' => $google]);
        $dati = fn (string $password) => [
            'google_emittente' => '3388000000012345678',
            'google_chiave' => UploadedFile::fake()->createWithContent('chiave.json', $json),
            'apple_p12' => UploadedFile::fake()->createWithContent('pass.p12', $p12),
            'apple_password' => $password,
            'apple_intermedio' => UploadedFile::fake()->createWithContent('wwdr.cer', base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $intermedio))),
        ];
        $this->staff()->post(route('configurazioni.wallet'), $dati('sbagliata'))->assertSessionHasErrors('wallet');
        $this->post(route('configurazioni.wallet'), $dati('prova'))->assertSessionHasNoErrors();
        $impostazioni = $this->associazione->fresh()->impostazioni(WalletSettings::class);
        $this->assertSame(['pass.it.esempio.tessera', 'TEAM123456'], [$impostazioni->apple_pass, $impostazioni->apple_team]);
        $this->assertStringContainsString('PRIVATE KEY', Crypt::decryptString($impostazioni->apple_chiavi_cifrate));
        $this->get(route('configurazioni.index', ['section' => 'wallet']))->assertOk()->assertSee('pass.it.esempio.tessera')->assertDontSee('PRIVATE KEY');

        $url = app(TesseraQrService::class)->verificationUrl($tessera);
        $link = app(TesseraWallet::class)->linkGoogle($tessera->fresh());
        [$testa, $corpo, $firma] = explode('.', substr((string) $link, strlen('https://pay.google.com/gp/v/save/')));
        $this->assertSame(1, openssl_verify("$testa.$corpo", NotifichePush::daBase64($firma), openssl_pkey_get_details(openssl_pkey_get_private($google))['key'], OPENSSL_ALGO_SHA256));
        $this->assertSame($url, json_decode(NotifichePush::daBase64($corpo), true)['payload']['genericObjects'][0]['barcode']['value']);
        $this->assertLessThan(1800, strlen((string) $link));

        $this->actingAs($this->socio->fresh(), 'socio')->get(route('area-soci.tessere'))->assertSee('Aggiungi ad Apple Wallet')->assertSee('Aggiungi a Google Wallet');
        $pass = $this->get(route('area-soci.tessere.wallet', $tessera))->assertOk()->assertHeader('Content-Type', 'application/vnd.apple.pkpass')->getContent();
        $cartella = sys_get_temp_dir().'/wallet-test-'.uniqid();
        mkdir($cartella);
        file_put_contents("$cartella/pass.zip", $pass);
        file_put_contents("$cartella/ca.pem", $intermedio);
        $zip = new ZipArchive;
        $zip->open("$cartella/pass.zip");
        $zip->extractTo($cartella);
        $manifest = json_decode(file_get_contents("$cartella/manifest.json"), true);
        $this->assertSame(sha1_file("$cartella/pass.json"), $manifest['pass.json']);
        $this->assertSame(['icon.png', 'icon@2x.png', 'icon@3x.png', 'pass.json'], collect($manifest)->keys()->sort()->values()->all());
        $this->assertSame($url, json_decode(file_get_contents("$cartella/pass.json"), true)['barcodes'][0]['message']);
        $this->assertTrue(openssl_cms_verify("$cartella/manifest.json", OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED | OPENSSL_CMS_NOVERIFY, null, ["$cartella/ca.pem"], null, null, null, "$cartella/signature", OPENSSL_ENCODING_DER));
        array_map(unlink(...), glob("$cartella/*"));
        rmdir($cartella);

        // Una tessera di un altro o scaduta non si scarica
        $altra = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id]);
        $this->get(route('area-soci.tessere.wallet', $altra))->assertNotFound();
        $tessera->update(['data_scadenza' => OraItaliana::giorno()->subDay()]);
        $this->get(route('area-soci.tessere.wallet', $tessera))->assertNotFound();
    }

    /**
     * Chiave Google e una catena finta come quella di Apple.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function chiavi(): array
    {
        $rsa = fn () => openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($rsa(), $google);
        $chiaveCa = $rsa();
        $ca = openssl_csr_sign(openssl_csr_new(['commonName' => 'WWDR di prova'], $chiaveCa), null, $chiaveCa, 30);
        openssl_x509_export($ca, $intermedio);
        $chiave = $rsa();
        // Numero di serie diverso dall'autorità, o la verifica sceglie la chiave sbagliata
        $certificato = openssl_csr_sign(openssl_csr_new(['UID' => 'pass.it.esempio.tessera', 'commonName' => 'Pass', 'organizationalUnitName' => 'TEAM123456'], $chiave), $ca, $chiaveCa, 30, null, 2);
        openssl_pkcs12_export($certificato, $p12, $chiave, 'prova');

        return [$google, $intermedio, $p12];
    }
}
