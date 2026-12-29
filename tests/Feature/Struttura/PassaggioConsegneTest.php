<?php

namespace Tests\Feature\Struttura;

use App\Models\ArticoloMateriale;
use App\Models\Associazione;
use App\Models\AttivitaAdmin;
use App\Models\Attrezzatura;
use App\Models\Carica;
use App\Models\ConsegnaMateriale;
use App\Models\ManualePagina;
use App\Models\OpportunitaCrm;
use App\Models\PassaggioConsegne;
use App\Models\PrestitoAttrezzatura;
use App\Models\Progetto;
use App\Models\RegolaConservazione;
use App\Models\RichiestaSegreteria;
use App\Models\Scadenza;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Models\VocePassaggioConsegne;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use App\Services\Struttura\PassaggioDiConsegne;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Passaggio di consegne: che cosa ha in mano chi lascia, a chi passa, quando finisce il suo accesso. */
class PassaggioConsegneTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Utente $uscente;

    private Utente $nuovo;

    private Carica $carica;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->travelTo('2027-03-01 09:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->admin = $this->staff(Utente::RUOLO_ADMIN_ASSOCIAZIONE, ['nome' => 'Ada', 'cognome' => 'Capo']);
        $this->uscente = $this->staff('tesoriere', ['nome' => 'Ugo', 'cognome' => 'Esce', 'email' => 'Ugo@example.com']);
        $this->nuovo = $this->staff('segretario', ['nome' => 'Nora', 'cognome' => 'Entra']);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ugo', 'cognome' => 'Esce', 'email' => 'ugo@example.com']);
        $this->carica = Carica::factory()->create(['socio_id' => $socio->id, 'ruolo' => 'Tesoriere', 'fine' => '2027-03-10']);
        session(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->admin);
    }

    /** @param  array<string, mixed>  $dati */
    private function staff(string $ruolo, array $dati = []): Utente
    {
        $fabbrica = $ruolo === Utente::RUOLO_ADMIN_ASSOCIAZIONE ? Utente::factory()->adminAssociazione() : Utente::factory()->operatore();
        $utente = $fabbrica->create($dati + ['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function scadenza(string $titolo = 'Pagare l\'affitto', ?Utente $di = null): Scadenza
    {
        return Scadenza::create(['associazione_id' => $this->associazione->id, 'titolo' => $titolo, 'data_scadenza' => '2027-04-01', 'tipo_scadenza' => 'Generale', 'priorita' => 'Media', 'stato' => Scadenza::STATO_ATTIVA, 'assegnato_a' => ($di ?? $this->uscente)->id]);
    }

    /** @param  list<string>  $promemoria */
    private function apri(array $promemoria = []): PassaggioConsegne
    {
        $prima = PassaggioConsegne::query()->pluck('id');
        $this->post(route('passaggi-consegne.store'), ['carica_id' => $this->carica->id, 'utente_id' => $this->uscente->id, 'data' => '2027-03-10', 'promemoria' => $promemoria])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        return PassaggioConsegne::query()->whereNotIn('id', $prima)->sole();
    }

    private function voce(PassaggioConsegne $passaggio, string $tipo): VocePassaggioConsegne
    {
        return $passaggio->voci()->where('tipo', $tipo)->firstOrFail();
    }

    public function test_la_pagina_propone_l_utente_con_la_stessa_email(): void
    {
        $this->get(route('organi-sociali.index'))->assertOk()->assertSee(route('passaggi-consegne.create', ['carica' => $this->carica->id]), false);
        $this->get(route('passaggi-consegne.create', ['carica' => $this->carica->id]))->assertOk()
            ->assertSee('value="'.$this->uscente->id.'" selected', false)->assertSee('stessa email')->assertSee('value="2027-03-10"', false)
            ->assertSee('id="promemoria-banca" name="promemoria[]" value="banca" checked', false);

        $this->carica->update(['ruolo' => 'Consigliere']);
        $this->carica->socio->update(['email' => null]);
        $this->get(route('passaggi-consegne.create', ['carica' => $this->carica->id]))->assertOk()
            ->assertDontSee('stessa email')->assertDontSee('value="banca" checked', false);
    }

    public function test_raccoglie_tutto_cio_che_ha_in_mano_e_niente_di_gia_chiuso(): void
    {
        $base = ['associazione_id' => $this->associazione->id];
        $this->scadenza();
        $this->scadenza('Finita')->update(['stato' => Scadenza::STATO_COMPLETATA]);
        $this->scadenza('Di Nora', $this->nuovo);
        AttivitaAdmin::factory()->create($base + ['titolo' => 'Chiamare il Comune', 'assegnatario_id' => $this->uscente->id]);
        AttivitaAdmin::factory()->create($base + ['titolo' => 'Fatta', 'assegnatario_id' => $this->uscente->id, 'stato' => AttivitaAdmin::STATO_COMPLETATA]);
        Progetto::factory()->create($base + ['nome' => 'Orto', 'responsabile_id' => $this->uscente->id]);
        Progetto::factory()->create($base + ['nome' => 'Vecchio', 'responsabile_id' => $this->uscente->id, 'stato' => Progetto::STATO_CONCLUSO]);
        OpportunitaCrm::create($base + ['pipeline' => 'sponsor', 'fase' => 'contatto', 'posizione' => 1, 'titolo' => 'Panificio Rossi', 'responsabile_id' => $this->uscente->id]);
        ManualePagina::create($base + ['sezione' => 'Cassa', 'titolo' => 'Chiusura cassa', 'contenuto' => 'x', 'visibilita' => 'staff', 'responsabile_utente_id' => $this->uscente->id]);
        RichiestaSegreteria::create($base + ['socio_id' => $this->carica->socio_id, 'richiedente' => 'Anna Neri', 'argomento' => 'quota', 'oggetto' => 'Motivo riservato', 'ultimo_messaggio_il' => now(), 'assegnata_a' => $this->uscente->id]);
        $attrezzatura = Attrezzatura::factory()->create($base + ['nome' => 'Proiettore']);
        PrestitoAttrezzatura::factory()->create(['attrezzatura_id' => $attrezzatura->id, 'socio_id' => $this->carica->socio_id, 'restituzione_prevista' => '2027-03-05']);
        PrestitoAttrezzatura::factory()->create(['attrezzatura_id' => $attrezzatura->id, 'socio_id' => $this->carica->socio_id, 'restituito_at' => now()]);
        $divisa = ArticoloMateriale::create($base + ['nome' => 'Divisa', 'da_restituire' => true]);
        $maglietta = ArticoloMateriale::create($base + ['nome' => 'Maglietta', 'da_restituire' => false]);
        foreach ([$divisa, $maglietta] as $articolo) {
            ConsegnaMateriale::create($base + ['articolo_id' => $articolo->id, 'socio_id' => $this->carica->socio_id, 'quantita' => 1, 'taglia' => 'M', 'consegnato_il' => '2027-01-10']);
        }
        $verbale = Verbale::create($base + ['titolo' => 'Direttivo di febbraio', 'numero' => 1, 'anno' => 2027, 'data_riunione' => '2027-02-10', 'tipo_riunione' => 'Consiglio Direttivo']);
        VerbaleFirmatario::create($base + ['verbale_id' => $verbale->id, 'socio_id' => $this->carica->socio_id, 'ruolo' => 'Segretario']);
        VerbaleFirmatario::create($base + ['verbale_id' => $verbale->id, 'utente_id' => $this->uscente->id, 'ruolo' => 'Presidente', 'firmato_at' => now()]);

        $passaggio = $this->apri(['pec']);

        $this->assertSame(['Tesoriere', 'Ugo Esce', $this->carica->socio_id, $this->uscente->id], [$passaggio->incarico, $passaggio->persona, $passaggio->socio_id, $passaggio->utente_id]);
        $attese = [
            'accesso' => 'Accesso con '.$this->uscente->email, 'scadenza' => 'Pagare l\'affitto', 'attivita' => 'Chiamare il Comune', 'progetto' => 'Orto', 'trattativa' => 'Panificio Rossi',
            'procedura' => 'Chiusura cassa', 'richiesta' => 'Richiesta del 01/03/2027', 'prestito' => '1 × Proiettore', 'materiale' => '1 × Divisa (M)', 'firma' => 'Direttivo di febbraio',
            'altro' => PassaggioDiConsegne::PROMEMORIA['pec'],
        ];
        $this->assertEquals($attese, $passaggio->voci()->pluck('titolo', 'tipo')->all());
        $this->assertSame(count($attese), $passaggio->voci()->count());
        $this->assertSame('entro il 01/04/2027', $this->voce($passaggio, 'scadenza')->dettaglio);

        // Il verbale gira fuori: della richiesta di un socio non c'è né chi né cosa
        $this->get(route('passaggi-consegne.show', $passaggio))->assertOk()->assertSee('Panificio Rossi')->assertSee('Mancano 11 voci')
            ->assertDontSee('Motivo riservato')->assertDontSee('Anna Neri');
        $this->get(route('passaggi-consegne.index'))->assertOk()->assertSee('Da fare: 11 su 11');
    }

    public function test_senza_utente_o_senza_carica_raccoglie_solo_la_sua_parte(): void
    {
        $this->scadenza();
        $this->post(route('passaggi-consegne.store'), ['data' => '2027-03-10'])->assertSessionHasErrors('carica_id');
        $this->post(route('passaggi-consegne.store'), ['carica_id' => $this->carica->id, 'data' => '2027-03-10'])->assertSessionHasNoErrors();
        $soloSocio = PassaggioConsegne::query()->sole();
        $this->assertSame(0, $soloSocio->voci()->count());
        $this->get(route('passaggi-consegne.show', $soloSocio))->assertOk()->assertSee('non risulta niente a suo nome');
        $soloSocio->delete();

        $this->post(route('passaggi-consegne.store'), ['utente_id' => $this->uscente->id, 'data' => '2027-03-10'])->assertSessionHasNoErrors();
        $soloUtente = PassaggioConsegne::query()->sole();
        $this->assertSame(['Ugo Esce', null, 'Tesoriere'], [$soloUtente->persona, $soloUtente->socio_id, $soloUtente->incarico]);
        $this->assertSame(2, $soloUtente->voci()->count());

        // Un secondo passaggio per la stessa persona riporta a quello aperto
        $this->post(route('passaggi-consegne.store'), ['utente_id' => $this->uscente->id, 'data' => '2027-03-10'])->assertRedirect(route('passaggi-consegne.show', $soloUtente))->assertSessionHas('warning');
        $this->assertSame(1, PassaggioConsegne::query()->count());
    }

    public function test_passare_cambia_la_persona_solo_se_puo_seguirla(): void
    {
        $scadenza = $this->scadenza();
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Orto', 'responsabile_id' => $this->uscente->id]);
        $passaggio = $this->apri();
        $voci = [$this->voce($passaggio, 'scadenza')->id, $this->voce($passaggio, 'progetto')->id, $this->voce($passaggio, 'accesso')->id];
        $soloSpazi = $this->staff('operatore', ['nome' => 'Olga', 'cognome' => 'Limitata']);
        $soloSpazi->syncRoles([]);
        $soloSpazi->syncPermissions(['scadenze.view']);

        $this->post(route('passaggi-consegne.passa', $passaggio), ['a' => $soloSpazi->id])->assertSessionHasErrors('voci');
        $this->post(route('passaggi-consegne.passa', $passaggio), ['voci' => $voci, 'a' => $this->uscente->id])->assertSessionHasErrors('a');
        $this->post(route('passaggi-consegne.passa', $passaggio), ['voci' => $voci, 'a' => $soloSpazi->id])
            ->assertSessionHas('success')->assertSessionHas('warning', fn (string $m): bool => str_contains($m, 'Orto: Olga Limitata non può seguirla') && ! str_contains($m, 'affitto'));
        $this->assertSame($soloSpazi->id, $scadenza->fresh()->assegnato_a);
        $this->assertSame($this->uscente->id, $progetto->fresh()->responsabile_id);

        $this->post(route('passaggi-consegne.passa', $passaggio), ['voci' => $voci, 'a' => $this->nuovo->id])->assertSessionHas('success');
        $this->assertSame($this->nuovo->id, $progetto->fresh()->responsabile_id);
        $voce = $this->voce($passaggio, 'progetto');
        $this->assertSame([VocePassaggioConsegne::PASSATA, 'Nora Entra', 'Ada Capo'], [$voce->esito, $voce->passata_a, $voce->fatta_da]);
        // Già passata: resta com'è. L'accesso non si passa mai
        $this->assertSame($soloSpazi->id, $scadenza->fresh()->assegnato_a);
        $this->assertSame(VocePassaggioConsegne::DA_FARE, $this->voce($passaggio, 'accesso')->esito);
        $this->put(route('passaggi-consegne.voci.update', [$passaggio, $voce->id]), ['esito' => 'da_fare'])->assertSessionHasErrors('esito');
    }

    public function test_non_si_passa_cio_che_nel_frattempo_e_di_un_altro(): void
    {
        $scadenza = $this->scadenza();
        $passaggio = $this->apri();
        $terzo = $this->staff('segretario');
        $scadenza->update(['assegnato_a' => $terzo->id]);

        $this->post(route('passaggi-consegne.passa', $passaggio), ['voci' => [$this->voce($passaggio, 'scadenza')->id], 'a' => $this->nuovo->id])
            ->assertSessionHas('warning', fn (string $m): bool => str_contains($m, 'non è più di Ugo Esce'));
        $this->assertSame($terzo->id, $scadenza->fresh()->assegnato_a);
    }

    public function test_aggiorna_elenco_aggiunge_il_nuovo_e_chiude_il_gia_sistemato(): void
    {
        $prima = $this->scadenza('Prima');
        $data = $this->scadenza('Ridata');
        $decisa = $this->scadenza('Resta a Ugo');
        $passaggio = $this->apri();
        $di = fn (Scadenza $s): VocePassaggioConsegne => $passaggio->voci()->where('riferimento_id', $s->id)->sole();
        $this->put(route('passaggi-consegne.voci.update', [$passaggio, $di($decisa)->id]), ['esito' => 'non_serve', 'nota' => 'Continua lui'])->assertSessionHas('success');
        $this->post(route('passaggi-consegne.passa', $passaggio), ['voci' => [$di($data)->id], 'a' => $this->nuovo->id]);
        $prima->update(['stato' => Scadenza::STATO_COMPLETATA]);
        $data->fresh()->update(['assegnato_a' => $this->uscente->id]);
        $nuova = $this->scadenza('Nuova');

        $this->post(route('passaggi-consegne.aggiorna', $passaggio))->assertSessionHas('success', 'Elenco aggiornato: 2 voci nuove da fare.');
        $this->assertSame([VocePassaggioConsegne::FATTA, 'Risulta già sistemata'], [$di($prima)->esito, $di($prima)->nota]);
        $this->assertSame([VocePassaggioConsegne::DA_FARE, null], [$di($data)->esito, $di($data)->passata_a]);
        $this->assertSame(VocePassaggioConsegne::DA_FARE, $di($nuova)->esito);
        $this->assertSame([VocePassaggioConsegne::NON_SERVE, 'Continua lui'], [$di($decisa)->esito, $di($decisa)->nota]);

        $this->post(route('passaggi-consegne.aggiorna', $passaggio))->assertSessionHas('success', 'Elenco aggiornato: niente di nuovo da fare.');
        $this->assertSame(5, $passaggio->voci()->count());
    }

    public function test_l_accesso_finisce_solo_con_la_conferma(): void
    {
        $passaggio = $this->apri();
        $this->assertNull($this->uscente->fresh()->accesso_fino_al);
        $this->get(route('passaggi-consegne.show', $passaggio))->assertOk()->assertSee('name="conferma"', false);

        $this->post(route('passaggi-consegne.accesso', $passaggio), ['fino' => '2027-03-10'])->assertSessionHasErrors('conferma');
        $this->post(route('passaggi-consegne.accesso', $passaggio), ['fino' => '2027-02-28', 'conferma' => 1])->assertSessionHasErrors('fino');
        $this->assertNull($this->uscente->fresh()->accesso_fino_al);
        $this->assertSame(VocePassaggioConsegne::DA_FARE, $this->voce($passaggio, 'accesso')->esito);

        $this->post(route('passaggi-consegne.accesso', $passaggio), ['fino' => '2027-03-10', 'conferma' => 1])->assertSessionHas('success');
        $this->assertSame('2027-03-10', $this->uscente->fresh()->accesso_fino_al->toDateString());
        $voce = $this->voce($passaggio, 'accesso');
        $this->assertSame([VocePassaggioConsegne::FATTA, 'Ultimo giorno di accesso: 10/03/2027', 'Ada Capo'], [$voce->esito, $voce->nota, $voce->fatta_da]);
        // I ruoli restano: dopo quel giorno non entra, ma si può tornare indietro
        $this->assertTrue($this->uscente->fresh()->hasRole('tesoriere'));
    }

    public function test_l_accesso_di_un_amministratore_e_senza_il_permesso_sui_ruoli_non_si_tocca(): void
    {
        $altro = $this->staff(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $this->post(route('passaggi-consegne.store'), ['utente_id' => $altro->id, 'data' => '2027-03-10'])->assertSessionHasNoErrors();
        $diAdmin = PassaggioConsegne::query()->sole();
        $this->get(route('passaggi-consegne.show', $diAdmin))->assertOk()->assertDontSee('name="conferma"', false)->assertSee('chi gestisce la piattaforma');
        $this->post(route('passaggi-consegne.accesso', $diAdmin), ['fino' => '2027-03-10', 'conferma' => 1])->assertForbidden();

        // Il presidente prepara la lista, ma i ruoli li cambia l'amministratore
        $passaggio = $this->apri();
        $this->actingAs($this->staff('presidente'));
        $this->get(route('passaggi-consegne.show', $passaggio))->assertOk()->assertDontSee('name="conferma"', false)->assertSee('lo toglie un amministratore');
        $this->post(route('passaggi-consegne.accesso', $passaggio), ['fino' => '2027-03-10', 'conferma' => 1])->assertForbidden();
        $this->assertNull($this->uscente->fresh()->accesso_fino_al);
    }

    public function test_si_chiude_solo_a_lista_finita_e_poi_non_cambia_piu(): void
    {
        $passaggio = $this->apri(['chiavi']);
        $this->post(route('passaggi-consegne.voci.store', $passaggio), ['titolo' => ''])->assertSessionHasErrors('titolo');
        $this->post(route('passaggi-consegne.voci.store', $passaggio), ['titolo' => 'Registratore di cassa', 'dettaglio' => 'In sede'])->assertSessionHas('success');
        $this->post(route('passaggi-consegne.chiudi', $passaggio))->assertSessionHas('warning', 'Mancano ancora 3 voci: sistemale, passale o segna che non servono.');

        foreach ($passaggio->voci()->get() as $voce) {
            $this->put(route('passaggi-consegne.voci.update', [$passaggio, $voce->id]), ['esito' => 'fatta']);
        }
        // Una scadenza affidata all'ultimo momento ferma la chiusura
        $scadenza = $this->scadenza('Ultimo minuto');
        $this->post(route('passaggi-consegne.chiudi', $passaggio))->assertSessionHas('warning', 'Manca ancora una voce: sistemala, passala o segna che non serve.');
        $this->assertFalse($passaggio->fresh()->chiuso());
        $scadenza->update(['stato' => Scadenza::STATO_COMPLETATA]);
        $this->post(route('passaggi-consegne.chiudi', $passaggio))->assertSessionHas('success');
        $this->assertSame([PassaggioConsegne::CHIUSO, 'Ada Capo'], [$passaggio->fresh()->stato, $passaggio->fresh()->chiuso_da]);

        $voce = $this->voce($passaggio, 'altro');
        $this->put(route('passaggi-consegne.voci.update', [$passaggio, $voce->id]), ['esito' => 'da_fare'])->assertSessionHasErrors('passaggio');
        $this->post(route('passaggi-consegne.voci.store', $passaggio), ['titolo' => 'Dopo'])->assertSessionHasErrors('passaggio');
        $this->post(route('passaggi-consegne.aggiorna', $passaggio))->assertSessionHasErrors('passaggio');
        $this->post(route('passaggi-consegne.accesso', $passaggio), ['fino' => '2027-03-10', 'conferma' => 1])->assertSessionHasErrors('passaggio');
        $this->post(route('passaggi-consegne.passa', $passaggio), ['voci' => [$voce->id], 'a' => $this->nuovo->id])->assertSessionHasErrors('passaggio');
        $this->assertNull($this->uscente->fresh()->accesso_fino_al);
        $this->assertSame(VocePassaggioConsegne::FATTA, $voce->fresh()->esito);
        $this->get(route('passaggi-consegne.show', $passaggio))->assertOk()->assertSee('Verbale in PDF')->assertDontSee('Aggiorna elenco');
    }

    public function test_verbale_in_pdf(): void
    {
        $this->scadenza('Bolletta <b>luce</b>');
        $passaggio = $this->apri();
        $this->post(route('passaggi-consegne.passa', $passaggio), ['voci' => [$this->voce($passaggio, 'scadenza')->id], 'a' => $this->nuovo->id]);

        $risposta = $this->get(route('passaggi-consegne.pdf', $passaggio))->assertOk()->assertHeader('content-type', 'application/pdf')->assertDownload('passaggio-consegne-ugo-esce-2027-03-10.pdf');
        $this->assertStringStartsWith('%PDF', (string) $risposta->getContent());

        $html = fn (): string => view('struttura.passaggi-consegne.pdf', ['passaggio' => $passaggio->fresh(), 'voci' => $passaggio->voci()->get()->groupBy('tipo'), 'associazione' => $this->associazione, 'logoImg' => ''])->render();
        $this->assertStringContainsString('bozza, non ancora chiuso', $html());
        $this->assertStringContainsString('Bolletta &lt;b&gt;luce&lt;/b&gt;', $html());
        $this->assertStringContainsString('Passata a Nora Entra, 01/03/2027 (Ada Capo)', $html());

        $this->put(route('passaggi-consegne.voci.update', [$passaggio, $this->voce($passaggio, 'accesso')->id]), ['esito' => 'fatta', 'nota' => 'Resta come revisore']);
        $this->post(route('passaggi-consegne.chiudi', $passaggio))->assertSessionHas('success');
        $this->assertStringContainsString('Verbale di passaggio di consegne', $html());
        $this->assertStringContainsString('Resta come revisore', $html());
        $this->assertStringContainsString('01/03/2027 10:00 da Ada Capo', $html());
    }

    public function test_solo_chi_configura_l_associazione_e_senza_limiti_di_sede(): void
    {
        $passaggio = $this->apri();
        $voce = $this->voce($passaggio, 'accesso');
        $limitato = $this->staff('presidente');
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $limitato->sedi()->sync([$sede->id]);
        $limitato->forceFill(['limitato_sedi' => true])->save();

        foreach ([$this->nuovo, $this->uscente, $limitato->fresh()] as $utente) {
            $this->actingAs($utente);
            $this->get(route('passaggi-consegne.index'))->assertForbidden();
            $this->get(route('passaggi-consegne.create'))->assertForbidden();
            $this->post(route('passaggi-consegne.store'), ['utente_id' => $this->uscente->id, 'data' => '2027-03-10'])->assertForbidden();
            $this->get(route('passaggi-consegne.show', $passaggio))->assertForbidden();
            $this->get(route('passaggi-consegne.pdf', $passaggio))->assertForbidden();
            $this->put(route('passaggi-consegne.voci.update', [$passaggio, $voce->id]), ['esito' => 'fatta'])->assertForbidden();
            $this->delete(route('passaggi-consegne.destroy', $passaggio))->assertForbidden();
        }
        $this->actingAs($this->staff('presidente'))->get(route('passaggi-consegne.show', $passaggio))->assertOk();

        // Un'altra associazione non lo trova, e non può indicare queste persone
        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->syncRoles([Utente::RUOLO_ADMIN_ASSOCIAZIONE]);
        session(['associazione_id' => $altra->id]);
        $this->actingAs($estraneo)->get(route('passaggi-consegne.show', $passaggio->id))->assertNotFound();
        $this->post(route('passaggi-consegne.store'), ['utente_id' => $this->uscente->id, 'data' => '2027-03-10'])->assertSessionHasErrors('utente_id');
        $this->post(route('passaggi-consegne.store'), ['carica_id' => $this->carica->id, 'data' => '2027-03-10'])->assertSessionHasErrors('carica_id');
    }

    public function test_eliminare_non_riporta_indietro_cio_che_e_passato(): void
    {
        $scadenza = $this->scadenza();
        $passaggio = $this->apri();
        $this->post(route('passaggi-consegne.passa', $passaggio), ['voci' => [$this->voce($passaggio, 'scadenza')->id], 'a' => $this->nuovo->id]);
        $this->delete(route('passaggi-consegne.destroy', $passaggio))->assertRedirect(route('passaggi-consegne.index'));

        $this->assertSame(0, VocePassaggioConsegne::query()->count());
        $this->assertSame($this->nuovo->id, $scadenza->fresh()->assegnato_a);

        // Un verbale chiuso non lo elimina chi presiede: serve il permesso di eliminare
        $chiuso = PassaggioConsegne::create(['associazione_id' => $this->associazione->id, 'persona' => 'Ugo Esce', 'data' => '2027-03-10', 'stato' => PassaggioConsegne::CHIUSO]);
        $aperto = PassaggioConsegne::create(['associazione_id' => $this->associazione->id, 'persona' => 'Per sbaglio', 'data' => '2027-03-10']);
        $this->actingAs($this->staff('presidente'));
        $this->get(route('passaggi-consegne.show', $chiuso))->assertOk()->assertDontSee('Elimina passaggio');
        $this->delete(route('passaggi-consegne.destroy', $chiuso))->assertForbidden();
        $this->delete(route('passaggi-consegne.destroy', $aperto))->assertRedirect();
        $this->actingAs($this->admin)->delete(route('passaggi-consegne.destroy', $chiuso))->assertRedirect();
        $this->assertSame(0, PassaggioConsegne::query()->count());
    }

    public function test_schede_doppie_dati_personali_e_conservazione(): void
    {
        $this->scadenza('Telefonare ad Anna Neri');
        $passaggio = $this->apri(['chiavi']);
        $principale = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        app(MergeSociService::class)->merge($principale, $this->carica->socio);
        $this->assertSame($principale->id, $passaggio->fresh()->socio_id);

        $dati = app(DatiPersonali::class)->socio($principale->fresh())['passaggi_di_consegne'];
        $this->assertCount(1, $dati);
        $this->assertSame('Tesoriere', $dati[0]['incarico']);
        $this->assertContains(PassaggioDiConsegne::PROMEMORIA['chiavi'], array_column($dati[0]['voci'], 'cosa'));

        // Un incarico può nominare un'altra persona: esce solo il numero
        $this->assertSame(1, $dati[0]['altri_incarichi']);
        $this->assertStringNotContainsString('Anna Neri', (string) json_encode($dati));

        $conservazione = app(Conservazione::class);
        RegolaConservazione::allTenants()->create(['associazione_id' => $this->associazione->id, 'categoria' => 'passaggi_consegne', 'mesi' => 12]);
        $passaggio->update(['stato' => PassaggioConsegne::CHIUSO, 'chiuso_il' => '2026-02-01']);
        $aperto = PassaggioConsegne::create(['associazione_id' => $this->associazione->id, 'persona' => 'Ancora aperto', 'data' => '2020-01-01']);
        $this->assertSame(1, $conservazione->applica($this->associazione->id, $conservazione->anteprima($this->associazione->id))['passaggi_consegne']);
        $this->assertSame([$aperto->id], PassaggioConsegne::query()->pluck('id')->all());
    }
}
