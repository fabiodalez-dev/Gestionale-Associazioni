<?php

namespace Tests\Feature\Operativita;

use App\Models\Associazione;
use App\Models\CandidatoSeduta;
use App\Models\ComunicazioneProgrammata;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\Sede;
use App\Models\SedutaAmmissione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Settings\RegistroSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Email\EmailTestCase;

/** Attività degli operatori che prima non si registravano, e per quanto tempo si conservano (#215). */
class AttivitaOperatoriTest extends EmailTestCase
{
    /** @param  array<string, mixed>  $extra */
    private function socio(array $extra = []): Socio
    {
        return Socio::factory()->create($extra + ['associazione_id' => $this->associazione->id, 'nome' => 'Mario', 'cognome' => 'Bassi', 'stato' => Socio::STATO_ATTIVO]);
    }

    /** Prossima richiesta di un'altra persona. */
    private function come(Utente $chi): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($chi)->withSession(['associazione_id' => $chi->associazione_id]);
    }

    /** @param  array<string, string>  $filtri */
    private function pagina(Utente $chi, array $filtri = []): TestResponse
    {
        return $this->come($chi)->get(route('registro-modifiche.index', $filtri))->assertOk();
    }

    private function ultima(string $evento): Activity
    {
        return Activity::query()->where('event', $evento)->latest('id')->firstOrFail();
    }

    private function vecchia(int $giorni, ?Socio $socio, ?string $associazioneId): int
    {
        $riga = Activity::query()->forceCreate([
            'log_name' => 'default', 'description' => 'updated', 'event' => 'updated', 'subject_type' => Socio::class, 'subject_id' => $socio?->id ?? fake()->uuid(),
            'associazione_id' => $associazioneId,
        ]);
        DB::table('activity_log')->where('id', $riga->id)->update(['associazione_id' => $associazioneId, 'created_at' => now()->subDays($giorni)]);

        return $riga->id;
    }

    // ---- Associazione di ogni riga ----

    public function test_ogni_riga_nuova_porta_la_sua_associazione(): void
    {
        $socio = $this->socio();
        $di = fn (string $tipo, string $id): ?string => Activity::query()->where('subject_type', $tipo)->where('subject_id', $id)->latest('id')->firstOrFail()->getAttribute('associazione_id');
        $this->assertSame($this->associazione->id, $di(Socio::class, $socio->id));
        $this->associazione->update(['nome' => 'Nome nuovo']);
        $this->assertSame($this->associazione->id, $di(Associazione::class, $this->associazione->id));

        activity()->causedBy($this->admin)->event('scaricato')->log('Senza elemento');
        $this->assertSame($this->associazione->id, $this->ultima('scaricato')->getAttribute('associazione_id'));
        $super = Utente::factory()->superAdmin()->create();
        activity()->causedBy($super)->event('scaricato')->log('Di tutta l\'installazione');
        $this->assertNull($this->ultima('scaricato')->getAttribute('associazione_id'));

        // Con l'associazione se ne va il suo registro; resta la traccia dell'eliminazione
        $altra = Associazione::factory()->create();
        Socio::factory()->create(['associazione_id' => $altra->id]);
        $this->assertGreaterThan(1, Activity::query()->where('associazione_id', $altra->id)->count());
        $altra->delete();
        $this->assertSame(0, Activity::query()->where('associazione_id', $altra->id)->count());
        $this->assertNull(Activity::query()->where('subject_id', $altra->id)->where('event', 'deleted')->sole()->getAttribute('associazione_id'));
        $this->assertGreaterThan(0, Activity::query()->where('associazione_id', $this->associazione->id)->count());
    }

    public function test_eliminando_un_associazione_se_ne_vanno_anche_le_righe_vecchie(): void
    {
        $altra = Associazione::factory()->create(['nome' => 'Circolo di prova']);
        [$suo, $eliminato, $mio] = array_map(fn (string $id) => Socio::factory()->create(['associazione_id' => $id]), [$altra->id, $altra->id, $this->associazione->id]);
        $eliminato->forceDelete();
        // Come prima dell'aggiornamento: nessuna riga dice di chi è
        DB::table('activity_log')->update(['associazione_id' => null]);
        $resta = [$this->vecchia(10, $mio, null), $this->vecchia(10, null, null)];

        $this->come(Utente::factory()->superAdmin()->create())->delete(route('associazioni.destroy', $altra), ['conferma_nome' => 'Circolo di prova'])->assertSessionHasNoErrors();

        $this->assertModelMissing($altra);
        $this->assertSame(0, Activity::query()->whereIn('subject_id', [$suo->id, $eliminato->id])->count());
        $this->assertSame(['deleted'], Activity::query()->where('subject_id', $altra->id)->pluck('event')->all());
        $this->assertSame(2, Activity::query()->whereKey($resta)->count());
    }

    public function test_le_righe_vecchie_si_vedono_ancora_e_quelle_di_un_altra_associazione_no(): void
    {
        $socio = $this->socio();
        Activity::query()->delete();
        $vecchia = $this->vecchia(3, $socio, null);
        // Un elemento passato qui da un'altra associazione: le righe di prima restano di quella
        $altrui = $this->vecchia(2, $socio, Associazione::factory()->create()->id);

        $viste = $this->pagina($this->admin, ['modello' => 'Socio'])->viewData('attivita')->pluck('id');
        $this->assertContains($vecchia, $viste);
        $this->assertNotContains($altrui, $viste);
    }

    // ---- Cariche e sedi ----

    public function test_cambio_di_cariche_e_sedi_con_prima_e_dopo(): void
    {
        [$nord, $sud] = array_map(fn (string $n) => Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $n]), ['Nord', 'Sud']);
        $operatore = $this->creaOperatore();
        $operatore->syncRoles(['segretario']);

        $this->come($this->admin)->put(route('ruoli.update', $operatore), ['ruoli' => ['tesoriere'], 'sedi' => [$nord->id]])->assertSessionHasNoErrors();
        $riga = $this->ultima('cariche_cambiate');
        $this->assertSame([$operatore->id, $this->admin->id, $this->associazione->id], [$riga->subject_id, $riga->causer_id, $riga->getAttribute('associazione_id')]);
        $this->assertSame('tutte le sedi', $riga->attribute_changes['old']['sedi']);
        $this->assertSame('Nord', $riga->attribute_changes['attributes']['sedi']);
        $this->assertNotSame($riga->attribute_changes['old']['cariche'], $riga->attribute_changes['attributes']['cariche']);

        // Solo le sedi: le cariche non compaiono. Salvare senza cambiare niente non scrive niente
        $this->put(route('ruoli.update', $operatore), ['ruoli' => ['tesoriere'], 'sedi' => [$nord->id, $sud->id]])->assertSessionHasNoErrors();
        $this->assertSame(['sedi' => 'Nord, Sud'], $this->ultima('cariche_cambiate')->attribute_changes['attributes']);
        $this->put(route('ruoli.update', $operatore), ['ruoli' => ['tesoriere'], 'sedi' => [$sud->id, $nord->id]])->assertSessionHasNoErrors();
        $this->assertSame(2, Activity::query()->where('event', 'cariche_cambiate')->count());

        $this->delete(route('sedi.destroy', $sud->id))->assertSessionHas('success');
        $riga = $this->ultima('cariche_cambiate');
        $this->assertSame([['sedi' => 'Nord, Sud'], ['sedi' => 'Nord']], [$riga->attribute_changes['old'], $riga->attribute_changes['attributes']]);

        $this->pagina($this->admin, ['azione' => 'cariche_cambiate'])->assertSee('Cambio di cariche o sedi')->assertSee('Nord, Sud');
        $this->assertCount(0, $this->pagina($this->creaAdminPer(Associazione::factory()->create()), ['azione' => 'cariche_cambiate'])->viewData('attivita'));
    }

    public function test_chi_lascia_l_associazione_resta_nel_suo_registro(): void
    {
        $super = Utente::factory()->superAdmin()->create();
        $super->assignRole('super_admin');
        $altra = Associazione::factory()->create();
        $tolto = $this->creaAdminPer($this->associazione);
        $this->actingAs($super)->post(route('associazioni.remove-admin', $this->associazione), ['utente_id' => $tolto->id])->assertSessionHas('success');
        $riga = $this->ultima('cariche_cambiate');
        $this->assertSame([$this->associazione->id, 'nessuna'], [$riga->getAttribute('associazione_id'), $riga->attribute_changes['attributes']['cariche']]);

        $spostato = $this->creaAdminPer($this->associazione);
        $this->put('/amministratori/'.$spostato->id, ['nome' => 'Ivo', 'email' => $spostato->email, 'ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'associazione_id' => $altra->id])->assertSessionHasNoErrors();
        $righe = Activity::query()->where('event', 'cariche_cambiate')->where('subject_id', $spostato->id)->get()->keyBy('associazione_id');
        $this->assertSame('nessuna', $righe[$this->associazione->id]->attribute_changes['attributes']['cariche']);
        $this->assertSame('nessuna', $righe[$altra->id]->attribute_changes['old']['cariche']);
    }

    // ---- Esportazioni ----

    public function test_le_esportazioni_si_registrano_con_righe_e_filtri_ma_senza_dati(): void
    {
        $socio = $this->socio(['email' => 'mario.bassi@example.com']);
        $this->socio(['cognome' => 'Verdi']);
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2026]);
        Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno_validita' => 2026]);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        Activity::query()->delete();

        $attese = [
            [route('soci.export', ['search' => 'Bassi', 'status' => 'Attivo', 'format' => 'csv', 'tessera_stato' => 'all']), Socio::class, 1, ['ricerca', 'stato', 'stato della tessera']],
            [route('soci.export', ['tessera_stato' => 'all']), Socio::class, 2, ['stato della tessera']],
            [route('libro-soci.pdf'), Socio::class, 2, null],
            [route('libro-soci.excel'), Socio::class, 2, null],
            [route('export-import.export', ['anno' => 2026]), Socio::class, 2, null],
            [route('quote.export', ['year' => '2026', 'socio' => $socio->id]), Quota::class, 1, ['anno', 'un solo socio']],
            [route('tessere.export', ['anno' => 2026, 'search' => 'Bassi']), Tessera::class, 1, ['ricerca']],
            [route('eventi.partecipanti.export', $evento), Evento::class, 0, null],
        ];
        $this->come($this->admin);
        foreach ($attese as $i => [$url, $tipo, $righe, $filtri]) {
            $this->get($url)->assertOk();
            $this->assertSame($i + 1, Activity::query()->where('event', 'esportato')->count(), $url);
            $riga = $this->ultima('esportato');
            $this->assertSame([$tipo, $this->admin->id, $this->associazione->id, $righe, $filtri], [
                $riga->subject_type, $riga->causer_id, $riga->getAttribute('associazione_id'), $riga->properties['righe'], $riga->properties['filtri'] ?? null,
            ], $url);
        }
        $this->post(route('soci.azioni-blocco.export'), ['soci_ids' => [$socio->id]])->assertOk();
        $this->assertSame(1, $this->ultima('esportato')->properties['righe']);

        $scritto = Activity::query()->where('event', 'esportato')->get()->toJson();
        foreach (['Bassi', 'Verdi', 'example.com', $quota->id] as $dato) {
            $this->assertStringNotContainsString($dato, $scritto);
        }
        $this->pagina($this->admin, ['azione' => 'esportato'])->assertSee('Elenco dei soci (CSV) (1 riga). Filtri: ricerca, stato, stato della tessera')->assertSee('Soci selezionati (Excel)');
        $this->assertCount(0, $this->pagina($this->creaAdminPer(Associazione::factory()->create()), ['azione' => 'esportato'])->viewData('attivita'));
    }

    public function test_un_esportazione_negata_non_si_registra_e_chi_e_limitato_a_una_sede_non_vede_le_altre(): void
    {
        $this->come($this->creaAdminPer(Associazione::factory()->create()))->get(route('quote.export', ['socio' => $this->socio()->id]))->assertNotFound();
        $this->assertSame(0, Activity::query()->where('event', 'esportato')->count());

        $this->come($this->admin)->get(route('soci.export', ['format' => 'csv']))->assertOk();
        $limitato = $this->creaOperatore();
        $limitato->syncRoles(['presidente']);
        $this->assertCount(1, $this->pagina($limitato, ['azione' => 'esportato'])->viewData('attivita'));
        $limitato->assegnaSedi([Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord'])->id]);
        $this->assertCount(0, $this->pagina($limitato, ['azione' => 'esportato'])->viewData('attivita'));
    }

    // ---- Comunicazioni ----

    public function test_un_invio_a_tutti_e_una_riga_con_oggetto_e_destinatari(): void
    {
        $this->configuraSmtp();
        $this->socio(['email' => 'uno@example.com']);
        $this->socio(['email' => 'due@example.com']);
        $dati = ['subject' => 'Festa di primavera', 'corpo_html' => '<p>Testo del messaggio</p>', 'recipient_type' => 'all'];

        $this->come($this->admin)->post(route('comunicazioni.store'), $dati)->assertSessionHas('success');
        $riga = Activity::query()->where('event', 'inviato')->sole();
        $this->assertSame(['oggetto' => 'Festa di primavera', 'destinatari' => 2], $riga->attribute_changes['attributes']);
        $this->assertSame([$this->admin->id, $this->associazione->id], [$riga->causer_id, $riga->getAttribute('associazione_id')]);
        $this->assertStringNotContainsString('Testo del messaggio', $riga->toJson());
        $this->assertStringNotContainsString('example.com', $riga->toJson());
        $this->pagina($this->admin, ['azione' => 'inviato'])->assertSee('Comunicazione ai soci')->assertSee('Festa di primavera');

        // Chi vede le email ma non la newsletter lo trova lo stesso; chi non vede le email no
        $presidente = $this->creaOperatore();
        $presidente->syncRoles(['presidente']);
        $quanti = fn (): int => $this->pagina($presidente->fresh(), ['azione' => 'inviato'])->viewData('attivita')->count();
        $presidente->roles->first()->revokePermissionTo('comunicazione.view');
        $this->assertSame(1, $quanti());
        $presidente->roles->first()->givePermissionTo('comunicazione.view')->revokePermissionTo('email.view');
        $this->assertSame(0, $quanti());

        // Nessun destinatario: non è partito niente
        Socio::query()->update(['email_opt_out' => true]);
        $this->come($this->admin)->post(route('comunicazioni.store'), $dati)->assertSessionHas('warning');
        $this->assertSame(1, Activity::query()->where('event', 'inviato')->count());
    }

    public function test_un_invio_programmato_e_di_chi_l_ha_programmato(): void
    {
        $this->travelTo('2027-03-01 08:00:00');
        $this->configuraSmtp();
        $this->socio(['email' => 'uno@example.com']);
        $this->come($this->admin)->post(route('comunicazioni.store'), ['subject' => 'Assemblea', 'corpo_html' => '<p>Testo</p>', 'recipient_type' => 'all', 'invia_dal' => '2027-03-10T09:00'])->assertSessionHasNoErrors();
        $this->assertSame(0, Activity::query()->where('event', 'inviato')->count());

        $this->app['auth']->forgetGuards();
        $this->app['session']->flush();
        $this->travelTo('2027-03-10 08:00:00');
        $this->artisan('comunicazioni:invia-programmate')->assertSuccessful();
        $riga = Activity::query()->where('event', 'inviato')->sole();
        $this->assertSame([ComunicazioneProgrammata::query()->withoutGlobalScopes()->sole()->id, $this->admin->id, $this->associazione->id], [$riga->subject_id, $riga->causer_id, $riga->getAttribute('associazione_id')]);
    }

    // ---- Domande di iscrizione ----

    public function test_domanda_approvata_e_rifiutata_con_delibera_e_motivo_letto_dalla_domanda(): void
    {
        Notification::fake();
        $domanda = fn (string $cognome): RichiestaIscrizione => RichiestaIscrizione::factory()
            ->conSocio($this->socio(['nome' => 'Ada', 'cognome' => $cognome, 'stato' => Socio::STATO_IN_ATTESA]))
            ->create(['associazione_id' => $this->associazione->id, 'dati_form' => ['nome' => 'Ada', 'cognome' => $cognome]]);
        $servizio = app(ApprovazioneIscrizioneService::class);
        $this->come($this->admin);
        $servizio->approva($domanda('Accolta'), $this->admin, false, '7/2026', '2026-03-18');
        $respinta = $servizio->rifiuta($domanda('Respinta'), $this->admin, 'Manca un requisito');
        $seduta = SedutaAmmissione::query()->forceCreate(['associazione_id' => $this->associazione->id, 'delibera_numero' => '9/2026', 'delibera_data' => '2026-04-02',
            'riunione_id' => Riunione::factory()->create(['associazione_id' => $this->associazione->id])->id]);
        CandidatoSeduta::query()->forceCreate(['associazione_id' => $this->associazione->id, 'seduta_id' => $seduta->id, 'richiesta_id' => $respinta->id, 'esito' => CandidatoSeduta::RESPINTO]);

        $this->assertStringNotContainsString('Manca un requisito', DB::table('activity_log')->get()->toJson());
        $this->pagina($this->admin, ['modello' => 'Domanda di iscrizione'])
            ->assertSee('Approvazione')->assertSee('Ada Accolta')->assertSee('Delibera 7/2026 del 18/03/2026')
            ->assertSee('Rifiuto')->assertSee('Ada Respinta')->assertSee('Delibera 9/2026 del 02/04/2026. Motivo: Manca un requisito');

        // Tolti dalla domanda, nome e motivo non si leggono più neanche qui
        $respinta->forceFill(['dati_form' => [], 'motivo_rifiuto' => null])->save();
        $this->pagina($this->admin, ['modello' => 'Domanda di iscrizione'])->assertSee('Rifiuto')->assertDontSee('Ada Respinta')->assertDontSee('Manca un requisito');

        $presidente = $this->creaOperatore();
        $presidente->syncRoles(['presidente']);
        $presidente->roles->first()->revokePermissionTo('iscrizioni.view');
        // Il nome resta nella riga del socio, che può leggere: le domande no
        $pagina = $this->pagina($presidente->fresh())->assertDontSee('Delibera 7/2026');
        $this->assertNotContains('Domanda di iscrizione', array_column($pagina->viewData('righe'), 'tipo'));
        $this->assertNotContains('Domanda di iscrizione', array_merge(...array_values($pagina->viewData('aree'))));
    }

    // ---- Prenotazioni ----

    public function test_prenotazione_creata_e_modificata_si_filtra_senza_codici_ne_note(): void
    {
        Notification::fake();
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Cena sociale']);
        $prenotazione = Prenotazione::factory()->create(['evento_id' => $evento->id, 'posti' => 3]);
        $this->come($this->admin);
        app(PrenotazioneService::class)->annulla($prenotazione, $this->admin, 'Influenza');

        $righe = Activity::query()->where('subject_type', Prenotazione::class)->orderBy('id')->get();
        $this->assertSame(['created', 'updated'], $righe->pluck('event')->all());
        $this->assertSame([$this->admin->id, Prenotazione::STATO_ANNULLATA], [$righe[1]->causer_id, $righe[1]->attribute_changes['attributes']['stato']]);
        foreach (['Influenza', $prenotazione->codice, $prenotazione->qr_token, $prenotazione->account_id] as $dato) {
            $this->assertStringNotContainsString((string) $dato, $righe->toJson());
        }
        $pagina = $this->pagina($this->admin, ['modello' => 'Prenotazione'])->assertSee('Cena sociale');
        $this->assertCount(2, $pagina->viewData('attivita'));
        // Una modifica che non riguarda la prenotazione in sé non si scrive
        $prenotazione->fresh()->forceFill(['note' => 'Tavolo vicino alla porta'])->save();
        $this->assertSame(2, Activity::query()->where('subject_type', Prenotazione::class)->count());
    }

    // ---- Durata ----

    public function test_la_durata_si_cambia_entro_i_limiti_e_solo_da_chi_gestisce_le_impostazioni(): void
    {
        $giorni = fn (): int => $this->associazione->fresh()->impostazioni(RegistroSettings::class)->giorni;
        $this->assertSame(365, $giorni());
        $this->pagina($this->admin)->assertSee('Per quanto tempo si conservano le attività');
        foreach (['89', '3651', '', 'cento'] as $valore) {
            $this->put(route('registro-modifiche.conservazione'), ['giorni' => $valore])->assertSessionHasErrors('giorni');
        }
        $presidente = $this->creaOperatore();
        $presidente->syncRoles(['presidente']);
        $this->pagina($presidente)->assertDontSee('Per quanto tempo si conservano le attività');
        $this->put(route('registro-modifiche.conservazione'), ['giorni' => '1000'])->assertForbidden();
        $this->assertSame(365, $giorni());

        $this->come($this->admin)->put(route('registro-modifiche.conservazione'), ['giorni' => '3650'])->assertSessionHas('success');
        $this->assertSame(3650, $giorni());
        $riga = Activity::query()->where('description', 'Cambiata la durata del registro modifiche')->sole();
        $this->assertSame([['giorni_registro' => 365], ['giorni_registro' => 3650], $this->admin->id], [$riga->attribute_changes['old'], $riga->attribute_changes['attributes'], $riga->causer_id]);
        $this->pagina($this->admin)->assertSee('Cambiata la durata del registro modifiche');
        $this->assertSame(365, Associazione::factory()->create()->impostazioni(RegistroSettings::class)->giorni);
    }

    public function test_prima_di_ridurla_dice_quante_attivita_si_cancellano(): void
    {
        $socio = $this->socio();
        $altro = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->vecchia(200, $socio, null);
        $this->vecchia(200, $socio, $this->associazione->id);
        $this->vecchia(150, $socio, $this->associazione->id);
        $this->vecchia(200, $altro, null);
        $this->vecchia(200, $altro, $altro->associazione_id);

        $this->come($this->admin)->followingRedirects()->put(route('registro-modifiche.conservazione'), ['giorni' => '180'])
            ->assertOk()->assertSee('Con 180 giorni invece di 365 si cancellano 2 attività')->assertSee('Riduci e cancella');
        $this->assertSame(365, $this->associazione->fresh()->impostazioni(RegistroSettings::class)->giorni);
        // La conferma vale per quei giorni, non per altri
        $this->followingRedirects()->put(route('registro-modifiche.conservazione'), ['giorni' => '100', 'conferma' => '180'])->assertSee('si cancellano 3 attività');
        $this->put(route('registro-modifiche.conservazione'), ['giorni' => '180', 'conferma' => '180'])->assertSessionHas('success');
        $this->assertSame(180, $this->associazione->fresh()->impostazioni(RegistroSettings::class)->giorni);
        // Se non si perde niente non si chiede
        $this->put(route('registro-modifiche.conservazione'), ['giorni' => '300'])->assertSessionHas('success');
        $this->put(route('registro-modifiche.conservazione'), ['giorni' => '250'])->assertSessionHas('success');
    }

    public function test_la_pulizia_rispetta_la_durata_di_ogni_associazione(): void
    {
        $lunga = Associazione::factory()->create();
        $lunga->impostazioni(RegistroSettings::class)->aggiorna(['giorni' => 1000]);
        $breve = Associazione::factory()->create();
        $breve->impostazioni(RegistroSettings::class)->aggiorna(['giorni' => 100]);
        $soci = array_map(fn (string $id) => Socio::factory()->create(['associazione_id' => $id]), [$this->associazione->id, $lunga->id, $breve->id]);
        Activity::query()->delete();
        [$comune, $dellaLunga, $dellaBreve] = $soci;

        $restano = [
            $this->vecchia(364, $comune, $this->associazione->id), $this->vecchia(364, $comune, null),
            $this->vecchia(999, $dellaLunga, $lunga->id), $this->vecchia(999, $dellaLunga, null),
            $this->vecchia(99, $dellaBreve, $breve->id), $this->vecchia(99, $dellaBreve, null),
            $this->vecchia(364, null, null),
        ];
        $spariscono = [
            $this->vecchia(366, $comune, $this->associazione->id), $this->vecchia(366, $comune, null),
            $this->vecchia(1001, $dellaLunga, $lunga->id), $this->vecchia(1001, $dellaLunga, null),
            $this->vecchia(101, $dellaBreve, $breve->id), $this->vecchia(101, $dellaBreve, null),
            // Di nessuno
            $this->vecchia(366, null, null),
        ];
        $this->artisan('activitylog:clean --force')->assertSuccessful();

        $this->assertEqualsCanonicalizing($restano, Activity::query()->pluck('id')->all());
        $this->assertCount(7, $spariscono);
    }
}
