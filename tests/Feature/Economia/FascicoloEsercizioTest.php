<?php

namespace Tests\Feature\Economia;

use App\Jobs\PreparaEsportazione;
use App\Models\Associazione;
use App\Models\CompensoIstruttore;
use App\Models\Conto;
use App\Models\Esportazione;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Giroconto;
use App\Models\Istruttore;
use App\Models\Movimento;
use App\Models\RigaBanca;
use App\Models\Sede;
use App\Models\Utente;
use App\Models\Verbale;
use App\Notifications\Economia\FascicoloNotification;
use App\Services\Economia\FascicoloEsercizio;
use App\Services\Sistema\CronDiRiserva;
use App\Settings\EnteSettings;
use App\Support\Media\CaricaAllegato;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Mockery\MockInterface;
use Tests\TestCase;
use ZipArchive;

/**
 * Fascicolo dell'esercizio: tutti i documenti e solo quelli del periodo, dell'
 * associazione e di chi li può vedere; preparato in coda, scaricato con password
 * e codice da chi l'ha chiesto.
 */
class FascicoloEsercizioTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private const CONFERMA = ['password' => 'Password-di-prova-1', 'codice' => '123 456'];

    private Utente $revisore;

    private Conto $banca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-04-10 09:00:00');
        Storage::fake('local');
        Storage::fake('media_private');
        Notification::fake();
        $this->mock(TwoFactorAuthenticationProvider::class, fn (MockInterface $m) => $m->shouldReceive('verify')->andReturnUsing(fn (string $segreto, string $codice): bool => $codice === '123456'));
        $this->configuraTenant();
        $this->banca = Conto::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Banca Etica', 'tipo' => 'banca', 'saldo_iniziale' => 1000, 'saldo_dal' => '2025-12-31']);
        $this->revisore = $this->staff('revisore');
        $this->come($this->revisore);
    }

    private function staff(string $carica): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);

        return $this->conCodice($utente, $carica);
    }

    private function conCodice(Utente $utente, string $carica): Utente
    {
        $utente->forceFill(['password_hash' => 'Password-di-prova-1', 'two_factor_secret' => encrypt('SEGRETO'), 'two_factor_confirmed_at' => now()])->save();
        $utente->syncRoles([$carica]);

        return $utente;
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente->fresh())->withSession(['associazione_id' => $utente->associazione_id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function movimento(array $dati): Movimento
    {
        return Movimento::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'conto_id' => $this->banca->id, 'categoria_id' => null, 'importo' => 10]);
    }

    private function pdf(string $testo): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('documento.pdf', "%PDF-1.4\n%{$testo}\n%%EOF");
    }

    /** @param  array<string, mixed>  $dati */
    private function fatturaRicevuta(array $dati): FatturaRicevuta
    {
        return FatturaRicevuta::query()->create($dati + ['associazione_id' => $this->associazione->id, 'fornitore' => 'Tipografia Rossi', 'numero' => 'A1', 'data' => '2026-05-10', 'totale' => 61]);
    }

    private function chiedi(int $anno = 2026): Esportazione
    {
        $this->post(route('fascicolo.store'), ['anno' => $anno, 'modello' => 'D'] + self::CONFERMA)->assertSessionHasNoErrors()->assertRedirect(route('fascicolo.index'));

        return Esportazione::query()->where('tipo', Esportazione::FASCICOLO)->latest()->orderByDesc('id')->firstOrFail();
    }

    private function apri(Esportazione $fascicolo): ZipArchive
    {
        $this->assertSame('pronta', $fascicolo->refresh()->stato);
        $risposta = $this->post(route('fascicolo.scarica', $fascicolo), self::CONFERMA)->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($risposta->baseResponse->getFile()->getPathname()));

        return $zip;
    }

    /** @return list<string> */
    private function nomi(ZipArchive $zip): array
    {
        $nomi = array_map(fn (int $i): string => (string) $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        sort($nomi);

        return $nomi;
    }

    public function test_c_e_tutto_quello_dell_esercizio_e_niente_altro(): void
    {
        $carta = $this->movimento(['descrizione' => 'Carta e penne', 'data' => '2026-03-05', 'importo' => 12.5]);
        CaricaAllegato::su($carta, $this->pdf('scontrino'));
        $this->movimento(['descrizione' => '=cmd()', 'data' => '2026-12-31', 'tipo' => 'entrata', 'importo' => 100]);
        $this->movimento(['descrizione' => 'Di quest\'anno', 'data' => '2027-01-01']);
        // Pagata nell'esercizio: il file sta con il movimento, una volta sola
        $pagata = $this->fatturaRicevuta(['numero' => 'A1', 'pagata_il' => '2026-06-01']);
        CaricaAllegato::su($pagata, $this->pdf('fattura pagata'));
        $this->movimento(['descrizione' => 'Volantini', 'data' => '2026-06-01', 'importo' => 61, 'origine_type' => $pagata->getMorphClass(), 'origine_id' => $pagata->id]);
        $daPagare = $this->fatturaRicevuta(['numero' => 'A2', 'data' => '2026-12-20']);
        CaricaAllegato::su($daPagare, $this->pdf('fattura da pagare'));
        $cassa = Conto::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Cassa', 'tipo' => 'cassa', 'saldo_iniziale' => 0, 'saldo_dal' => '2025-12-31']);
        Giroconto::query()->create(['associazione_id' => $this->associazione->id, 'da_conto_id' => $this->banca->id, 'a_conto_id' => $cassa->id, 'data' => '2026-02-01', 'importo' => 50]);
        RigaBanca::query()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-03-06', 'importo' => -12.5, 'descrizione' => 'POS cartoleria', 'impronta' => 'x1', 'stato' => RigaBanca::STATO_ABBINATA, 'movimento_id' => $carta->id]);
        FatturaEmessa::query()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-07-01', 'righe' => [], 'aliquota_iva' => 0, 'cliente' => ['nome' => 'Lucia Bianchi', 'indirizzo' => 'Via Riservata 3', 'codice_fiscale' => 'BNCLCU80A41H501X']])
            ->forceFill(['stato' => FatturaEmessa::STATO_EMESSA, 'anno' => 2026, 'numero' => 3, 'totale' => 250, 'xml' => '<x>BNCLCU80A41H501X</x>'])->saveQuietly();
        $istruttore = Istruttore::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Neri', 'codice_fiscale' => 'NREDAA80A41H501Z']);
        foreach (['2026-11-30' => '2026-12-15', '2026-12-31' => '2027-01-20', '2026-10-31' => null] as $fine => $pagato) {
            CompensoIstruttore::query()->create(['associazione_id' => $this->associazione->id, 'istruttore_id' => $istruttore->id, 'periodo_dal' => '2026-10-01', 'periodo_al' => $fine, 'importo_ore' => 120, 'importo_totale' => 120, 'data_pagamento' => $pagato]);
        }
        // Un'altra associazione con gli stessi periodi
        $altra = Associazione::factory()->create();
        Movimento::factory()->create(['associazione_id' => $altra->id, 'descrizione' => 'Altrui', 'data' => '2026-03-05', 'categoria_id' => null]);

        $fascicolo = $this->chiedi();
        Notification::assertSentTo($this->revisore, FascicoloNotification::class, fn ($n): bool => $n->esito === 'pronta' && $n->esercizio === '2026');
        $zip = $this->apri($fascicolo);
        $this->assertSame([
            'LEGGIMI.txt', 'compensi.csv', 'conto-01-banca-etica.csv', 'conto-02-cassa.csv', 'estratto-banca.csv',
            'fatture-emesse.csv', 'fatture-emesse/2026-0003.pdf', 'fatture-ricevute.csv', 'fatture-ricevute/2026-12-20_0002-1_tipografia-rossi.pdf',
            'giustificativi/2026-03-05_0001-1_carta-e-penne.pdf', 'giustificativi/2026-06-01_0002-1_volantini.pdf', 'prima-nota.csv', 'rendiconto.pdf',
        ], $this->nomi($zip));
        $this->assertStringContainsString('fattura pagata', (string) $zip->getFromName('giustificativi/2026-06-01_0002-1_volantini.pdf'));
        $this->assertStringStartsWith('%PDF', (string) $zip->getFromName('rendiconto.pdf'));

        $primaNota = (string) $zip->getFromName('prima-nota.csv');
        $this->assertStringContainsString('2026-03-05_0001-1_carta-e-penne.pdf', $primaNota);
        $this->assertStringContainsString("'=cmd()", $primaNota);
        $this->assertStringContainsString('26,50', $primaNota);
        $this->assertStringNotContainsString('Di quest', $primaNota);
        $this->assertStringNotContainsString('Altrui', $primaNota);
        // 1000 − 12,50 − 61 + 100 − 50 di giroconto
        $this->assertStringContainsString('976,50', (string) $zip->getFromName('conto-01-banca-etica.csv'));
        $this->assertStringContainsString('POS cartoleria', (string) $zip->getFromName('estratto-banca.csv'));
        $compensi = (string) $zip->getFromName('compensi.csv');
        $this->assertStringContainsString('30/11/2026', $compensi);
        $this->assertStringContainsString('31/10/2026', $compensi);
        $this->assertStringNotContainsString('31/12/2026', $compensi);
        // Il revisore non vede codici fiscali: negli elenchi non ci sono e il file XML manca
        foreach (['compensi.csv', 'fatture-emesse.csv'] as $elenco) {
            $this->assertStringNotContainsString('Codice fiscale', (string) $zip->getFromName($elenco));
        }
        $this->assertStringContainsString('Mancano codici fiscali', (string) $zip->getFromName('LEGGIMI.txt'));
        $this->assertStringContainsString('non è ancora chiuso', (string) $zip->getFromName('LEGGIMI.txt'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'accessi', 'causer_id' => $this->revisore->id, 'event' => 'scaricato']);
        // Restano solo gli ZIP
        $this->assertSame([$fascicolo->cartella().'/parte-1.zip'], Storage::disk('local')->allFiles($fascicolo->cartella()));

        // L'amministratore ha anche quelli
        $this->come($this->conCodice($this->admin, 'admin_associazione'));
        $zip = $this->apri($this->chiedi());
        $this->assertStringContainsString('NREDAA80A41H501Z', (string) $zip->getFromName('compensi.csv'));
        $this->assertStringContainsString('BNCLCU80A41H501X', (string) $zip->getFromName('fatture-emesse/2026-0003.xml'));
        $this->assertStringNotContainsString('Mancano', (string) $zip->getFromName('LEGGIMI.txt'));
    }

    public function test_esercizio_non_solare(): void
    {
        $this->associazione->impostazioni(EnteSettings::class)->aggiorna(['esercizio_cambi' => [['anno' => 2020, 'mese' => 9]]]);
        foreach (['2025-08-31' => 'Prima', '2025-09-01' => 'Primo giorno', '2026-08-31' => 'Ultimo giorno', '2026-09-01' => 'Dopo'] as $data => $nome) {
            $this->movimento(['descrizione' => $nome, 'data' => $data]);
        }
        $this->get(route('fascicolo.index'))->assertOk()->assertSee('2025/26')->assertSee('2026/27 (non ancora finito)');
        $zip = $this->apri($this->chiedi(2026));
        $primaNota = (string) $zip->getFromName('prima-nota.csv');
        $this->assertStringContainsString('Primo giorno', $primaNota);
        $this->assertStringContainsString('Ultimo giorno', $primaNota);
        $this->assertStringNotContainsString(';Prima;', $primaNota);
        $this->assertStringNotContainsString('Dopo', $primaNota);
        $this->assertStringContainsString('dal 01/09/2025 al 31/08/2026', (string) $zip->getFromName('LEGGIMI.txt'));
    }

    public function test_molte_fatture_si_preparano_a_blocchi(): void
    {
        foreach (range(1, 21) as $n) {
            FatturaEmessa::query()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-07-01', 'righe' => [], 'aliquota_iva' => 0, 'cliente' => ['nome' => 'Comune']])
                ->forceFill(['stato' => FatturaEmessa::STATO_EMESSA, 'anno' => 2026, 'numero' => $n])->saveQuietly();
        }
        $zip = $this->apri($this->chiedi());
        $this->assertCount(21, array_filter($this->nomi($zip), fn (string $n): bool => str_starts_with($n, 'fatture-emesse/')));
        $this->assertSame(22, substr_count((string) $zip->getFromName('fatture-emesse.csv'), "\n"));
    }

    public function test_serve_il_doppio_fattore_e_i_dati_giusti(): void
    {
        $chiedi = fn (array $dati) => $this->post(route('fascicolo.store'), $dati + ['anno' => 2026, 'modello' => 'D'] + self::CONFERMA);
        $chiedi(['codice' => '000000'])->assertSessionHasErrors('codice');
        $chiedi(['password' => 'sbagliata'])->assertSessionHasErrors('codice');
        $chiedi(['anno' => 2030])->assertSessionHasErrors('anno');
        $this->revisore->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->come($this->revisore);
        $chiedi([])->assertSessionHasErrors('codice');
        $this->get(route('fascicolo.index'))->assertOk()->assertSee('verifica in due passaggi')->assertDontSee('Prepara il fascicolo');
        $this->assertSame(0, Esportazione::query()->count());
    }

    public function test_uno_per_volta_e_senza_cron_non_parte(): void
    {
        Queue::fake();
        $this->chiedi();
        Queue::assertPushed(PreparaEsportazione::class, 1);
        $this->post(route('fascicolo.store'), ['anno' => 2025, 'modello' => 'E'] + self::CONFERMA)->assertSessionHasErrors('anno');
        $this->assertSame(1, Esportazione::query()->count());

        $this->partialMock(CronDiRiserva::class, fn (MockInterface $m) => $m->shouldReceive('necessario')->andReturn(true));
        $this->post(route('fascicolo.store'), ['anno' => 2026, 'modello' => 'D'] + self::CONFERMA)->assertSessionHas('error');
        $this->assertSame(1, Esportazione::query()->count());
    }

    public function test_lo_scarica_solo_chi_l_ha_chiesto_per_un_giorno(): void
    {
        $fascicolo = $this->chiedi();
        $this->post(route('fascicolo.scarica', $fascicolo), ['codice' => '000000'] + self::CONFERMA)->assertSessionHasErrors('codice');
        $this->post(route('fascicolo.scarica', $fascicolo), ['parte' => 2] + self::CONFERMA)->assertNotFound();

        // Chi amministra vede la richiesta ma non prende il file, neppure dalla pagina dell'archivio completo
        $this->come($this->conCodice($this->admin, 'admin_associazione'));
        $this->get(route('fascicolo.index'))->assertOk()->assertSee($this->revisore->nome_completo);
        $this->post(route('fascicolo.scarica', $fascicolo), self::CONFERMA)->assertNotFound();
        $this->get(route('esportazione.index'))->assertOk()->assertDontSee($this->revisore->nome_completo);
        $suo = $this->chiedi();
        $this->post(route('esportazione.scarica', $suo), self::CONFERMA)->assertNotFound();
        $this->post(route('fascicolo.scarica', $suo), self::CONFERMA)->assertOk();

        // Un altro con lo stesso permesso non sa che esiste
        $tesoriere = $this->staff('tesoriere');
        $this->come($tesoriere);
        $this->get(route('fascicolo.index'))->assertOk()->assertDontSee($this->revisore->nome_completo);
        $this->post(route('fascicolo.scarica', $fascicolo), self::CONFERMA)->assertNotFound();

        $altra = Associazione::factory()->create();
        $estraneo = $this->conCodice(Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]), 'admin_associazione');
        $this->come($estraneo);
        $this->post(route('fascicolo.scarica', $fascicolo), self::CONFERMA)->assertNotFound();

        $this->travel(25)->hours();
        $this->come($this->revisore);
        $this->post(route('fascicolo.scarica', $fascicolo), self::CONFERMA)->assertNotFound();
        $this->artisan('esportazioni:pulisci')->assertSuccessful();
        $this->assertSame('scaduta', $fascicolo->refresh()->stato);
    }

    public function test_senza_permesso_o_con_una_sola_sede_non_si_chiede(): void
    {
        $limitato = $this->staff('tesoriere');
        $limitato->assegnaSedi([Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord'])->id]);
        foreach ([$this->staff('segretario'), $limitato] as $utente) {
            $this->come($utente);
            $this->get(route('fascicolo.index'))->assertForbidden();
            $this->post(route('fascicolo.store'), ['anno' => 2026, 'modello' => 'D'] + self::CONFERMA)->assertForbidden();
        }
        $this->assertSame(0, Esportazione::query()->count());
    }

    public function test_se_l_accesso_finisce_o_i_permessi_cambiano_il_fascicolo_non_esce(): void
    {
        // Mentre è in coda
        Queue::fake();
        $fascicolo = $this->chiedi();
        $this->revisore->update(['accesso_fino_al' => '2027-04-10']);
        $this->travelTo('2027-04-11 09:00:00');
        $this->assertTrue(app(FascicoloEsercizio::class)->prosegui($fascicolo->fresh()));
        $this->assertSame('errore', $fascicolo->refresh()->stato);
        $this->assertSame([], Storage::disk('local')->allFiles('esportazioni'));

        // E dopo, quando è pronto
        $tesoriere = $this->staff('tesoriere');
        $this->come($tesoriere);
        $fascicolo = $this->chiedi();
        while (! app(FascicoloEsercizio::class)->prosegui($fascicolo->fresh())) {
            continue;
        }
        $this->post(route('fascicolo.scarica', $fascicolo), self::CONFERMA)->assertOk();
        $tesoriere->syncRoles(['revisore']);
        $this->come($tesoriere);
        $this->post(route('fascicolo.scarica', $fascicolo), self::CONFERMA)->assertForbidden();
    }

    public function test_un_file_sparito_non_ferma_il_fascicolo(): void
    {
        $movimento = $this->movimento(['descrizione' => 'Carta', 'data' => '2026-03-05']);
        CaricaAllegato::su($movimento, $this->pdf('scontrino'));
        Storage::disk('media_private')->delete($movimento->fresh()->getFirstMedia(Verbale::COLLEZIONE_ALLEGATI)->getPathRelativeToRoot());
        $zip = $this->apri($this->chiedi());
        $this->assertStringContainsString('file mancante: documento.pdf', (string) $zip->getFromName('prima-nota.csv'));
    }

    public function test_l_elenco_delle_fatture_ricevute_dice_se_il_file_manca(): void
    {
        $sparita = $this->fatturaRicevuta(['numero' => 'S1']);
        CaricaAllegato::su($sparita, $this->pdf('sparita'));
        Storage::disk('media_private')->delete($sparita->fresh()->getFirstMedia(Verbale::COLLEZIONE_ALLEGATI)->getPathRelativeToRoot());
        foreach (['CON', 'SENZA'] as $numero) {
            $fattura = $this->fatturaRicevuta(['numero' => $numero, 'pagata_il' => '2026-06-01']);
            if ($numero === 'CON') {
                CaricaAllegato::su($fattura, $this->pdf('pagata'));
            }
            $this->movimento(['data' => '2026-06-01', 'origine_type' => $fattura->getMorphClass(), 'origine_id' => $fattura->id]);
        }

        $righe = collect(explode("\n", (string) $this->apri($this->chiedi())->getFromName('fatture-ricevute.csv')));
        $riga = fn (string $numero): string => (string) $righe->first(fn (string $r): bool => preg_match('/^"?'.$numero.'"?;/', $r) === 1);
        $this->assertStringContainsString('file mancante: documento.pdf', $riga('S1'));
        $this->assertStringContainsString('in giustificativi', $riga('CON'));
        $this->assertStringContainsString('01/06/2026', $riga('SENZA'));
        $this->assertStringNotContainsString('in giustificativi', $riga('SENZA'));
    }
}
