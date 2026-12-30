<?php

namespace Tests\Feature\Privacy;

use App\Models\Accesso;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\NotaSocio;
use App\Models\Quota;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Privacy\DatiPersonaliPronti;
use App\Services\Privacy\AnonimizzaSocio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;
use ZipArchive;

class DatiPersonaliTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('personal-data-exports');
        Storage::fake('local');
        Notification::fake();

        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->socio = Socio::factory()->conAccessoAreaSoci()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Giulia',
            'cognome' => 'Bianchi',
            'note' => 'Nota riservata della segreteria',
        ]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');

        parent::tearDown();
    }

    /**
     * @return array{0: string, 1: DatiPersonaliPronti}
     */
    private function archivioNotificato(object $titolare): array
    {
        $notifica = null;
        Notification::assertSentTo($titolare, DatiPersonaliPronti::class, function (DatiPersonaliPronti $n) use (&$notifica) {
            $notifica = $n;

            return true;
        });

        return [$notifica->zipFilename, $notifica];
    }

    /**
     * @return array<string, string> nome nel file ZIP => contenuto
     */
    private function contenutoZip(string $file): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('personal-data-exports')->path($file)) === true);
        $contenuto = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nome = (string) $zip->getNameIndex($i);
            $contenuto[$nome] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $contenuto;
    }

    public function test_il_socio_riceve_l_archivio_completo_via_email(): void
    {
        NotaSocio::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'testo' => 'Ha chiesto lo sconto famiglia']);
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'anno' => 2026, 'data_pagamento' => '2026-03-01']);
        // Quota pagata in contanti prima della 0.11.1: la colonna dello stato era rimasta indietro
        Quota::query()->withoutGlobalScopes()->whereKey($quota->id)->toBase()->update(['stato' => Quota::STATO_DA_PAGARE]);
        Storage::disk('local')->put('documenti_soci/carta.pdf', 'contenuto-documento');
        DocumentoSocio::create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio->id,
            'nome_file' => 'carta identità.pdf',
            'percorso_file' => 'documenti_soci/carta.pdf',
            'tipo_documento' => 'identita',
        ]);

        $this->actingAs($this->socio, 'socio')
            ->post(route('area-soci.dati-personali.richiedi'))
            ->assertRedirect()
            ->assertSessionHas('success');

        [$file] = $this->archivioNotificato($this->socio);
        $this->assertStringStartsWith($this->socio->id.'_', $file);
        $contenuto = $this->contenutoZip($file);

        $this->assertArrayHasKey('dati.json', $contenuto);
        $this->assertStringStartsWith('%PDF', $contenuto['riepilogo.pdf']);
        $documenti = array_values(array_filter(array_keys($contenuto), fn ($n) => str_starts_with($n, 'documenti/')));
        $this->assertCount(1, $documenti);
        $this->assertSame('contenuto-documento', $contenuto[$documenti[0]]);

        $dati = json_decode($contenuto['dati.json'], true);
        $this->assertSame('Giulia', $dati['anagrafica']['nome']);
        $this->assertSame($this->associazione->nome, $dati['associazione']);
        $this->assertSame(2026, $dati['quote'][0]['anno']);
        $this->assertSame(Quota::STATO_PAGATA, $dati['quote'][0]['stato']);
        $this->assertSame($documenti[0], $dati['documenti'][0]['file_nell_archivio']);

        // Niente segreti; le note interne della segreteria ci sono (art. 15 GDPR)
        $this->assertStringNotContainsString('password', $contenuto['dati.json']);
        $this->assertStringNotContainsString('token', $contenuto['dati.json']);
        $this->assertSame('Nota riservata della segreteria', $dati['note_interne'][0]['testo']);
        $this->assertSame('Ha chiesto lo sconto famiglia', $dati['note_interne'][1]['testo']);
        $this->assertSame('Nota della segreteria', $dati['note_interne'][1]['tipo']);

        $this->assertDatabaseHas('activity_log', ['subject_id' => $this->socio->id, 'event' => 'dati_personali_richiesti']);
    }

    /** @return array<string, mixed> */
    private function accesso(Socio|Account $persona, string $guard, string $ip): array
    {
        return ['associazione_id' => $this->associazione->id, 'guard' => $guard, 'autenticabile_type' => $persona->getMorphClass(), 'autenticabile_id' => $persona->id, 'email_tentata' => $persona->email, 'esito' => Accesso::ESITO_LOGIN, 'ip' => $ip, 'user_agent' => 'Firefox'];
    }

    public function test_accessi_e_giustificativi_dei_rimborsi_sono_nell_archivio(): void
    {
        Storage::fake('media_private');
        $altro = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $account->forceFill(['socio_id' => $this->socio->id])->save();
        Accesso::create($this->accesso($this->socio, 'socio', '203.0.113.1'));
        Accesso::create($this->accesso($account, 'account', '203.0.113.2'));
        Accesso::create($this->accesso($altro, 'socio', '203.0.113.3'));

        $crea = fn (Socio $socio): RimborsoSpese => RimborsoSpese::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'tipo' => RimborsoSpese::TIPO_SPESE, 'descrizione' => 'Trasferta', 'voci' => [], 'totale' => 12.5, 'stato' => RimborsoSpese::STATO_PAGATO]);
        $rimborso = $crea($this->socio);
        $rimborso->addMediaFromString('scontrino')->usingFileName('a1.pdf')->withCustomProperties(['nome_originale' => 'Scontrino treno.pdf'])->toMediaCollection(RimborsoSpese::COLLEZIONE_ALLEGATI);
        $rimborso->addMediaFromString('nota spese')->usingFileName('b2.pdf')->toMediaCollection(RimborsoSpese::COLLEZIONE_DISTINTA);
        $crea($altro)->addMediaFromString('non suo')->usingFileName('c3.pdf')->toMediaCollection(RimborsoSpese::COLLEZIONE_ALLEGATI);
        $crea($this->socio);

        $this->actingAs($this->socio, 'socio')->post(route('area-soci.dati-personali.richiedi'))->assertSessionHas('success');
        $contenuto = $this->contenutoZip($this->archivioNotificato($this->socio)[0]);
        $dati = json_decode($contenuto['dati.json'], true);

        $this->assertSame(['203.0.113.1'], array_column($dati['accessi'], 'ip'));
        $this->assertSame(['created_at', 'esito', 'ip', 'user_agent'], collect($dati['accessi'][0])->keys()->sort()->values()->all());
        $this->assertSame(['203.0.113.2'], array_column($dati['account_collegati'][0]['accessi'], 'ip'));

        $file = collect($dati['rimborsi_spese'])->keyBy('id');
        $base = 'rimborsi/'.$rimborso->id.'/';
        $this->assertEqualsCanonicalizing([['percorso' => $base.'a1.pdf', 'nome_originale' => 'Scontrino treno.pdf'], ['percorso' => $base.'b2.pdf', 'nome_originale' => 'b2.pdf']], $file[$rimborso->id]['file_nell_archivio']);
        $this->assertSame([], $file->except($rimborso->id)->sole()['file_nell_archivio']);
        $this->assertSame(['scontrino', 'nota spese'], [$contenuto[$base.'a1.pdf'], $contenuto[$base.'b2.pdf']]);
        $this->assertCount(2, array_filter(array_keys($contenuto), fn (string $n): bool => str_starts_with($n, 'rimborsi/')));
    }

    /** Un anno di accessi, uno per tabella, riempirebbe la memoria di molti hosting. */
    public function test_nel_pdf_solo_gli_ultimi_accessi_e_in_json_tutti(): void
    {
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $account->forceFill(['socio_id' => $this->socio->id])->save();
        foreach (range(1, 25) as $n) {
            $this->travelTo(now()->addMinute());
            Accesso::create($this->accesso($this->socio, 'socio', '203.0.113.'.$n));
            Accesso::create($this->accesso($account, 'account', '198.51.100.'.$n));
        }
        $pdf = [];
        View::composer('privacy.dati-personali-pdf', function ($vista) use (&$pdf): void {
            $pdf = $vista->getData()['dati'];
        });

        $this->actingAs($this->socio, 'socio')->post(route('area-soci.dati-personali.richiedi'))->assertSessionHas('success');
        $dati = json_decode($this->contenutoZip($this->archivioNotificato($this->socio)[0])['dati.json'], true);
        $this->assertCount(25, $dati['accessi']);
        $this->assertCount(25, $dati['account_collegati'][0]['accessi']);
        foreach ([$pdf['accessi'], $pdf['account_collegati'][0]['accessi']] as $i => $righe) {
            $this->assertCount(21, $righe);
            $this->assertStringContainsString('In tutto 25', $righe[0]);
            $this->assertStringContainsString(['203.0.113.25', '198.51.100.25'][$i], $righe[1]);
        }
    }

    public function test_ridurre_o_eliminare_un_socio_toglie_i_suoi_accessi(): void
    {
        $resta = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        Accesso::create($this->accesso($resta, 'socio', '203.0.113.9'));
        $quanti = fn (Socio $s): int => Accesso::allTenants()->where('autenticabile_id', $s->id)->count();

        Accesso::create($this->accesso($this->socio, 'socio', '203.0.113.1'));
        app(AnonimizzaSocio::class)->riduci($this->socio);
        $this->assertSame(0, $quanti($this->socio));

        $eliminato = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        Accesso::create($this->accesso($eliminato, 'socio', '203.0.113.2'));
        // Nel cestino si può ancora ripristinare
        $eliminato->delete();
        $this->assertSame(1, $quanti($eliminato));
        $eliminato->forceDelete();
        $this->assertSame([0, 1], [$quanti($eliminato), $quanti($resta)]);
    }

    public function test_una_sola_richiesta_ogni_24_ore(): void
    {
        $this->actingAs($this->socio, 'socio')->post(route('area-soci.dati-personali.richiedi'))->assertSessionHas('success');
        $this->actingAs($this->socio, 'socio')->post(route('area-soci.dati-personali.richiedi'))->assertSessionHas('error');

        Notification::assertSentToTimes($this->socio, DatiPersonaliPronti::class, 1);
    }

    public function test_il_link_scarica_solo_per_il_titolare_autenticato(): void
    {
        $this->actingAs($this->socio, 'socio')->post(route('area-soci.dati-personali.richiedi'));
        [$file, $notifica] = $this->archivioNotificato($this->socio);

        $mail = $notifica->toMail($this->socio);
        $url = $mail->actionUrl;
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').'/area-soci/dati-personali/', $url);
        $percorso = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

        $this->actingAs($this->socio, 'socio')->get($percorso)->assertOk()->assertDownload('dati-personali.zip');

        // Un altro socio con il link valido
        $altro = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($altro, 'socio')->get($percorso)->assertForbidden();

        // Senza firma o con firma alterata
        $this->actingAs($this->socio, 'socio')->get('/area-soci/dati-personali/'.$file)->assertForbidden();
        $this->actingAs($this->socio, 'socio')->get(str_replace('signature=', 'signature=0', $percorso))->assertForbidden();

        // Archivio scaduto e cancellato
        Storage::disk('personal-data-exports')->delete($file);
        $this->actingAs($this->socio, 'socio')->get($percorso)->assertNotFound();
    }

    public function test_l_account_riceve_e_scarica_il_proprio_archivio(): void
    {
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Paolo']);

        $this->actingAs($account, 'account')
            ->post('/a/'.$this->associazione->slug.'/account/privacy/archivio')
            ->assertSessionHas('success');

        [$file, $notifica] = $this->archivioNotificato($account);
        $dati = json_decode($this->contenutoZip($file)['dati.json'], true);
        $this->assertSame('Paolo', $dati['profilo']['nome']);
        $this->assertArrayNotHasKey('password', $dati['profilo']);

        $url = $notifica->toMail($account)->actionUrl;
        $percorso = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->assertStringContainsString('/a/'.$this->associazione->slug.'/account/privacy/archivio/', $percorso);
        $this->actingAs($account, 'account')->get($percorso)->assertOk();
    }

    public function test_la_segreteria_scarica_l_archivio_del_socio_della_propria_associazione(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);

        $risposta = $this->actingAs($admin)->get(route('soci.dati-personali', $this->socio));
        $risposta->assertOk();
        $this->assertStringContainsString('dati-personali-bianchi-giulia.zip', (string) $risposta->headers->get('content-disposition'));
        $this->assertStringStartsWith('PK', $risposta->streamedContent());
        $this->assertDatabaseHas('activity_log', ['subject_id' => $this->socio->id, 'event' => 'dati_personali_esportati']);

        $altroAdmin = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->actingAs($altroAdmin)->get(route('soci.dati-personali', $this->socio))->assertNotFound();
    }
}
