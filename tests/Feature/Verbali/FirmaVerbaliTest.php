<?php

namespace Tests\Feature\Verbali;

use App\Jobs\PreparaLibroVerbali;
use App\Models\Associazione;
use App\Models\DocumentoVerificabile;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Notifications\Moduli\CodiceFirmaNotification;
use App\Notifications\Verbali\LibroVerbaliPronto;
use App\Notifications\Verbali\VerbaleDaFirmareNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Esportazione\MappaDati;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Services\Sistema\CronDiRiserva;
use App\Services\Verbali\FirmaVerbale;
use App\Services\Verbali\LibroVerbali;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Firma dei verbali con codice, blocco del testo e libro dei verbali. */
class FirmaVerbaliTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $presidente;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-20 10:00:00');
        Notification::fake();
        Storage::fake('media_private');
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sara', 'cognome' => 'Segretaria', 'email' => 'sara@example.com']);
        $this->presidente = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Giorgio', 'cognome' => 'Mancini', 'email' => 'giorgio@example.com']);
        $this->entra();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entra(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function esci(): void
    {
        auth()->logout();
        $this->flushSession();
    }

    private function verbale(array $dati = []): Verbale
    {
        return Verbale::query()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => 'Seduta di marzo', 'numero' => 3, 'anno' => 2027, 'data_riunione' => '2027-03-18', 'tipo_riunione' => 'Consiglio Direttivo', 'presenti' => 'Giorgio Mancini, Sara Segretaria', 'deliberazioni' => 'Si approva il bilancio.']);
    }

    private function firmatario(Verbale $verbale, array $dati = []): VerbaleFirmatario
    {
        return $verbale->firmatari()->create(($dati === [] ? ['socio_id' => $this->presidente->id, 'ruolo' => 'Presidente'] : $dati) + ['associazione_id' => $verbale->associazione_id])->fresh();
    }

    private function invita(VerbaleFirmatario $firmatario): VerbaleFirmatario
    {
        $this->post(route('verbali.firmatari.invita', [$firmatario->verbale_id, $firmatario]))->assertRedirect(route('verbali.index'))->assertSessionHas('success');

        return $firmatario->fresh();
    }

    private function codice(VerbaleFirmatario $firmatario): string
    {
        $this->post($firmatario->indirizzoFirmato('codice'))->assertRedirect($firmatario->link())->assertSessionHasNoErrors();

        return Notification::sent(new AnonymousNotifiable, CodiceFirmaNotification::class)->last()->codice;
    }

    /** Impronta che la pagina mostra a chi legge. */
    private function letta(VerbaleFirmatario $firmatario): string
    {
        preg_match('/name="impronta" value="([0-9a-f]{64})"/', (string) $this->get($firmatario->link())->assertOk()->getContent(), $trovata);

        return $trovata[1] ?? '';
    }

    private function firma(VerbaleFirmatario $firmatario): VerbaleFirmatario
    {
        $firmatario = $firmatario->invitato_il === null ? $this->invita($firmatario) : $firmatario;
        $this->post($firmatario->indirizzoFirmato('firma'), ['codice' => $this->codice($firmatario), 'impronta' => $this->letta($firmatario), 'letto' => 1])->assertRedirect($firmatario->link())->assertSessionHasNoErrors();

        return $firmatario->fresh();
    }

    public function test_percorso_completo_dal_link_alla_verifica_pubblica(): void
    {
        $verbale = $this->verbale();
        $presidente = $this->firmatario($verbale);
        $segretaria = $this->firmatario($verbale, ['utente_id' => $this->admin->id, 'ruolo' => 'Segretaria']);
        $ospite = $this->firmatario($verbale, ['nome' => 'Avv. Conti', 'ruolo' => 'Scrutatore']);
        $this->get(route('verbali.index'))->assertOk()->assertSee('Manda il link per firmare')->assertSee('Ha firmato su carta');

        $presidente = $this->invita($presidente);
        $this->post(route('verbali.firmatari.invita', [$verbale, $presidente]));
        Notification::assertSentOnDemandTimes(VerbaleDaFirmareNotification::class, 1);
        Notification::assertSentOnDemand(VerbaleDaFirmareNotification::class, function (VerbaleDaFirmareNotification $n, array $canali, AnonymousNotifiable $a): bool {
            $email = $n->toMail($a);

            return $a->routes['mail'] === 'giorgio@example.com' && $email->actionUrl === $n->firmatario->link() && str_contains(implode(' ', $email->introLines), 'Verbale n. 3/2027: Seduta di marzo');
        });
        // Il pannello dice quando è partito, ma non mostra il link
        $this->get(route('verbali.index'))->assertSee('link inviato il 20/03/2027')->assertDontSee('firma-verbale/');

        // Il presidente non entra nel gestionale: ha solo il link
        $this->esci();
        $this->get(route('firma-verbale.show', $presidente->id))->assertForbidden();
        $this->get($presidente->link())->assertOk()->assertSee('Si approva il bilancio.')->assertSee('Firma con codice')->assertDontSee('valore legale');
        $codice = $this->codice($presidente);
        Notification::assertSentOnDemand(CodiceFirmaNotification::class, fn (CodiceFirmaNotification $n, array $c, AnonymousNotifiable $a): bool => $a->routes['mail'] === 'giorgio@example.com');
        $this->assertNotSame($codice, $presidente->fresh()->codice);
        $impronta = $this->letta($presidente);
        $this->post($presidente->indirizzoFirmato('firma'), ['codice' => $codice, 'impronta' => $impronta])->assertSessionHasErrors('letto');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post($presidente->indirizzoFirmato('firma'), ['codice' => $codice, 'impronta' => $impronta, 'letto' => 1])->assertSessionHasNoErrors();
        $presidente->refresh();
        $this->assertSame([VerbaleFirmatario::CON_CODICE, $impronta, '203.0.113.9', 'Giorgio Mancini', null], [$presidente->metodo, $presidente->impronta, $presidente->ip, $presidente->nome, $presidente->codice]);
        $this->assertSame('Firma con codice il 20/03/2027 11:00', $presidente->descrizioneFirma());
        // Doppio clic: resta la prima
        Carbon::setTestNow('2027-03-20 10:05:00');
        $this->post($presidente->indirizzoFirmato('firma'), ['codice' => $codice, 'impronta' => $impronta, 'letto' => 1])->assertSessionHasNoErrors();
        $this->assertSame('10:00', $presidente->fresh()->firmato_at->format('H:i'));

        $this->entra();
        $this->firma($segretaria);
        $this->post(route('verbali.firmatari.firma', [$verbale, $ospite]))->assertSessionHas('success', 'Firma su carta registrata.');
        $this->get(route('verbali.index'))->assertSee('Firma con codice il 20/03/2027')->assertSee('Firmato su carta, registrato il 20/03/2027');

        // Un codice solo per verbale, uguale dopo la seconda firma
        $documento = DocumentoVerificabile::query()->sole();
        $this->assertSame([$impronta, '3/2027'], [$documento->impronta, $documento->riferimento]);
        $testo = $this->contenutoPdf((string) $this->get(route('verbali.pdf', $verbale))->assertOk()->getContent());
        foreach (['Firma con codice il 20/03/2027 11:00', 'Firmato su carta', $documento->codice_formattato, $impronta] as $atteso) {
            $this->assertStringContainsString($atteso, $testo);
        }
        $this->esci();
        $this->get(route('verifica-documento.show', $documento->codice_formattato))->assertOk()->assertSee('Verbale firmato con codice')->assertSee($impronta)->assertSee('18/03/2027')
            // Il titolo può nominare persone: fuori non si vede
            ->assertDontSee('Seduta di marzo')->assertDontSee('Mancini');
        $this->getJson(route('verifica-documento.json', $documento->codice))->assertOk()->assertJsonPath('documento.impronta', $impronta);
    }

    public function test_codice_sbagliato_scaduto_e_troppe_richieste(): void
    {
        $firmatario = $this->invita($this->firmatario($this->verbale()));
        $rotta = $firmatario->indirizzoFirmato('firma');
        $impronta = $this->letta($firmatario);
        $prova = fn (string $codice) => $this->post($rotta, ['codice' => $codice, 'impronta' => $impronta, 'letto' => 1]);
        $prova('123456')->assertSessionHasErrors(['codice' => 'Codice scaduto: chiedine un altro.']);

        $codice = $this->codice($firmatario);
        $sbagliato = $codice === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $prova($sbagliato)->assertRedirect($firmatario->link())->assertSessionHasErrors(['codice' => 'Codice sbagliato.']);
        }
        $prova($codice)->assertSessionHasErrors(['codice' => 'Codice scaduto: chiedine un altro.']);

        $codice = $this->codice($firmatario);
        Carbon::setTestNow('2027-03-20 10:11:00');
        $prova($codice)->assertSessionHasErrors(['codice' => 'Codice scaduto: chiedine un altro.']);
        for ($i = 0; $i < 3; $i++) {
            $this->codice($firmatario);
        }
        Carbon::setTestNow('2027-03-20 10:13:00');
        $this->post($firmatario->indirizzoFirmato('codice'))->assertSessionHasErrors('canale');
        $this->assertNull($firmatario->fresh()->firmato_at);
        // Il link non vale per sempre
        $link = $firmatario->link();
        Carbon::setTestNow('2027-04-21 10:00:00');
        $this->get($link)->assertForbidden();
    }

    public function test_si_firma_solo_il_testo_letto(): void
    {
        $verbale = $this->verbale();
        $firmatario = $this->invita($this->firmatario($verbale));
        $letta = $this->letta($firmatario);
        $codice = $this->codice($firmatario);
        // Prima della prima firma il testo si può ancora correggere
        $this->put(route('verbali.update', $verbale), $this->datiModulo($verbale, ['deliberazioni' => 'Si respinge il bilancio.']))->assertSessionHas('success');
        $this->post($firmatario->indirizzoFirmato('firma'), ['codice' => $codice, 'impronta' => $letta, 'letto' => 1])->assertSessionHasErrors('codice');
        $this->assertNull($firmatario->fresh()->firmato_at);
        // Riletto, lo stesso codice va bene
        $this->post($firmatario->indirizzoFirmato('firma'), ['codice' => $codice, 'impronta' => $this->letta($firmatario), 'letto' => 1])->assertSessionHasNoErrors();
        $this->assertNotNull($firmatario->fresh()->firmato_at);

        // Testo cambiato nel database dopo la firma: nessun altro firma, e il PDF lo dice
        $altro = $this->firmatario($verbale, ['utente_id' => $this->admin->id]);
        $altro = $this->invita($altro);
        DB::table('verbali')->where('id', $verbale->id)->update(['deliberazioni' => 'Testo manomesso.']);
        $this->post($altro->indirizzoFirmato('firma'), ['codice' => $this->codice($altro), 'impronta' => $this->letta($altro), 'letto' => 1])
            ->assertSessionHasErrors(['codice' => 'Il testo non è più quello già firmato dagli altri: avvisa l\'associazione.']);
        $this->assertStringContainsString('non corrispondono più', $this->contenutoPdf((string) $this->get(route('verbali.pdf', $verbale))->getContent()));
    }

    public function test_gli_allegati_fanno_parte_di_cio_che_si_firma(): void
    {
        $verbale = $this->verbale();
        $allega = fn (string $nome, string $testo) => $this->post(route('allegati.store', ['verbali', $verbale->id]), ['file' => UploadedFile::fake()->createWithContent($nome, $testo)]);
        $allega('bilancio.txt', 'Entrate 100')->assertSessionHas('success');
        $media = $verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI)->sole();
        $firmatario = $this->invita($this->firmatario($verbale));
        $prima = $this->letta($firmatario);
        $this->get($firmatario->link())->assertSee('bilancio.txt')->assertSee('Fanno parte di ciò che firmi');
        $this->assertSame('Entrate 100', $this->get($firmatario->indirizzoFirmato('allegato', ['media' => $media->id]))->assertOk()->streamedContent());
        $allega('nota.txt', 'Una nota')->assertSessionHas('success');
        $this->assertNotSame($prima, $this->letta($firmatario));

        $this->firma($firmatario);
        $allega('dopo.txt', 'Troppo tardi')->assertSessionHasErrors('verbale');
        $this->delete(route('allegati.destroy', ['verbali', $verbale->id, $media->id]))->assertSessionHasErrors('verbale');
        $this->assertCount(2, $verbale->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI));
        $this->get(route('allegati.index', ['verbali', $verbale->id]))->assertOk()->assertSee('gli allegati non si cambiano')->assertDontSee('Carica</button>', false);
        // Un allegato di un altro verbale non si apre con questo link
        $estraneo = $this->verbale(['numero' => 4]);
        $estraneo->addMediaFromString('Segreto')->usingFileName('segreto.txt')->toMediaCollection(Verbale::COLLEZIONE_ALLEGATI);
        $this->get($firmatario->indirizzoFirmato('allegato', ['media' => $estraneo->getFirstMedia(Verbale::COLLEZIONE_ALLEGATI)->id]))->assertNotFound();
        // Un file sparito dal disco: si legge il verbale, ma non si firma
        $perso = $this->invita($this->firmatario($estraneo));
        Storage::disk('media_private')->deleteDirectory((string) $estraneo->getFirstMedia(Verbale::COLLEZIONE_ALLEGATI)->id);
        Storage::disk('media_private')->delete($estraneo->getFirstMedia(Verbale::COLLEZIONE_ALLEGATI)->getPathRelativeToRoot());
        $this->get($perso->link())->assertOk()->assertSee('Un allegato non si apre')->assertDontSee('name="codice"', false);
    }

    public function test_dopo_la_prima_firma_il_testo_e_bloccato_e_riaprire_annulla_tutto(): void
    {
        $verbale = $this->verbale(['tipo_riunione' => 'Assemblea Ordinaria']);
        $firmatario = $this->firma($this->firmatario($verbale));
        $carta = $this->firmatario($verbale, ['nome' => 'Avv. Conti']);
        $this->post(route('verbali.firmatari.firma', [$verbale, $carta]));
        $documento = DocumentoVerificabile::query()->sole();

        $this->put(route('verbali.update', $verbale), $this->datiModulo($verbale, ['deliberazioni' => 'Altro testo']))->assertSessionHas('error');
        $this->delete(route('verbali.destroy', $verbale))->assertSessionHas('error');
        $this->delete(route('verbali.firmatari.destroy', [$verbale, $firmatario]))->assertSessionHas('error');
        $this->get(route('verbali.index', ['edit' => $verbale->id]))->assertOk()->assertViewHas('verbaleInModifica', null);
        foreach ([fn () => $verbale->fresh()->update(['titolo' => 'Diretto']), fn () => $verbale->fresh()->delete(), fn () => $firmatario->fresh()->delete()] as $diretta) {
            try {
                $diretta();
                $this->fail('Modifica diretta accettata su un verbale firmato.');
            } catch (ValidationException) {
            }
        }
        $this->assertSame('Si approva il bilancio.', $verbale->fresh()->deliberazioni);
        // L'approvazione non cambia il testo
        $this->post(route('verbali.approva', $verbale))->assertSessionHas('success');
        $this->assertTrue($verbale->fresh()->approvato);

        $this->post(route('verbali.visibilita', $verbale), ['visibile_ai_soci' => '1'])->assertSessionHas('success');
        $this->get(route('verbali.index'))->assertSee('Si annulla anche l\'approvazione e i soci non lo leggono più.');

        $link = $firmatario->link();
        $this->post(route('verbali.riapri', $verbale))->assertSessionHas('success', 'Verbale riaperto: le firme sono annullate e vanno raccolte di nuovo. Va anche approvato di nuovo e i soci non lo leggono più.');
        $this->assertSame(0, $verbale->firmatari()->whereNotNull('firmato_at')->count());
        $this->assertNull($firmatario->fresh()->impronta);
        $this->assertFalse($verbale->fresh()->approvato);
        $this->assertTrue($documento->fresh()->isAnnullato());
        $traccia = Activity::query()->where('event', 'riaperto')->sole();
        $this->assertSame($this->admin->id, $traccia->causer_id);
        $this->assertSame(['Giorgio Mancini', 'Avv. Conti'], array_column($traccia->properties['firme_annullate'], 'firmatario'));
        $this->get(route('registro-modifiche.index', ['azione' => 'riaperto']))->assertOk()->assertSee('Riapertura')->assertSee('Firme annullate')->assertSee('Avv. Conti');
        // Il vecchio link cade: serve un nuovo invito
        $this->get($link)->assertNotFound();
        $this->put(route('verbali.update', $verbale), $this->datiModulo($verbale, ['deliberazioni' => 'Altro testo']))->assertSessionHas('success');
        Carbon::setTestNow('2027-03-20 10:30:00');
        $this->firma($firmatario->fresh());
        $this->assertSame(1, DocumentoVerificabile::query()->whereNull('annullato_at')->count());
        $this->get(route('verifica-documento.show', $documento->codice))->assertSee('Documento annullato');
    }

    public function test_senza_email_si_firma_su_carta_e_valgono_le_firme_di_prima(): void
    {
        $verbale = $this->verbale();
        $senza = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => null]);
        $contrario = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'no@example.com', 'email_opt_out' => true]);
        $spento = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'attivo' => false]);
        foreach ([['socio_id' => $senza->id], ['socio_id' => $contrario->id], ['utente_id' => $spento->id], ['nome' => 'Ospite']] as $dati) {
            $this->post(route('verbali.firmatari.invita', [$verbale, $this->firmatario($verbale, $dati)]))->assertSessionHas('error');
        }
        Notification::assertNothingSent();
        $this->get(route('verbali.index'))->assertDontSee('Manda il link per firmare')->assertSee('Ha firmato su carta');

        // Firma registrata prima dell'aggiornamento: nessun metodo
        $vecchio = $this->verbale(['numero' => 4]);
        $firma = $this->firmatario($vecchio, ['nome' => 'Vecchio Presidente', 'firmato_at' => '2026-05-02 08:00:00']);
        $this->assertSame('Firmato su carta, registrato il 02/05/2026 10:00', $firma->descrizioneFirma());
        $this->assertStringContainsString('Firmato su carta', $this->contenutoPdf((string) $this->get(route('verbali.pdf', $vecchio))->assertOk()->getContent()));
        $this->assertSame(0, DocumentoVerificabile::query()->count());
        $this->put(route('verbali.update', $vecchio), $this->datiModulo($vecchio, ['titolo' => 'Cambiato']))->assertSessionHas('error');
    }

    public function test_permessi_e_altra_associazione(): void
    {
        $verbale = $this->verbale(['approvato' => true]);
        $firmatario = $this->firmatario($verbale);
        $rotte = fn (): array => [
            $this->post(route('verbali.firmatari.invita', [$verbale, $firmatario])),
            $this->post(route('verbali.firmatari.firma', [$verbale, $firmatario])),
            $this->post(route('verbali.riapri', $verbale)),
        ];
        // Un verbale approvato lo tocca solo un amministratore
        $this->actingAs(Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]));
        foreach ($rotte() as $risposta) {
            $risposta->assertForbidden();
        }
        $altra = Associazione::factory()->create();
        $this->actingAs(Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]))->withSession(['associazione_id' => $altra->id]);
        foreach ($rotte() as $risposta) {
            $risposta->assertNotFound();
        }
        $this->post(route('verbali.libro.store'), ['organo' => 'Consiglio Direttivo', 'anno' => 2027])->assertSessionHas('error');
        $this->assertNull($firmatario->fresh()->invitato_il);

        // Chi firma può essere entrato in un'altra associazione: vale il link
        $this->entra();
        $firmatario = $this->invita($firmatario);
        $this->actingAs(Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]))->withSession(['associazione_id' => $altra->id]);
        $this->post($firmatario->indirizzoFirmato('firma'), ['codice' => $this->codice($firmatario), 'impronta' => $this->letta($firmatario), 'letto' => 1])->assertSessionHasNoErrors();
        $this->assertSame(VerbaleFirmatario::CON_CODICE, VerbaleFirmatario::allTenants()->find($firmatario->id)->metodo);
        // Firmatario di un altro verbale con l'indirizzo di questo
        $this->entra();
        $this->post(route('verbali.firmatari.invita', [$this->verbale(['numero' => 9]), $firmatario]))->assertNotFound();
    }

    public function test_dati_personali_ed_esportazione(): void
    {
        $verbale = $this->verbale();
        $firmatario = $this->firma($this->firmatario($verbale));
        $riga = app(DatiPersonali::class)->socio($this->presidente)['verbali_firmati'][0];
        $this->assertSame(['Verbale n. 3/2027: Seduta di marzo', VerbaleFirmatario::CON_CODICE], [$riga['verbale'], $riga['metodo']]);
        $this->assertArrayNotHasKey('codice', $riga);
        $this->assertSame(['codice'], MappaDati::SEGRETE['verbale_firmatari']);

        app(AnonimizzaSocio::class)->riduci($this->presidente);
        $firmatario->refresh();
        $this->assertNull($firmatario->ip);
        $this->assertNotNull($firmatario->impronta);
        $this->assertSame('Giorgio Mancini', $firmatario->nominativo);
    }

    public function test_unione_di_due_schede_conserva_la_firma(): void
    {
        $firmatario = $this->firma($this->firmatario($this->verbale()));
        $principale = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        app(MergeSociService::class)->merge($principale, $this->presidente, $this->admin);
        $firmatario->refresh();
        $this->assertSame([$principale->id, 'Giorgio Mancini', VerbaleFirmatario::CON_CODICE], [$firmatario->socio_id, $firmatario->nominativo, $firmatario->metodo]);
    }

    public function test_libro_dei_verbali_con_indice_e_pagine_in_ordine(): void
    {
        $this->verbale(['numero' => 5, 'titolo' => 'Terza seduta']);
        $lungo = $this->verbale(['numero' => 1, 'titolo' => 'Prima seduta', 'data_riunione' => '2027-01-10', 'deliberazioni' => str_repeat("Il consiglio approva.\n", 120)]);
        $this->verbale(['numero' => 3, 'titolo' => 'Seconda seduta', 'data_riunione' => '2027-02-10']);
        $this->verbale(['numero' => 2, 'titolo' => 'Verbale assemblea', 'tipo_riunione' => 'Assemblea Ordinaria']);
        $this->verbale(['numero' => 1, 'anno' => 2026, 'titolo' => 'Anno prima', 'data_riunione' => '2026-01-10']);
        $this->verbale(['numero' => 6, 'titolo' => 'Nel cestino'])->delete();
        $altra = Associazione::factory()->create();
        Verbale::allTenants()->create(['associazione_id' => $altra->id, 'numero' => 1, 'anno' => 2027, 'titolo' => 'Di altri', 'data_riunione' => '2027-01-10', 'tipo_riunione' => 'Consiglio Direttivo']);
        $firmatario = $this->firma($this->firmatario($lungo));

        $pagine = $this->paginePdf(app(LibroVerbali::class)->pdf($this->associazione, 'Consiglio Direttivo', 2027));
        $totale = count($pagine);
        $this->assertGreaterThan(4, $totale);
        $inizio = [];
        foreach ($pagine as $indice => $pagina) {
            $this->assertStringContainsString('Pagina '.($indice + 1)." di {$totale}", $this->uniti($pagina));
            foreach (['1/2027', '3/2027', '5/2027'] as $numero) {
                if (str_contains($this->uniti($pagina), "Verbale n. {$numero}")) {
                    $inizio[$numero] = $indice + 1;
                }
            }
        }
        $this->assertSame(['1/2027', '3/2027', '5/2027'], array_keys($inizio));
        $this->assertSame(2, $inizio['1/2027']);
        $this->assertGreaterThan(3, $inizio['3/2027']);
        // Nell'indice il numero di pagina sta sulla riga del suo verbale
        foreach (['Prima seduta' => '1/2027', 'Seconda seduta' => '3/2027', 'Terza seduta' => '5/2027'] as $titolo => $numero) {
            $alto = collect($pagine[0])->firstWhere(1, $titolo)[0];
            $riga = collect($pagine[0])->filter(fn (array $r): bool => abs($r[0] - $alto) < 4)->pluck(1);
            $this->assertContains($numero, $riga);
            $this->assertSame((string) $inizio[$numero], $riga->last());
        }
        $testo = implode(' ', array_map($this->uniti(...), $pagine));
        $this->assertStringContainsString('firmato da tutti', $this->uniti($pagine[0]));
        $this->assertStringContainsString($firmatario->impronta, $testo);
        foreach (['Verbale assemblea', 'Anno prima', 'Nel cestino', 'Di altri'] as $estraneo) {
            $this->assertStringNotContainsString($estraneo, $testo);
        }
    }

    public function test_un_anno_con_soli_verbali_senza_numero_si_puo_scegliere(): void
    {
        $this->get(route('verbali.index'))->assertDontSee('libroModal');
        $vecchio = $this->verbale(['titolo' => 'Verbale del 2019', 'numero' => null, 'anno' => null, 'data_riunione' => '2019-06-15']);
        $this->get(route('verbali.index'))->assertSee('libroModal')->assertViewHas('anni', [2019]);
        $this->verbale(['titolo' => 'Verbale di oggi']);
        $this->get(route('verbali.index', ['anno' => 2019]))->assertViewHas('anni', [2027, 2019])->assertSee('Verbale del 2019')->assertDontSee('Verbale di oggi');
        $this->assertSame([$vecchio->id], app(LibroVerbali::class)->verbali($this->associazione->id, 'Consiglio Direttivo', 2019)->pluck('id')->all());
    }

    public function test_libro_in_coda_e_scaricato_solo_da_chi_lo_ha_chiesto(): void
    {
        $this->verbale();
        $dati = ['organo' => 'Consiglio Direttivo', 'anno' => 2027];
        $this->get(route('verbali.index'))->assertSee('Libro dei verbali');
        $this->post(route('verbali.libro.store'), ['anno' => 1999] + $dati)->assertSessionHas('error');
        Queue::fake();
        $this->post(route('verbali.libro.store'), $dati)->assertSessionHas('success');
        $this->post(route('verbali.libro.store'), $dati)->assertSessionHas('success');
        Queue::assertPushedOn('stampa', PreparaLibroVerbali::class);
        Queue::assertPushed(PreparaLibroVerbali::class, 1);
        $job = Queue::pushed(PreparaLibroVerbali::class)->first();
        $job->handle(app(LibroVerbali::class));
        $url = null;
        Notification::assertSentTo($this->admin, LibroVerbaliPronto::class, function (LibroVerbaliPronto $n) use (&$url): bool {
            $url = $n->url;

            return $n->toMail($this->admin)->actionUrl === $n->url;
        });
        $this->get($url)->assertOk()->assertDownload('libro-verbali-consiglio-direttivo-2027.pdf');
        $this->get(route('verbali.libro.scarica', $job->lotto))->assertForbidden();
        $this->actingAs(Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]))->get($url)->assertNotFound();

        // Cartella già ripulita: chi aspetta viene avvisato
        (new PreparaLibroVerbali('00000000-0000-0000-0000-000000000000', $this->admin->id))->handle(app(LibroVerbali::class));
        Notification::assertSentTo($this->admin, LibroVerbaliPronto::class, fn (LibroVerbaliPronto $n): bool => $n->url === null && str_contains($n->toMail($this->admin)->subject, 'non riuscito'));
    }

    public function test_senza_cron_il_libro_non_si_promette(): void
    {
        $this->verbale();
        $this->partialMock(CronDiRiserva::class, fn (MockInterface $m) => $m->shouldReceive('necessario')->andReturn(true));
        Queue::fake();
        $this->post(route('verbali.libro.store'), ['organo' => 'Consiglio Direttivo', 'anno' => 2027])->assertSessionHas('error')->assertSessionMissing('success');
        Queue::assertNothingPushed();
    }

    public function test_impronta_stabile(): void
    {
        $verbale = $this->verbale();
        $servizio = app(FirmaVerbale::class);
        $impronta = $servizio->contenuto($verbale->fresh())['impronta'];
        $verbale->update(['approvato' => true, 'data_approvazione' => '2027-03-20']);
        $this->assertSame($impronta, $servizio->contenuto($verbale->fresh())['impronta']);
        foreach (Verbale::TESTO as $campo) {
            $copia = $verbale->fresh()->forceFill([$campo => $campo === 'data_riunione' ? '2027-03-19' : ($campo === 'numero' || $campo === 'anno' ? 2000 : 'Diverso')]);
            $this->assertNotSame($impronta, $servizio->contenuto($copia)['impronta'], $campo);
        }
    }

    /** @return array<string, mixed> */
    private function datiModulo(Verbale $verbale, array $dati): array
    {
        return $dati + ['titolo' => $verbale->titolo, 'data_riunione' => $verbale->data_riunione->toDateString(), 'tipo_riunione' => $verbale->tipo_riunione, 'presenti' => $verbale->presenti, 'deliberazioni' => $verbale->deliberazioni];
    }

    /** Testo di un PDF scritto da dompdf, andando a capo come spazio. */
    private function contenutoPdf(string $pdf): string
    {
        return implode(' ', array_map($this->uniti(...), $this->paginePdf($pdf)));
    }

    /** @param  list<array{0: float, 1: string}>  $pagina */
    private function uniti(array $pagina): string
    {
        return (string) preg_replace('/\s+/u', ' ', implode(' ', array_column($pagina, 1)));
    }

    /** @return list<list<array{0: float, 1: string}>> per ogni pagina, altezza e testo di ogni riga scritta */
    private function paginePdf(string $pdf): array
    {
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $flussi);
        $pagine = [];
        foreach ($flussi[1] as $flusso) {
            $pagina = @gzuncompress($flusso);
            if ($pagina === false || ! str_contains($pagina, ' Tf ')) {
                continue;
            }
            preg_match_all('/([\d.]+) Td .*? \[?\(((?:\\\\.|[^\\\\)])*)\)\]? T[jJ]/s', $pagina, $righe, PREG_SET_ORDER);
            $pagine[] = array_map(fn (array $r): array => [(float) $r[1], mb_convert_encoding((string) preg_replace_callback('/\\\\(.)/s', fn (array $m): string => ['r' => "\r", 'n' => "\n", 't' => "\t", 'b' => "\x08", 'f' => "\f"][$m[1]] ?? $m[1], $r[2]), 'UTF-8', 'UTF-16BE')], $righe);
        }

        return $pagine;
    }
}
