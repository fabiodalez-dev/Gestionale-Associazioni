<?php

namespace Tests\Feature\Iscrizioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\CandidatoSeduta;
use App\Models\ConflittoRiunione;
use App\Models\Quota;
use App\Models\RegolaConservazione;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\SedutaAmmissione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VotazioneRiunione;
use App\Notifications\Iscrizioni\IscrizioneApprovataNotification;
use App\Notifications\Iscrizioni\IscrizioneRifiutataNotification;
use App\Services\Iscrizioni\AllegatoAmmissioni;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Services\Iscrizioni\SedutaAmmissioni;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use App\Settings\IscrizioniSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Ammissione dei soci in una riunione del direttivo: candidati, voti, delibera e PDF. */
class SedutaAmmissioneTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private string $html = '';

    private Utente $admin;

    private Riunione $riunione;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-20 10:00:00');
        Notification::fake();
        Storage::fake('media_private');
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create(['costo_tessera' => 25]);
        $this->admin = $this->utente('admin_associazione');
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->riunione = $this->riunione();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function utente(string $ruolo, array $dati = []): Utente
    {
        $utente = Utente::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'ruolo' => $ruolo === 'admin_associazione' ? Utente::RUOLO_ADMIN_ASSOCIAZIONE : Utente::RUOLO_OPERATORE]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function riunione(array $dati = []): Riunione
    {
        return Riunione::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'stato' => Riunione::STATO_SVOLTA, 'data_ora' => '2027-03-18 21:00:00', 'odg' => [['punto' => 'Varie']]]);
    }

    private function domanda(string $cognome, array $dati = []): RichiestaIscrizione
    {
        $socio = Socio::factory()->create(['associazione_id' => $dati['associazione_id'] ?? $this->associazione->id, 'nome' => 'Ada', 'cognome' => $cognome, 'data_nascita' => '1980-05-17', 'stato' => Socio::STATO_IN_ATTESA]);

        return RichiestaIscrizione::factory()->conSocio($socio)->create($dati + ['associazione_id' => $this->associazione->id, 'dati_form' => ['nome' => 'Ada', 'cognome' => $cognome], 'created_at' => '2027-03-01 10:00:00']);
    }

    /** @param  list<RichiestaIscrizione>  $domande */
    private function porta(array $domande, ?Riunione $riunione = null): void
    {
        $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => ($riunione ?? $this->riunione)->id, 'richieste' => array_map(fn ($d) => $d->id, $domande)])->assertSessionHasNoErrors();
    }

    private function candidato(RichiestaIscrizione $domanda): CandidatoSeduta
    {
        return CandidatoSeduta::query()->where('richiesta_id', $domanda->id)->latest('created_at')->firstOrFail();
    }

    /**
     * @param  list<array{0: RichiestaIscrizione, 1: string, 2?: array<string, mixed>}>  $esiti
     * @return array<string, mixed>
     */
    private function delibera(array $esiti, array $dati = []): array
    {
        $candidati = [];
        foreach ($esiti as $riga) {
            $candidati[$this->candidato($riga[0])->id] = ['esito' => $riga[1]] + ($riga[2] ?? []);
        }

        return $dati + ['delibera_numero' => '7/2027', 'delibera_data' => '2027-03-18', 'favorevoli' => 5, 'contrari' => 0, 'astenuti' => 1, 'genera_tessera' => '1', 'genera_quota' => '1', 'candidati' => $candidati];
    }

    private function presenti(int $numero): void
    {
        foreach (range(1, $numero) as $i) {
            RiunionePartecipante::factory()->create(['associazione_id' => $this->associazione->id, 'riunione_id' => $this->riunione->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $this->associazione->id, 'cognome' => "Consigliere{$i}"])->id, 'stato' => RiunionePartecipante::STATO_CONFERMATO]);
        }
    }

    public function test_cinque_domande_tre_ammesse_una_respinta_una_rinviata(): void
    {
        IscrizioniSettings::per($this->associazione)->aggiorna(['ricorso_giorni' => 60]);
        [$a, $b, $c, $d, $e] = array_map(fn (string $n) => $this->domanda($n), ['Alfa', 'Beta', 'Gamma', 'Delta', 'Epsilon']);
        $this->get(route('richieste-iscrizione.index'))->assertOk()->assertSee('Porta in seduta');
        $this->porta([$a, $b, $c, $d, $e]);
        // Di nuovo la stessa scelta: nessun doppione, e un punto solo all'ordine del giorno, senza nomi
        $this->porta([$a, $b]);
        $this->assertSame(5, CandidatoSeduta::query()->count());
        $this->assertSame(['Varie', SedutaAmmissioni::PUNTO_ODG], array_column($this->riunione->fresh()->odg, 'punto'));
        $this->assertStringNotContainsString('Alfa', (string) json_encode($this->riunione->fresh()->odg));
        $this->get(route('riunioni.show', $this->riunione))->assertOk()->assertSee('5 domande da decidere')->assertSee('I voti si registrano in');
        $this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->assertSee('Ada Alfa')->assertSee('Bozza in PDF');

        $dati = $this->delibera([
            [$a, 'ammesso'], [$b, 'ammesso', ['favorevoli' => 4, 'contrari' => 2, 'astenuti' => 0]], [$c, 'ammesso'],
            [$d, 'respinto', ['motivo' => 'Manca un requisito dello statuto', 'favorevoli' => 1, 'contrari' => 5, 'astenuti' => 0]], [$e, 'rinviato'],
        ]);
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $dati)->assertSessionHasNoErrors()->assertSessionHas('success');
        // Doppio clic: non cambia nulla
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), ['delibera_numero' => '8/2027'] + $dati)->assertSessionHasNoErrors();

        foreach ([$a, $b, $c] as $ammessa) {
            $ammessa->refresh();
            $this->assertTrue($ammessa->isApprovata());
            $this->assertSame('7/2027', $ammessa->delibera_numero);
            $this->assertSame('2027-03-18', $ammessa->delibera_data->toDateString());
            $this->assertSame('2027-03-18', $ammessa->socio->data_iscrizione->toDateString());
            $this->assertSame($this->admin->id, $ammessa->gestita_da);
        }
        $this->assertSame(3, Tessera::query()->count());
        $this->assertSame(3, Quota::query()->count());
        Notification::assertSentTimes(IscrizioneApprovataNotification::class, 3);
        $d->refresh();
        $this->assertTrue($d->isRifiutata());
        $this->assertSame('Manca un requisito dello statuto', $d->motivo_rifiuto);
        $this->assertSame('2027-05-19', $d->ricorso_entro->toDateString());
        $this->assertNull($this->candidato($d)->motivo);
        Notification::assertSentTimes(IscrizioneRifiutataNotification::class, 1);
        $this->assertTrue($e->fresh()->isInAttesa());
        $this->assertNull($e->fresh()->delibera_numero);

        $votazione = VotazioneRiunione::query()->sole();
        $this->assertSame([1, 'approvato', 5, 0, 1], [$votazione->punto_indice, $votazione->esito, $votazione->favorevoli, $votazione->contrari, $votazione->astenuti]);
        $this->assertStringContainsString('ammesse 3, respinte 1, rinviate 1', $votazione->note);
        $this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->assertSee('Allegato in PDF')->assertSee('Voto diverso: favorevoli 4')->assertSee('Voto diverso: favorevoli 1, contrari 5')->assertSee('Manca un requisito dello statuto');

        // La rinviata va in un'altra riunione; la prima delibera non cambia
        $altra = $this->riunione(['data_ora' => '2027-04-10 21:00:00', 'stato' => Riunione::STATO_PIANIFICATA]);
        $this->porta([$e], $altra);
        $this->assertSame(5, $this->riunione->sedutaAmmissione->candidati()->count());
        $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => $this->riunione->id, 'richieste' => [$e->id]])->assertSessionHasErrors('riunione_id');
        $this->delete(route('riunioni.destroy', $this->riunione))->assertSessionHas('error');
        $this->assertModelExists($this->riunione);
    }

    public function test_le_domande_sono_in_ordine_di_arrivo_con_l_ora_italiana(): void
    {
        // Le 00:30 e le 11:00 del 1° marzo in Italia: la prima, in UTC, è ancora al 28 febbraio
        $mattina = $this->domanda('Mattinieri');
        $notte = $this->domanda('Nottambuli', ['created_at' => '2027-02-28 23:30:00']);
        $this->porta([$mattina, $notte]);
        $this->assertSame([$notte->id, $mattina->id], app(SedutaAmmissioni::class)->candidati(SedutaAmmissione::query()->sole())->pluck('richiesta_id')->all());
    }

    public function test_pdf_bozza_e_allegato_al_verbale(): void
    {
        $this->presenti(2);
        [$a, $b] = [$this->domanda('Alfa'), $this->domanda('Beta')];
        $this->get(route('riunioni.ammissioni.pdf', $this->riunione))->assertNotFound();
        $this->porta([$a, $b]);
        $vista = fn (): string => $this->contenutoPdf();

        $this->assertStringContainsString('BOZZA', $vista());
        $risposta = $this->get(route('riunioni.ammissioni.pdf', $this->riunione))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $risposta->getContent());
        $this->assertStringContainsString('bozza-', (string) $risposta->headers->get('Content-Disposition'));

        // Il verbale c'è già: l'allegato entra da solo quando la delibera è applicata
        $this->post(route('riunioni.genera-verbale', $this->riunione));
        $verbale = Verbale::query()->sole();
        $this->assertCount(0, $verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI));
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$a, 'ammesso'], [$b, 'respinto', ['motivo' => 'Motivo privato', 'favorevoli' => 0, 'contrari' => 2, 'astenuti' => 0]]], ['favorevoli' => 2, 'astenuti' => 0]))->assertSessionHas('success');
        $this->assertCount(1, $verbale->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI));
        $this->post(route('riunioni.ammissioni.verbale', $this->riunione))->assertSessionHas('success');
        $media = $verbale->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI);
        $this->assertCount(1, $media);
        $this->assertSame('allegato-ammissione-soci-2027-03-18.pdf', $media->first()->getCustomProperty('nome_originale'));

        $testo = $vista();
        $this->assertStringNotContainsString('BOZZA', $testo);
        foreach (['Ada Alfa', 'Ada Beta', '01/03/2027', 'Ammesso', 'Respinto', 'Consigliere1', 'n. 7/2027', $verbale->numero_completo] as $atteso) {
            $this->assertStringContainsString($atteso, $testo);
        }
        // Il minimo indispensabile: né motivo né data di nascita, salvo scelta dell'associazione
        $this->assertStringNotContainsString('Motivo privato', $testo);
        $this->assertStringNotContainsString('17/05/1980', $testo);
        IscrizioniSettings::per($this->associazione)->aggiorna(['seduta_data_nascita' => true]);
        $this->assertStringContainsString('17/05/1980', $vista());
    }

    public function test_allegato_con_numero_socio_degli_ammessi(): void
    {
        [$a, $b, $c] = [$this->domanda('Alfa'), $this->domanda('Beta'), $this->domanda('Gamma')];
        $this->porta([$a, $b, $c]);
        $this->assertStringNotContainsString('N. socio', $this->contenutoPdf());

        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$a, 'ammesso'], [$b, 'respinto', ['motivo' => 'Fuori zona', 'favorevoli' => 0, 'contrari' => 6, 'astenuti' => 0]], [$c, 'rinviato']]))->assertSessionHas('success');
        $numero = (string) $a->socio->fresh()->numero_socio;
        $this->assertNotSame('', $numero);
        $b->socio()->withoutGlobalScopes()->update(['numero_socio' => 'NONAMMESSO']);
        $celle = $this->celle();
        $this->assertSame(['Ada Alfa', $numero], array_slice($celle[0], 1, 2));
        $this->assertSame(['Ada Beta', '—'], array_slice($celle[1], 1, 2));
        $this->assertSame(['Ada Gamma', '—'], array_slice($celle[2], 1, 2));

        // Decisione registrata ma non ancora arrivata alla domanda: il numero non c'è
        $this->candidato($a)->update(['conclusa_at' => null]);
        $this->assertSame('—', $this->celle()[0][2]);
    }

    public function test_motivi_dei_rigetti_solo_se_l_associazione_lo_sceglie(): void
    {
        [$a, $b] = [$this->domanda('Alfa'), $this->domanda('Beta')];
        $this->porta([$a, $b]);
        $this->post(route('riunioni.genera-verbale', $this->riunione));
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$a, 'ammesso'], [$b, 'respinto', ['motivo' => 'Non condivide <b>gli scopi</b>', 'favorevoli' => 0, 'contrari' => 6, 'astenuti' => 0]]]))->assertSessionHas('success');
        $this->assertStringNotContainsString('Motivi del rigetto', $this->contenutoPdf());

        IscrizioniSettings::per($this->associazione)->aggiorna(['seduta_motivo_rifiuto' => true]);
        $testo = $this->contenutoPdf();
        $this->assertStringContainsString('Motivi del rigetto', $testo);
        $this->assertMatchesRegularExpression('/2\.\s+Ada Beta: Non condivide &lt;b&gt;gli scopi&lt;\/b&gt;/', $testo);

        // Finché la decisione non è arrivata alla domanda il motivo non si scrive
        $this->candidato($b)->update(['conclusa_at' => null]);
        $this->assertStringNotContainsString('Motivi del rigetto', $this->contenutoPdf());
    }

    public function test_l_allegato_con_i_motivi_non_si_sostituisce_se_sono_stati_cancellati(): void
    {
        IscrizioniSettings::per($this->associazione)->aggiorna(['seduta_motivo_rifiuto' => true]);
        $b = $this->domanda('Beta');
        $this->porta([$b]);
        $this->post(route('riunioni.genera-verbale', $this->riunione));
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$b, 'respinto', ['motivo' => 'Fuori zona', 'favorevoli' => 0, 'contrari' => 6, 'astenuti' => 0]]]))->assertSessionHas('success');
        $allegato = fn () => Verbale::query()->sole()->getMedia(Verbale::COLLEZIONE_ALLEGATI)->sole();
        $primo = $allegato();
        $this->assertSame(1, $primo->getCustomProperty('con_motivi'));

        // Con i motivi ancora sulla domanda si rifà quanto si vuole
        $this->post(route('riunioni.ammissioni.verbale', $this->riunione))->assertSessionHas('success');
        $secondo = $allegato();
        $this->assertNotSame($primo->id, $secondo->id);

        $b->fresh()->forceFill(['motivo_rifiuto' => null])->save();
        $this->post(route('riunioni.ammissioni.verbale', $this->riunione))->assertSessionHas('warning');
        $this->assertSame($secondo->id, $allegato()->id);

        // Chi spegne la scelta vuole proprio toglierli
        IscrizioniSettings::per($this->associazione)->aggiorna(['seduta_motivo_rifiuto' => false]);
        $this->post(route('riunioni.ammissioni.verbale', $this->riunione))->assertSessionHas('success');
        $this->assertSame(0, $allegato()->getCustomProperty('con_motivi'));

        // Domanda svuotata dalla conservazione: anche senza motivi il nome cambierebbe
        $terzo = $allegato();
        $b->fresh()->forceFill(['dati_form' => []])->save();
        $this->post(route('riunioni.ammissioni.verbale', $this->riunione))->assertSessionHas('warning');
        $this->assertSame($terzo->id, $allegato()->id);
    }

    public function test_la_scelta_sui_motivi_si_salva_dal_modulo_di_iscrizione(): void
    {
        $this->assertFalse(IscrizioniSettings::per($this->associazione)->seduta_motivo_rifiuto);
        $this->get(route('configurazioni.modulo-iscrizione'))->assertOk()->assertSee('Motivo del rigetto nello stesso allegato');
        $standard = array_fill_keys(FormIscrizioneService::CAMPI_STANDARD, ['visibile' => '1', 'obbligatorio' => '0', 'ordine' => '1']);
        foreach (['1' => true, '0' => false] as $valore => $atteso) {
            $this->post(route('configurazioni.modulo-iscrizione.salva'), ['modalita_iscrizione' => Associazione::MODALITA_PREISCRIZIONE, 'seduta_motivo_rifiuto' => (string) $valore, 'campi_standard' => $standard])->assertSessionHasNoErrors();
            $this->assertSame($atteso, $this->associazione->fresh()->iscrizioni()->seduta_motivo_rifiuto);
        }
    }

    /** @return list<list<string>> celle delle righe dei candidati */
    private function celle(): array
    {
        $this->contenutoPdf();
        preg_match_all('#<tr>(.*?)</tr>#s', explode('</tbody>', $this->html)[0], $righe);
        $celle = array_map(function (string $riga): array {
            preg_match_all('#<td>(.*?)</td>#s', $riga, $trovate);

            return array_map(fn (string $c): string => trim(strip_tags($c)), $trovate[1]);
        }, $righe[1]);

        return array_values(array_filter($celle));
    }

    private function contenutoPdf(): string
    {
        $testo = '';
        view()->composer('iscrizioni.allegato-ammissioni-pdf', function ($vista) use (&$testo): void {
            $dati = $vista->getData();
            $this->html = view()->file(resource_path('views/iscrizioni/allegato-ammissioni-pdf.blade.php'), $dati)->render();
            $testo = strip_tags($this->html);
        });
        app(AllegatoAmmissioni::class)->pdf(SedutaAmmissione::query()->firstOrFail());

        return $testo;
    }

    public function test_verbale_generato_dopo_la_delibera(): void
    {
        [$a, $b] = [$this->domanda('Alfa'), $this->domanda('Beta')];
        $this->domanda('Esclusa');
        $this->porta([$a, $b]);
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$a, 'ammesso'], [$b, 'rinviato']]))->assertSessionHas('success');
        $this->post(route('riunioni.genera-verbale', $this->riunione))->assertSessionHas('success');
        $verbale = Verbale::query()->sole();
        $this->assertStringContainsString('con 5 voti favorevoli, 0 contrari e 1 astenuti, approva l\'ammissione di: Ada Alfa.', $verbale->deliberazioni);
        $this->assertStringNotContainsString('Beta', $verbale->deliberazioni);
        $this->assertCount(1, $verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI));
    }

    public function test_verbale_gia_firmato_resta_senza_allegato(): void
    {
        $domanda = $this->domanda('Alfa');
        $this->porta([$domanda]);
        $this->post(route('riunioni.genera-verbale', $this->riunione));
        $verbale = Verbale::query()->sole();
        $verbale->firmatari()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Presidente', 'firmato_at' => now()]);

        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$domanda, 'ammesso']], ['favorevoli' => 2, 'astenuti' => 0, 'anno_tesseramento' => 2027, 'quota_scadenza' => '2027-12-25']))
            // Natale: si aggiunge, non prende il posto dell'altro
            ->assertSessionHas('warning', fn (string $avviso): bool => str_contains($avviso, 'già firmato') && str_contains($avviso, 'giorno di chiusura'));
        $this->assertSame(RichiestaIscrizione::STATO_APPROVATA, $domanda->fresh()->stato);
        $this->post(route('riunioni.ammissioni.verbale', $this->riunione))->assertSessionHasErrors('verbale');
        $this->assertCount(0, $verbale->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI));
    }

    public function test_un_errore_su_una_riga_non_ferma_le_altre(): void
    {
        $altroSocio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $guasta = $this->domanda('Guasta', ['account_id' => Account::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $altroSocio->id])->id, 'created_at' => '2027-02-01 10:00:00']);
        $buona = $this->domanda('Buona');
        $this->porta([$guasta, $buona]);
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$guasta, 'ammesso'], [$buona, 'ammesso']]))->assertSessionMissing('success');
        $this->assertTrue($buona->fresh()->isApprovata());
        $this->assertTrue($guasta->fresh()->isInAttesa());
        $this->assertStringContainsString('già collegato', $this->candidato($guasta)->errore);
        $this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->assertSee('già collegato')->assertSee('Riprova')->assertSee('Bozza in PDF');
        // Una decisione in sospeso non si porta altrove
        $altra = $this->riunione(['stato' => Riunione::STATO_PIANIFICATA]);
        $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => $altra->id, 'richieste' => [$guasta->id]])->assertSessionHasErrors('richieste');

        $guasta->account->forceFill(['socio_id' => null])->save();
        $this->post(route('riunioni.ammissioni.prosegui', $this->riunione), ['riprova' => 1])->assertSessionHas('success');
        $this->assertTrue($guasta->fresh()->isApprovata());
        Notification::assertSentTimes(IscrizioneApprovataNotification::class, 2);
    }

    public function test_domanda_decisa_da_un_altro_operatore(): void
    {
        [$prima, $durante, $libera] = [$this->domanda('Prima'), $this->domanda('Durante'), $this->domanda('Libera')];
        $this->porta([$prima, $durante, $libera]);
        $collega = $this->utente('segretario');
        app(ApprovazioneIscrizioneService::class)->approva($prima, $collega);
        $dati = $this->delibera([[$durante, 'respinto', ['motivo' => 'Motivo della seduta', 'favorevoli' => 0, 'contrari' => 6, 'astenuti' => 0]], [$libera, 'ammesso']]);
        // Decisa mentre la delibera è già registrata ma non ancora applicata
        $servizio = app(SedutaAmmissioni::class);
        $this->assertSame(['Ada Prima'], $servizio->registra($this->riunione, $dati, $this->admin));
        app(ApprovazioneIscrizioneService::class)->rifiuta($durante, $collega, 'Decisa a parte');
        $this->post(route('riunioni.ammissioni.prosegui', $this->riunione));
        $this->assertSame($collega->id, $prima->fresh()->gestita_da);
        $this->assertTrue($durante->fresh()->isRifiutata());
        $this->assertStringContainsString('già stata gestita', $this->candidato($durante)->errore);
        $this->assertSame('Decisa a parte', $durante->fresh()->motivo_rifiuto);
        $this->assertNull($this->candidato($durante)->motivo);
        $this->assertTrue($libera->fresh()->isApprovata());

        $this->delete(route('riunioni.ammissioni.togli', [$this->riunione, $this->candidato($libera)->id]))->assertNotFound();
        $this->delete(route('riunioni.ammissioni.togli', [$this->riunione, $this->candidato($durante)->id]))->assertSessionHas('success');
        $this->assertTrue($this->riunione->sedutaAmmissione->completa());
        $this->assertStringContainsString('ammesse 1, respinte 0', VotazioneRiunione::query()->sole()->note);
    }

    public function test_lavoro_interrotto_riprende_senza_decidere_due_volte(): void
    {
        $domande = array_map(fn (int $i) => $this->domanda("Socio{$i}", ['created_at' => "2027-03-0{$i} 10:00:00"]), [1, 2, 3]);
        $this->porta($domande);
        $servizio = app(SedutaAmmissioni::class);
        $servizio->registra($this->riunione, $this->delibera(array_map(fn ($d) => [$d, 'ammesso'], $domande)), $this->admin);
        $seduta = $this->riunione->sedutaAmmissione;
        // Tempo finito dopo la prima domanda
        $servizio->prosegui($seduta, $this->admin, false, 0);
        $this->assertSame(2, $seduta->candidati()->daApplicare()->count());
        $this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->assertSee('Restano 2 domande')->assertSee('proseguiAmmissioni');
        // Processo ucciso dopo l'approvazione e prima di segnarla
        $seduta->candidati()->whereNotNull('conclusa_at')->update(['conclusa_at' => null]);
        $this->post(route('riunioni.ammissioni.prosegui', $this->riunione))->assertSessionHas('success');
        $this->assertSame(0, $seduta->candidati()->whereNotNull('errore')->count());
        $this->assertSame(3, RichiestaIscrizione::query()->where('stato', 'approvata')->count());
        $this->assertSame(3, Tessera::query()->count());
        Notification::assertSentTimes(IscrizioneApprovataNotification::class, 3);
    }

    public function test_voti_incoerenti(): void
    {
        $this->presenti(4);
        [$a, $b] = [$this->domanda('Alfa'), $this->domanda('Tardi', ['created_at' => '2027-03-19 10:00:00'])];
        $this->porta([$a]);
        ConflittoRiunione::query()->create(['associazione_id' => $this->associazione->id, 'riunione_id' => $this->riunione->id, 'punto_indice' => 1, 'socio_id' => $this->riunione->partecipanti()->first()->socio_id]);
        $rotta = route('riunioni.ammissioni.delibera', $this->riunione);
        $id = $this->candidato($a)->id;
        // Quattro presenti, uno in conflitto: votano in tre
        $this->post($rotta, $this->delibera([[$a, 'ammesso']], ['favorevoli' => 4, 'astenuti' => 0]))->assertSessionHasErrors('favorevoli');
        $this->post($rotta, $this->delibera([[$a, 'ammesso', ['favorevoli' => 3, 'contrari' => 1, 'astenuti' => 0]]], ['favorevoli' => 3, 'astenuti' => 0]))->assertSessionHasErrors("candidati.{$id}.esito");
        $this->post($rotta, $this->delibera([[$a, 'ammesso', ['favorevoli' => 1, 'contrari' => 2, 'astenuti' => 0]]], ['favorevoli' => 3, 'astenuti' => 0]))->assertSessionHasErrors("candidati.{$id}.esito");
        $this->post($rotta, $this->delibera([[$a, 'ammesso', ['favorevoli' => 1]]], ['favorevoli' => 3, 'astenuti' => 0]))->assertSessionHasErrors("candidati.{$id}.contrari");
        $this->post($rotta, $this->delibera([[$a, 'respinto']], ['favorevoli' => 0, 'astenuti' => 0]))->assertSessionHasErrors("candidati.{$id}.motivo");
        $this->post($rotta, $this->delibera([[$a, 'ammesso']], ['favorevoli' => 3, 'astenuti' => 0, 'delibera_data' => '2027-03-10']))->assertSessionHasErrors('delibera_data');
        $this->post($rotta, $this->delibera([[$a, 'ammesso']], ['favorevoli' => 3, 'astenuti' => 0, 'delibera_data' => '2027-03-21']))->assertSessionHasErrors('delibera_data');
        $this->porta([$b]);
        $this->post($rotta, $this->delibera([[$a, 'ammesso']], ['favorevoli' => 3, 'astenuti' => 0]))->assertSessionHasErrors("candidati.{$this->candidato($b)->id}.esito");
        $this->post($rotta, $this->delibera([[$a, 'ammesso'], [$b, 'ammesso']], ['favorevoli' => 3, 'astenuti' => 0]))->assertSessionHasErrors("candidati.{$this->candidato($b)->id}.esito");
        $this->assertTrue($a->fresh()->isInAttesa());
        $this->assertFalse($this->riunione->sedutaAmmissione->registrata());
        $this->post($rotta, $this->delibera([[$a, 'ammesso'], [$b, 'rinviato']], ['favorevoli' => 3, 'astenuti' => 0]))->assertSessionHasNoErrors();
        $this->assertTrue($a->fresh()->isApprovata());
    }

    public function test_l_esito_segue_il_voto_sulla_persona(): void
    {
        [$a, $b, $c] = [$this->domanda('Alfa'), $this->domanda('Beta'), $this->domanda('Gamma')];
        $this->porta([$a, $b, $c]);
        $rotta = route('riunioni.ammissioni.delibera', $this->riunione);
        $voto = fn (int $favorevoli, int $contrari): array => ['favorevoli' => $favorevoli, 'contrari' => $contrari, 'astenuti' => 0];
        $motivo = ['motivo' => 'Requisito mancante'];
        $riga = "candidati.{$this->candidato($b)->id}.esito";
        // Respinto con il voto comune a favore, o con un voto suo a favore
        // La pagina si legge seguendo l'invio: controllare prima la sessione le toglie gli errori
        $pagina = $this->from(route('riunioni.ammissioni', $this->riunione))->followingRedirects()
            ->post($rotta, $this->delibera([[$a, 'ammesso'], [$c, 'rinviato'], [$b, 'respinto', $motivo]]))->assertOk()
            ->assertSee('Ada Beta: il voto comune è a favore dell\'ammissione. Per respingere la domanda scrivi in «Voto diverso per questo candidato» i voti su questa persona.');
        $this->assertMatchesRegularExpression('/<details class="mt-2 small"[^>]*\sopen\b/', (string) $pagina->getContent());
        $this->post($rotta, $this->delibera([[$a, 'ammesso'], [$c, 'rinviato'], [$b, 'respinto', $motivo + $voto(3, 2)]]))->assertSessionHasErrors($riga);
        // Con più contrari, o senza favorevoli, non si ammette
        $this->post($rotta, $this->delibera([[$a, 'ammesso'], [$c, 'rinviato'], [$b, 'ammesso', $voto(2, 3)]]))->assertSessionHasErrors($riga);
        $this->post($rotta, $this->delibera([[$a, 'ammesso'], [$c, 'rinviato'], [$b, 'ammesso', $voto(0, 0)]]))->assertSessionHasErrors($riga);
        $this->assertFalse($this->riunione->sedutaAmmissione()->sole()->registrata());
        // In parità decide lo statuto: si può respingere, e ammettere
        $this->post($rotta, $this->delibera([[$a, 'ammesso'], [$c, 'ammesso', $voto(3, 3)], [$b, 'respinto', $motivo + $voto(3, 3)]]))->assertSessionHasNoErrors();
        $this->assertTrue($c->fresh()->isApprovata());
        $this->assertTrue($b->fresh()->isRifiutata());
        $votazione = VotazioneRiunione::query()->sole();
        $this->assertSame(['approvato', 5, 0], [$votazione->esito, $votazione->favorevoli, $votazione->contrari]);
        $this->assertStringContainsString('Su alcune il voto è stato diverso', $votazione->note);
    }

    public function test_tutti_respinti_il_verbale_riporta_i_voti_contrari(): void
    {
        [$a, $b] = [$this->domanda('Alfa'), $this->domanda('Beta', ['created_at' => '2027-03-02 10:00:00'])];
        $this->porta([$a, $b]);
        // Il voto comune resta quello proposto dalla pagina, ma non vale per nessuno
        $suo = ['motivo' => 'Requisito mancante', 'favorevoli' => 1, 'contrari' => 4, 'astenuti' => 1];
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$a, 'respinto', $suo], [$b, 'respinto', $suo]]))->assertSessionHasNoErrors();

        $votazione = VotazioneRiunione::query()->sole();
        $this->assertSame(['respinto', 1, 4, 1], [$votazione->esito, $votazione->favorevoli, $votazione->contrari, $votazione->astenuti]);
        $this->assertStringNotContainsString('diverso', $votazione->note);
        $this->assertStringContainsString('Voti: favorevoli 1, contrari 4, astenuti 1', $this->contenutoPdf());
        $this->post(route('riunioni.genera-verbale', $this->riunione));
        $deliberazioni = Verbale::query()->sole()->deliberazioni;
        $this->assertStringContainsString('Respinto (favorevoli 1, contrari 4, astenuti 1)', $deliberazioni);
        $this->assertStringContainsString('con 1 voti favorevoli, 4 contrari e 1 astenuti, respinge l\'ammissione di: Ada Alfa, Ada Beta.', $deliberazioni);
        $this->assertStringNotContainsString('favorevoli 5', $deliberazioni);
    }

    public function test_il_punto_resta_della_seduta_se_cambia_l_ordine_del_giorno(): void
    {
        $a = $this->domanda('Alfa');
        $this->porta([$a]);
        $salva = fn (array $punti) => $this->put(route('riunioni.update', $this->riunione), ['titolo' => 'Direttivo', 'organo' => 'direttivo', 'data_ora' => '2027-03-18 21:00', 'stato' => Riunione::STATO_SVOLTA, 'odg' => array_map(fn (string $p): array => ['punto' => $p], $punti)]);
        $aMano = fn (int $punto) => $this->post(route('riunioni.votazioni.store', $this->riunione), ['punto_indice' => $punto, 'esito' => 'approvato', 'favorevoli' => 9, 'contrari' => 0, 'astenuti' => 0]);

        // Tolto o rinominato: no. Spostato e senza «Testo per il verbale»: sì
        $salva(['Varie'])->assertSessionHasErrors('odg');
        $salva(['Varie', 'Altro titolo'])->assertSessionHasErrors('odg');
        $salva([SedutaAmmissioni::PUNTO_ODG, 'Varie', 'Bilancio'])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('modello', $this->riunione->fresh()->odg[0]);
        $this->assertSame(0, $this->riunione->sedutaAmmissione()->sole()->punto_indice);
        $this->get(route('riunioni.show', $this->riunione))->assertSee('I voti si registrano in');
        $aMano(0)->assertRedirect(route('riunioni.ammissioni', $this->riunione));
        $aMano(1)->assertRedirect(route('riunioni.show', $this->riunione));

        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$a, 'ammesso']]))->assertSessionHasNoErrors();
        $this->assertCount(3, $this->riunione->fresh()->odg);
        $aMano(0)->assertRedirect(route('riunioni.ammissioni', $this->riunione));
        $this->assertSame(5, VotazioneRiunione::query()->where('punto_indice', 0)->sole()->favorevoli);
    }

    public function test_riunione_non_adatta_e_voto_dal_punto(): void
    {
        $a = $this->domanda('Alfa');
        $assemblea = Riunione::factory()->assemblea()->create(['associazione_id' => $this->associazione->id]);
        $annullata = $this->riunione(['stato' => Riunione::STATO_ANNULLATA]);
        foreach ([$assemblea, $annullata] as $riunione) {
            $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => $riunione->id, 'richieste' => [$a->id]])->assertSessionHasErrors('riunione_id');
        }
        $this->get(route('riunioni.ammissioni', $assemblea))->assertRedirect(route('riunioni.show', $assemblea));

        $pianificata = $this->riunione(['stato' => Riunione::STATO_PIANIFICATA]);
        $this->porta([$a], $pianificata);
        $this->post(route('riunioni.ammissioni.delibera', $pianificata), $this->delibera([[$a, 'ammesso']]))->assertSessionHasErrors('delibera');
        $this->get(route('riunioni.ammissioni', $pianificata))->assertOk()->assertSee('quando la riunione è svolta');
        // Spostata: resta in una seduta sola
        $this->porta([$a]);
        $this->assertSame($this->riunione->id, SedutaAmmissione::query()->sole()->riunione_id);
        $this->post(route('riunioni.votazioni.store', $this->riunione), ['punto_indice' => 1, 'esito' => 'approvato', 'favorevoli' => 9, 'contrari' => 0, 'astenuti' => 0])->assertRedirect(route('riunioni.ammissioni', $this->riunione));
        $this->assertSame(0, VotazioneRiunione::query()->count());
        $this->delete(route('riunioni.ammissioni.togli', [$this->riunione, $this->candidato($a)->id]))->assertSessionHas('success');
        $this->assertSame(0, SedutaAmmissione::query()->count());
        $this->assertTrue($a->fresh()->isInAttesa());
    }

    public function test_permessi_sede_e_altra_associazione(): void
    {
        $a = $this->domanda('Alfa');
        $this->porta([$a]);
        $rotte = fn () => [
            $this->get(route('riunioni.ammissioni', $this->riunione)),
            $this->get(route('riunioni.ammissioni.pdf', $this->riunione)),
            $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$a, 'ammesso']])),
            $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => $this->riunione->id, 'richieste' => [$a->id]]),
        ];
        $dati = $this->delibera([[$a, 'ammesso']]);

        // Vede riunioni e richieste, ma non le modifica
        $this->actingAs($this->utente('tesoriere'));
        $this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->assertDontSee('Registra la delibera');
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $dati)->assertForbidden();
        $this->delete(route('riunioni.ammissioni.togli', [$this->riunione, $this->candidato($a)->id]))->assertForbidden();

        // Chi vede una sola sede avrebbe un elenco incompleto
        $segretario = $this->utente('segretario', ['limitato_sedi' => true]);
        $this->actingAs($segretario);
        foreach ($rotte() as $risposta) {
            $risposta->assertForbidden();
        }

        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->syncRoles(['admin_associazione']);
        $riunioneLoro = Riunione::factory()->create(['associazione_id' => $altra->id]);
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id]);
        $this->get(route('riunioni.ammissioni', $this->riunione))->assertNotFound();
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $dati)->assertNotFound();
        $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => $riunioneLoro->id, 'richieste' => [$a->id]])->assertSessionHasErrors('richieste');
        $this->assertTrue($a->fresh()->isInAttesa());
    }

    public function test_allegato_nel_verbale_solo_da_chi_gestisce_le_iscrizioni(): void
    {
        $a = $this->domanda('Alfa');
        $this->porta([$a]);
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$a, 'ammesso']]))->assertSessionHas('success');
        $segretario = $this->utente('segretario', ['limitato_sedi' => true]);
        $this->actingAs($segretario)->post(route('riunioni.genera-verbale', $this->riunione))->assertSessionHas('success');
        $verbale = Verbale::query()->sole();
        $this->assertCount(0, $verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI));
        $this->assertStringNotContainsString('Alfa', $verbale->deliberazioni);

        // Senza limiti di sede, ma senza il permesso sulle iscrizioni
        $this->riunione->forceFill(['verbale_id' => null])->save();
        $verbale->forceDelete();
        $senza = $this->utente('operatore');
        $senza->syncRoles([]);
        $senza->syncPermissions(['riunioni.view', 'riunioni.update', 'verbali.view', 'verbali.update']);
        $this->actingAs($senza->fresh())->post(route('riunioni.genera-verbale', $this->riunione))->assertSessionHas('success');
        $verbale = Verbale::query()->sole();
        $this->assertCount(0, $verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI));

        $this->actingAs($this->admin)->post(route('riunioni.ammissioni.verbale', $this->riunione))->assertSessionHas('success');
        $this->assertCount(1, $verbale->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI));
    }

    public function test_motivo_ed_errore_spariscono_con_i_dati_della_domanda(): void
    {
        $sporca = function (RichiestaIscrizione $domanda): CandidatoSeduta {
            $candidato = $this->candidato($domanda);
            $candidato->update(['esito' => 'respinto', 'motivo' => 'Motivo privato', 'errore' => 'Errore privato']);

            return $candidato;
        };
        [$a, $b, $c, $altra] = [$this->domanda('Alfa'), $this->domanda('Beta'), $this->domanda('Gamma'), $this->domanda('Altra')];
        $this->porta([$a, $b, $c, $altra]);
        $righe = array_map($sporca, [$a, $b, $c, $altra]);
        $this->assertSame('Motivo privato', app(DatiPersonali::class)->account($a->account)['richieste_iscrizione'][0]['sedute'][0]['motivo']);

        $a->forceFill(['stato' => RichiestaIscrizione::STATO_RIFIUTATA, 'motivo_rifiuto' => 'Motivo privato', 'gestita_at' => now()->subMonths(13)])->save();
        RegolaConservazione::query()->create(['associazione_id' => $this->associazione->id, 'categoria' => 'domande_rifiutate', 'mesi' => 12]);
        $conservazione = app(Conservazione::class);
        $this->assertSame(1, $conservazione->applica($this->associazione->id, $conservazione->anteprima($this->associazione->id))['domande_rifiutate']);
        app(AnonimizzaSocio::class)->riduci($b->socio);
        $c->account->anonimizza();

        foreach ([0, 1, 2] as $i) {
            $this->assertNull($righe[$i]->fresh()->motivo);
            $this->assertNull($righe[$i]->fresh()->errore);
        }
        $this->assertSame('Motivo privato', $righe[3]->fresh()->motivo);
    }

    public function test_dati_personali_con_esito_e_voti(): void
    {
        $a = $this->domanda('Alfa');
        $this->porta([$a]);
        $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $this->delibera([[$a, 'ammesso']]))->assertSessionHas('success');
        $sedute = app(DatiPersonali::class)->account($a->account)['richieste_iscrizione'][0]['sedute'];
        $this->assertSame([['delibera' => '7/2027', 'esito' => 'ammesso', 'motivo' => null, 'voti' => ['favorevoli' => 5, 'contrari' => 0, 'astenuti' => 1]]], $sedute);
    }

    public function test_chi_e_stato_deciso_da_altri_esce_dalla_delibera_e_lo_si_dice(): void
    {
        [$a, $b] = [$this->domanda('Alfa'), $this->domanda('Beta')];
        $this->porta([$a, $b]);
        $dati = $this->delibera([[$a, 'ammesso'], [$b, 'ammesso']]);
        $b->forceFill(['stato' => RichiestaIscrizione::STATO_APPROVATA])->saveQuietly();
        $risposta = $this->post(route('riunioni.ammissioni.delibera', $this->riunione), $dati)->assertSessionHasNoErrors();
        $avvisi = (string) json_encode($risposta->baseResponse->getSession()->all(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Già decise da altri e tolte da questa delibera: Ada Beta.', $avvisi);
        $this->assertSame(1, CandidatoSeduta::query()->count());

        // Se nessuno è uscito, non si dice nulla
        $altra = $this->riunione(['data_ora' => '2027-03-18 22:00:00']);
        $c = $this->domanda('Gamma');
        $this->porta([$c], $altra);
        session()->forget('warning');
        $this->post(route('riunioni.ammissioni.delibera', $altra), $this->delibera([[$c, 'ammesso']], ['delibera_numero' => '8/2027']))->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Già decise da altri', (string) json_encode(session()->all(), JSON_UNESCAPED_UNICODE));
    }
}
