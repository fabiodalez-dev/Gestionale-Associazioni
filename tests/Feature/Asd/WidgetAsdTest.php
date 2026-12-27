<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\PanoramicaAsd;
use App\Services\Dashboard\PanoramicaDashboard;
use App\Settings\CorsiSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 6 — riquadri "Lezioni di oggi" e "Carnet in esaurimento"
 * della dashboard (PanoramicaAsd), incassato per categoria di quota; solo
 * con la modalità attiva, in vista tenant e per chi vede i corsi.
 */
class WidgetAsdTest extends TestCase
{
    use DatiIstruttori;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->travelTo('2026-11-10 09:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);
    }

    private function socio(string $cognome): Socio
    {
        return Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Rita',
            'cognome' => $cognome,
            'codice_fiscale' => null,
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function carnet(Socio $socio, int $residui, ?string $scadenza = null, array $attributi = []): Carnet
    {
        return Carnet::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'nome' => 'Carnet 10 ingressi',
            'ingressi_totali' => 10,
            'ingressi_residui' => $residui,
            'data_acquisto' => '2026-09-01',
            'data_scadenza' => $scadenza,
            'stato' => Carnet::STATO_ATTIVO,
        ]);
    }

    /**
     * Lezione di oggi alle 18 con due iscritti attivi (più un ritirato) e un presente.
     */
    private function lezioneConPresenze(): Evento
    {
        $corso = $this->nuovoCorso($this->associazione, ['nome' => 'Nuoto avanzato']);
        $lezione = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'));
        $this->lezione($corso, Carbon::parse('2026-11-11 18:00'));
        $this->lezione($this->nuovoCorso($this->associazione, ['nome' => 'Judo']), Carbon::parse('2026-11-09 18:00'));
        Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Cena sociale', 'data_evento' => '2026-11-10 20:00']);

        foreach ([IscrizioneCorso::STATO_ATTIVA, IscrizioneCorso::STATO_ATTIVA, IscrizioneCorso::STATO_RITIRATA] as $i => $stato) {
            $socio = $this->socio('Iscritto'.$i);
            IscrizioneCorso::query()->withoutGlobalScopes()->create([
                'associazione_id' => $this->associazione->id,
                'corso_id' => $corso->id,
                'socio_id' => $socio->id,
                'stato' => $stato,
                'data_iscrizione' => '2026-09-01',
            ]);
            if ($i === 0) {
                EventoPartecipante::query()->withoutGlobalScopes()->create([
                    'associazione_id' => $this->associazione->id,
                    'evento_id' => $lezione->id,
                    'socio_id' => $socio->id,
                    'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
                ]);
            }
        }

        return $lezione;
    }

    private function dashboard(Utente $utente): string
    {
        return $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id ?? $this->associazione->id])
            ->get('/dashboard')->assertOk()->getContent();
    }

    /**
     * Revisione CodeRabbit di #92: lezione aperta alle prenotazioni, un
     * biglietto da due posti entrati conta due presenti, come nel kiosk.
     */
    public function test_le_presenze_contano_anche_i_posti_entrati_con_le_prenotazioni(): void
    {
        $lezione = $this->lezioneConPresenze();
        Prenotazione::factory()->create([
            'evento_id' => $lezione->id, 'posti' => 2, 'posti_entrati' => 2, 'checkin_at' => now(),
        ]);

        $html = $this->dashboard($this->admin);
        $widget = substr($html, (int) strpos($html, 'data-widget="lezioni-oggi"'));
        $this->assertStringContainsString('3 presenti su 2 iscritti', $widget);
    }

    public function test_lezioni_di_oggi_con_iscritti_presenti_e_kiosk(): void
    {
        $lezione = $this->lezioneConPresenze();

        $html = $this->dashboard($this->admin);

        $this->assertStringContainsString('data-widget="lezioni-oggi"', $html);
        $widget = substr($html, (int) strpos($html, 'data-widget="lezioni-oggi"'));
        $widget = substr($widget, 0, (int) strpos($widget, 'data-widget="carnet-esaurimento"'));
        $this->assertStringContainsString('data-lezione="'.$lezione->id.'"', $widget);
        $this->assertStringContainsString('18:00', $widget);
        $this->assertStringContainsString('Nuoto avanzato', $widget);
        $this->assertStringContainsString('1 presenti su 2 iscritti', $widget);
        $this->assertStringContainsString(route('checkin-kiosk.show', $lezione), $widget);
        $this->assertStringNotContainsString('Judo', $widget);
        $this->assertStringNotContainsString('Cena sociale', $widget);
        $this->assertSame(1, substr_count($widget, 'data-lezione='));
    }

    public function test_le_lezioni_di_oggi_mostrano_chi_le_tiene(): void
    {
        $ivo = $this->nuovoIstruttore($this->associazione);
        $lia = $this->nuovoIstruttore($this->associazione, ['nome' => 'Lia', 'cognome' => 'Bracciata']);
        $corso = $this->nuovoCorso($this->associazione, ['nome' => 'Nuoto avanzato']);
        $this->assegna($ivo, $corso);
        $this->assegna($lia, $corso);
        $di = fn (Evento $lezione): string => preg_match('/data-lezione="'.$lezione->id.'".*?<\/li>/s', $this->dashboard($this->admin), $m) ? $m[0] : '';

        // Senza un istruttore suo: tutti quelli del corso, in ordine
        $lezione = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'));
        $this->assertStringContainsString('Istruttori: </span>Allenatori Ivo, Bracciata Lia', $di($lezione));

        // Con il suo: solo lui
        $sua = $this->lezione($corso, Carbon::parse('2026-11-10 20:00'), istruttore: $lia);
        $this->assertStringContainsString('Istruttore: </span>Bracciata Lia', $di($sua));
        $this->assertStringNotContainsString('Allenatori', $di($sua));

        // Il suo è stato eliminato: nessun nome, non quelli degli altri
        $lia->delete();
        $this->assertStringNotContainsString('data-istruttori', $di($sua));
        $this->assertStringContainsString('Istruttore: </span>Allenatori Ivo', $di($lezione));

        // Un corso senza istruttori resta com'era
        $senza = $this->lezione($this->nuovoCorso($this->associazione, ['nome' => 'Judo']), Carbon::parse('2026-11-10 21:00'));
        $this->assertStringContainsString('Judo', $di($senza));
        $this->assertStringNotContainsString('data-istruttori', $di($senza));
    }

    public function test_senza_modalita_sportiva_nel_riquadro_si_legge_docente(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true]);
        $corso = $this->nuovoCorso($this->associazione, ['nome' => 'Ceramica']);
        $this->assegna($this->nuovoIstruttore($this->associazione), $corso);
        $this->lezione($corso, Carbon::parse('2026-11-10 18:00'));

        $this->assertStringContainsString('Docente: </span>Allenatori Ivo', $this->dashboard($this->admin));
    }

    public function test_il_kiosk_solo_per_chi_puo_fare_il_check_in(): void
    {
        $lezione = $this->lezioneConPresenze();
        Role::findOrCreate('solo_corsi', 'web')->syncPermissions(['corsi.view']);
        $utente = $this->utenteCon('solo_corsi', $this->associazione);

        $html = $this->dashboard($utente);

        $this->assertStringContainsString('data-lezione="'.$lezione->id.'"', $html);
        $this->assertStringNotContainsString(route('checkin-kiosk.show', $lezione), $html);
    }

    public function test_carnet_in_esaurimento_per_soglia_e_scadenza(): void
    {
        $this->associazione->asd()->aggiorna(['carnet_soglia_avviso' => 2]);
        $pochi = $this->carnet($this->socio('Xpochi'), 2);
        $scade = $this->carnet($this->socio('Xscade'), 8, '2026-11-24');
        $this->carnet($this->socio('Xlontano'), 8, '2026-11-25');
        $this->carnet($this->socio('Xpieno'), 3);
        $this->carnet($this->socio('Xesaurito'), 0, null, ['stato' => Carnet::STATO_ESAURITO]);
        $this->carnet($this->socio('Xscaduto'), 1, '2026-11-09');
        $this->carnet($this->socio('Xannullato'), 1, null, ['stato' => Carnet::STATO_ANNULLATO]);

        $html = $this->dashboard($this->admin);
        $widget = substr($html, (int) strpos($html, 'data-widget="carnet-esaurimento"'));
        $widget = substr($widget, 0, (int) strpos($widget, '</ul>'));

        $this->assertStringContainsString('data-carnet="'.$pochi->id.'"', $widget);
        $this->assertStringContainsString('data-carnet="'.$scade->id.'"', $widget);
        $this->assertStringContainsString('scade il 24/11', $widget);
        foreach (['Xlontano', 'Xpieno', 'Xesaurito', 'Xscaduto', 'Xannullato'] as $escluso) {
            $this->assertStringNotContainsString($escluso, $widget, $escluso);
        }
        $this->assertLessThan(strpos($widget, 'Xscade'), strpos($widget, 'Xpochi'), 'Prima i carnet con meno ingressi');

        $this->associazione->asd()->aggiorna(['carnet_soglia_avviso' => 3]);
        $this->assertStringContainsString('Xpieno', $this->dashboard($this->admin));
    }

    public function test_soglia_dei_carnet_nelle_impostazioni(): void
    {
        $this->assertSame(2, $this->associazione->asd()->carnet_soglia_avviso);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()->assertSee('name="carnet_soglia_avviso"', false);

        $base = ['attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 6];
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base + ['carnet_soglia_avviso' => 4])->assertSessionHasNoErrors();
        $this->assertSame(4, $this->associazione->fresh()->asd()->carnet_soglia_avviso);

        // Form senza il campo: resta quella salvata
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base)->assertSessionHasNoErrors();
        $this->assertSame(4, $this->associazione->fresh()->asd()->carnet_soglia_avviso);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base + ['carnet_soglia_avviso' => 101])->assertSessionHasErrors('carnet_soglia_avviso');
    }

    public function test_riquadri_assenti_senza_permesso_con_modalita_spenta_e_in_vista_globale(): void
    {
        $this->lezioneConPresenze();
        $this->carnet($this->socio('Xpochi'), 1);

        // Il volontario fa il check-in agli eventi ma non vede i corsi
        $volontario = $this->utenteCon('volontario', $this->associazione);
        $html = $this->dashboard($volontario);
        $this->assertStringNotContainsString('data-widget="lezioni-oggi"', $html);
        $this->assertStringNotContainsString('data-widget="carnet-esaurimento"', $html);

        $superAdmin = Utente::factory()->superAdmin()->create();
        $this->flushSession();
        $html = $this->actingAs($superAdmin)->get('/dashboard')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-widget="lezioni-oggi"', $html);
        $this->actingAs($superAdmin);
        $this->assertNull(app(PanoramicaDashboard::class)->calcola($superAdmin)['asd']);

        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $html = $this->dashboard($this->admin);
        $this->assertStringNotContainsString('data-widget="lezioni-oggi"', $html);
        $this->assertStringNotContainsString('data-widget="carnet-esaurimento"', $html);
        $this->assertStringNotContainsString('data-incassato-categorie', $html);
    }

    public function test_i_permessi_separano_certificati_e_corsi(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $tutti = app(PanoramicaAsd::class)->calcola(fn (string $permesso) => true);
        $this->assertNotNull($tutti);
        $this->assertNotNull($tutti['certificati']);
        $this->assertNotNull($tutti['lezioni']);
        $this->assertNotNull($tutti['carnet']);

        $soloCorsi = app(PanoramicaAsd::class)->calcola(fn (string $permesso) => $permesso === 'corsi.view');
        $this->assertNull($soloCorsi['certificati'] ?? null);
        $this->assertNotNull($soloCorsi['lezioni'] ?? null);

        $soloSoci = app(PanoramicaAsd::class)->calcola(fn (string $permesso) => in_array($permesso, ['soci.view', 'documenti.view'], true));
        $this->assertNotNull($soloSoci['certificati'] ?? null);
        $this->assertNull($soloSoci['lezioni'] ?? null);
        $this->assertNull($soloSoci['carnet'] ?? null);
    }

    public function test_incassato_per_categoria_in_dashboard(): void
    {
        $socio = $this->socio('Xpagante');
        foreach ([[Quota::CATEGORIA_ASSOCIATIVA, 30], [Quota::CATEGORIA_CORSO, 120], [Quota::CATEGORIA_CORSO, 80]] as [$categoria, $importo]) {
            Quota::factory()->create([
                'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2026,
                'importo' => $importo, 'categoria' => $categoria, 'data_pagamento' => '2026-10-01',
            ]);
        }

        $html = $this->dashboard($this->admin);
        $this->assertStringContainsString('data-incassato-categorie', $html);
        $this->assertMatchesRegularExpression('/Quota associativa € 30,00<\/span>\s*·\s*<span class="text-nowrap">Corso € 200,00/u', $html);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->assertSame([Quota::CATEGORIA_ASSOCIATIVA => 30.0, Quota::CATEGORIA_CORSO => 200.0], app(PanoramicaAsd::class)->incassatoPerCategoria(2026));
    }

    public function test_le_lezioni_di_oggi_sono_quelle_del_giorno_di_roma(): void
    {
        // 23:30 UTC del 10 novembre = 00:30 del 11 a Roma
        $this->travelTo('2026-11-10 23:30:00');
        $corso = $this->nuovoCorso($this->associazione, ['nome' => 'Nuoto']);
        $ieri = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'));
        $oggi = $this->lezione($corso, Carbon::parse('2026-11-11 08:00'));

        $html = $this->dashboard($this->admin);

        $this->assertStringContainsString('data-lezione="'.$oggi->id.'"', $html);
        $this->assertStringNotContainsString('data-lezione="'.$ieri->id.'"', $html);
    }

    public function test_lezioni_archiviate_e_annullate_restano_fuori(): void
    {
        $corso = $this->nuovoCorso($this->associazione, ['nome' => 'Nuoto']);
        $valida = $this->lezione($corso, Carbon::parse('2026-11-10 17:00'));
        $archiviata = $this->lezione($corso, Carbon::parse('2026-11-10 18:00'), 90, null, Evento::STATO_ARCHIVIATO);
        $annullata = $this->lezione($corso, Carbon::parse('2026-11-10 19:00'));
        $annullata->delete();
        $corsoArchiviato = $this->nuovoCorso($this->associazione, ['nome' => 'Vecchio corso', 'stato' => Corso::STATO_ARCHIVIATO]);
        $diCorsoArchiviato = $this->lezione($corsoArchiviato, Carbon::parse('2026-11-10 20:00'));

        $html = $this->dashboard($this->admin);

        $this->assertStringContainsString('data-lezione="'.$valida->id.'"', $html);
        foreach ([$archiviata, $annullata, $diCorsoArchiviato] as $esclusa) {
            $this->assertStringNotContainsString('data-lezione="'.$esclusa->id.'"', $html);
        }
    }

    public function test_al_massimo_otto_lezioni_con_il_link_al_calendario(): void
    {
        $corso = $this->nuovoCorso($this->associazione, ['nome' => 'Nuoto']);
        foreach (range(8, 17) as $ora) {
            $this->lezione($corso, Carbon::parse("2026-11-10 {$ora}:00"), 30);
        }

        $html = $this->dashboard($this->admin);
        $widget = substr($html, (int) strpos($html, 'data-widget="lezioni-oggi"'));
        $widget = substr($widget, 0, (int) strpos($widget, 'data-widget="carnet-esaurimento"'));

        $this->assertSame(PanoramicaAsd::RIGHE_LEZIONI, substr_count($widget, 'data-lezione='));
        $this->assertStringContainsString('data-lezioni-altre="2"', $widget);
        $this->assertStringContainsString('Altre 2 lezioni oggi', $widget);
        $this->assertStringContainsString(e(route('calendario-eventi.index', ['mese' => '2026-11'])), $widget);
        $this->assertStringNotContainsString('16:00', $widget);

        // Fino a otto: nessun conteggio
        Evento::query()->whereNotNull('corso_id')->orderByDesc('data_evento')->limit(2)->get()->each->delete();
        $this->assertStringNotContainsString('data-lezioni-altre', $this->dashboard($this->admin));
    }

    public function test_chi_ha_gia_rinnovato_il_carnet_non_compare(): void
    {
        $corso = $this->nuovoCorso($this->associazione, ['nome' => 'Nuoto']);
        $altroCorso = $this->nuovoCorso($this->associazione, ['nome' => 'Judo']);

        $rinnovato = $this->socio('Xrinnovato');
        $vecchio = $this->carnet($rinnovato, 1);
        $this->carnet($rinnovato, 10, null, ['data_acquisto' => '2026-11-05']);

        // Il nuovo carnet è a sua volta quasi finito: non è un rinnovo
        $quasiFinito = $this->socio('Xquasifinito');
        $primo = $this->carnet($quasiFinito, 1);
        $this->carnet($quasiFinito, 2);

        // Il nuovo carnet scade nella finestra: non è un rinnovo
        $inScadenza = $this->socio('Xinscadenza');
        $daRinnovare = $this->carnet($inScadenza, 1);
        $this->carnet($inScadenza, 10, '2026-11-20');

        // Carnet per un altro corso: non è un rinnovo
        $altro = $this->socio('Xaltrocorso');
        $diNuoto = $this->carnet($altro, 1, null, ['corso_id' => $corso->id]);
        $this->carnet($altro, 10, null, ['corso_id' => $altroCorso->id]);

        // Il nuovo carnet è annullato: non è un rinnovo
        $annullato = $this->socio('Xannullato');
        $conAnnullato = $this->carnet($annullato, 1);
        $this->carnet($annullato, 10, null, ['stato' => Carnet::STATO_ANNULLATO]);

        $html = $this->dashboard($this->admin);
        $widget = substr($html, (int) strpos($html, 'data-widget="carnet-esaurimento"'));
        $widget = substr($widget, 0, (int) strpos($widget, '</ul>'));

        $this->assertStringNotContainsString('data-carnet="'.$vecchio->id.'"', $widget);
        foreach ([$primo, $daRinnovare, $diNuoto, $conAnnullato] as $atteso) {
            $this->assertStringContainsString('data-carnet="'.$atteso->id.'"', $widget);
        }
    }

    public function test_giorni_alla_scadenza_dei_carnet_configurabili(): void
    {
        $this->assertSame(14, $this->associazione->asd()->carnet_giorni_scadenza);
        $vicino = $this->carnet($this->socio('Xvicino'), 8, '2026-11-24');
        $lontano = $this->carnet($this->socio('Xlontano'), 8, '2026-12-05');

        $base = ['attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 6];
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()->assertSee('name="carnet_giorni_scadenza"', false);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base + ['carnet_giorni_scadenza' => 30])->assertSessionHasNoErrors();
        $this->assertSame(30, $this->associazione->fresh()->asd()->carnet_giorni_scadenza);
        $html = $this->dashboard($this->admin);
        $this->assertStringContainsString('data-carnet="'.$lontano->id.'"', $html);
        $this->assertStringContainsString('scadenza entro 30 giorni', $html);

        // 0 = la scadenza non conta
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base + ['carnet_giorni_scadenza' => 0])->assertSessionHasNoErrors();
        $html = $this->dashboard($this->admin);
        $this->assertStringNotContainsString('data-carnet="'.$vicino->id.'"', $html);
        $this->assertStringNotContainsString('scadenza entro', $html);

        // Form senza il campo: resta quello salvato; fuori intervallo: errore
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base)->assertSessionHasNoErrors();
        $this->assertSame(0, $this->associazione->fresh()->asd()->carnet_giorni_scadenza);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), $base + ['carnet_giorni_scadenza' => 366])->assertSessionHasErrors('carnet_giorni_scadenza');
    }
}
