<?php

namespace Tests\Feature\Eventi;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\PassaggioAuto;
use App\Models\PostoAuto;
use App\Models\Prenotazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\EventiVita\PassaggiAuto;
use App\Services\Prenotazioni\FoglioAccompagnatore;
use App\Services\Prenotazioni\PosizionePartecipanti;
use App\Settings\TesseramentoSettings;
use App\Settings\VitaSocialeSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Foglio accompagnatore: chi è socio con la tessera valida, chi va assicurato, e le auto (#382). */
class PosizionePartecipantiTest extends TestCase
{
    use RefreshDatabase;

    private const CF = 'RSSMRA80A01H501U';

    private Associazione $associazione;

    private Evento $evento;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-05-03 09:00:00');
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Rifugio', 'stato_pubblicazione' => Evento::STATO_PUBBLICATO, 'data_evento' => '2027-05-10 08:00:00', 'data_fine' => '2027-05-12 18:00:00']);
        $this->entra('admin_associazione');
    }

    private function entra(string $ruolo): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([$ruolo]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id]);

        return $utente;
    }

    /**
     * @param  array<string, mixed>  $dati
     * @param  array<string, mixed>|null  $tessera
     */
    private function socio(array $dati = [], ?array $tessera = []): Socio
    {
        $socio = Socio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => 'Mario', 'cognome' => 'Rossi', 'codice_fiscale' => self::CF, 'data_nascita' => '1980-01-01', 'stato' => Socio::STATO_ATTIVO]);
        if ($tessera !== null) {
            Tessera::factory()->create($tessera + ['socio_id' => $socio->id, 'associazione_id' => $socio->associazione_id, 'anno_validita' => 2027, 'data_scadenza' => '2027-12-31']);
        }

        return $socio;
    }

    private function tessera(Socio $socio, int $anno, string $scadenza): Tessera
    {
        return Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $socio->associazione_id, 'anno_validita' => $anno, 'data_scadenza' => $scadenza]);
    }

    /**
     * @param  list<array<string, mixed>>  $nomi
     * @param  array<string, mixed>  $dati
     */
    private function prenota(array $nomi, array $dati = [], ?Socio $titolare = null): Prenotazione
    {
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Carlo', 'cognome' => 'Prenota', 'socio_id' => $titolare?->id]);
        $prenotazione = Prenotazione::factory()->create($dati + ['evento_id' => $this->evento->id, 'associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'posti' => max(1, count($nomi))]);
        foreach ($nomi as $i => $n) {
            $prenotazione->partecipanti()->create($n + ['associazione_id' => $this->associazione->id, 'posto' => $i + 1, 'nome' => 'Mario', 'cognome' => 'Rossi']);
        }

        return $prenotazione;
    }

    private function iscrivi(Socio $socio): void
    {
        EventoPartecipante::create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'socio_id' => $socio->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO]);
    }

    /** @return list<string|null> */
    private function posizioni(): array
    {
        return array_column(app(FoglioAccompagnatore::class)->per($this->evento, true)['confermati'], 'posizione');
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, string}> */
    public static function confronti(): array
    {
        $nato = ['data_nascita' => '1980-01-01'];
        $cf = ['codice_fiscale' => self::CF];

        return [
            'codice fiscale uguale, anche minuscolo e con un altro nome' => [[], ['codice_fiscale' => strtolower(self::CF), 'nome' => 'Marietto'], PosizionePartecipanti::VALIDA],
            'nome, cognome e nascita, scritti diversamente' => [['codice_fiscale' => null, 'nome' => 'Niccolò', 'cognome' => "D'Amico"], ['nome' => 'niccolo', 'cognome' => 'd amico'] + $nato, PosizionePartecipanti::VALIDA],
            'il socio ha il codice, chi prenota solo la nascita' => [[], $nato, PosizionePartecipanti::VALIDA],
            'solo il nome non basta' => [[], [], PosizionePartecipanti::DA_VERIFICARE],
            'omonimo nato un altro giorno' => [[], ['data_nascita' => '1999-09-09'], PosizionePartecipanti::ESTERNO],
            'omonimo di cui non si sa la nascita' => [['codice_fiscale' => null, 'data_nascita' => null], $nato, PosizionePartecipanti::DA_VERIFICARE],
            'omonimo di cui non si sa il codice' => [['codice_fiscale' => null], $cf, PosizionePartecipanti::DA_VERIFICARE],
            'stessa persona con un codice diverso' => [['codice_fiscale' => 'RSSMRA80A01F257A'], $cf + $nato, PosizionePartecipanti::DA_VERIFICARE],
            'omonimo con un altro codice' => [['codice_fiscale' => 'RSSMRA80A01F257A'], $cf, PosizionePartecipanti::ESTERNO],
            'nessuno con quel nome' => [[], ['nome' => 'Anna', 'cognome' => 'Verdi', 'codice_fiscale' => 'VRDNNA85A41H501M'], PosizionePartecipanti::ESTERNO],
        ];
    }

    /**
     * @param  array<string, mixed>  $socio
     * @param  array<string, mixed>  $nominativo
     */
    #[DataProvider('confronti')]
    public function test_riconoscere_un_socio(array $socio, array $nominativo, string $atteso): void
    {
        $this->socio($socio);
        $this->prenota([$nominativo]);
        $this->assertSame([$atteso], $this->posizioni());
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>|null, string}> */
    public static function tessere(): array
    {
        return [
            'scade l\'ultimo giorno' => [[], ['data_scadenza' => '2027-05-12'], PosizionePartecipanti::VALIDA],
            'scade durante l\'uscita' => [[], ['data_scadenza' => '2027-05-11'], PosizionePartecipanti::SENZA_TESSERA],
            'annullata' => [[], ['stato' => Tessera::STATO_ANNULLATA], PosizionePartecipanti::SENZA_TESSERA],
            'dell\'anno dopo' => [[], ['anno_validita' => 2028, 'data_scadenza' => '2028-12-31'], PosizionePartecipanti::SENZA_TESSERA],
            'mai emessa' => [[], null, PosizionePartecipanti::SENZA_TESSERA],
            'socio sospeso' => [['stato' => Socio::STATO_SOSPESO], [], PosizionePartecipanti::SENZA_TESSERA],
            'non è più socio' => [['stato' => Socio::STATO_RADIATO], [], PosizionePartecipanti::ESTERNO],
        ];
    }

    /**
     * @param  array<string, mixed>  $socio
     * @param  array<string, mixed>|null  $tessera
     */
    #[DataProvider('tessere')]
    public function test_la_tessera_deve_valere_fino_all_ultimo_giorno(array $socio, ?array $tessera, string $atteso): void
    {
        $socio = $this->socio($socio, $tessera);
        $this->prenota([['codice_fiscale' => self::CF]]);
        $this->assertSame([$atteso], $this->posizioni());
        // Anche se l'ha iscritto la segreteria
        Prenotazione::query()->delete();
        $this->iscrivi($socio);
        $this->assertSame([$atteso], $this->posizioni());
    }

    public function test_casi_da_non_confondere(): void
    {
        // Un'altra tessera, più recente ma dell'anno dopo, non nasconde quella buona
        $socio = $this->socio();
        Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id, 'anno_validita' => 2028, 'data_scadenza' => '2028-12-31']);
        $this->prenota([['codice_fiscale' => self::CF]]);
        $this->assertSame([PosizionePartecipanti::VALIDA], $this->posizioni());

        // Un socio di un'altra associazione qui è un esterno
        $socio->update(['codice_fiscale' => 'RSSMRA80A01F257A', 'data_nascita' => '1970-01-01']);
        $altra = Associazione::factory()->create();
        $this->socio(['associazione_id' => $altra->id]);
        $this->assertSame([PosizionePartecipanti::ESTERNO], $this->posizioni());

        // Due schede uguali: non si sa quale
        $due = ['codice_fiscale' => null, 'nome' => 'Ada', 'cognome' => 'Neri'];
        $this->socio($due);
        $this->socio($due, null);
        $this->prenota([['nome' => 'Ada', 'cognome' => 'Neri', 'data_nascita' => '1980-01-01']]);
        $this->assertSame([PosizionePartecipanti::DA_VERIFICARE, PosizionePartecipanti::ESTERNO], $this->posizioni());
    }

    public function test_l_anno_della_tessera_e_quello_dell_associazione(): void
    {
        // L'anno sociale comincia il 1° settembre: a maggio 2027 siamo ancora nel 2026/2027
        $this->associazione->impostazioni(TesseramentoSettings::class)->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_SOCIALE, 'anno_sociale_giorno' => 1, 'anno_sociale_mese' => 9]);
        $this->evento = $this->evento->fresh();
        $socio = $this->socio([], ['anno_validita' => 2027, 'data_scadenza' => '2028-08-31']);
        $this->prenota([['codice_fiscale' => self::CF]]);
        $this->assertSame([PosizionePartecipanti::SENZA_TESSERA], $this->posizioni());
        $this->tessera($socio, 2026, '2027-08-31');
        $this->assertSame([PosizionePartecipanti::VALIDA], $this->posizioni());
    }

    public function test_uscita_a_cavallo_di_due_anni(): void
    {
        $this->evento->update(['data_evento' => '2027-12-30 08:00:00', 'data_fine' => '2028-01-02 18:00:00']);
        $socio = $this->socio();
        $this->prenota([['codice_fiscale' => self::CF]]);
        // Scade il 31 dicembre: l'ultimo giorno è scoperto
        $this->assertSame([PosizionePartecipanti::SENZA_TESSERA], $this->posizioni());
        $nuova = $this->tessera($socio, 2028, '2028-12-31');
        $this->assertSame([PosizionePartecipanti::VALIDA], $this->posizioni());
        // Con la sola tessera nuova sono scoperti i primi giorni
        Tessera::query()->whereKeyNot($nuova->id)->update(['stato' => Tessera::STATO_ANNULLATA]);
        $this->assertSame([PosizionePartecipanti::SENZA_TESSERA], $this->posizioni());
        // Una vecchia che finisce prima del cambio d'anno lascia un buco
        $vecchia = Tessera::query()->whereKeyNot($nuova->id)->sole();
        $vecchia->update(['stato' => Tessera::STATO_ATTIVA, 'data_scadenza' => '2027-12-30']);
        $this->assertSame([PosizionePartecipanti::SENZA_TESSERA], $this->posizioni());
        // Una sola che dura dodici mesi basta
        $vecchia->update(['data_scadenza' => '2028-06-30']);
        $this->assertSame([PosizionePartecipanti::VALIDA], $this->posizioni());
    }

    public function test_nomi_scritti_diversamente_non_si_ripetono(): void
    {
        $this->assertSame('damiconiccolo', PosizionePartecipanti::nome("D'Amico", 'Niccolò'));
        $this->assertSame(PosizionePartecipanti::nome('De-Rossi', 'Anna Maria'), PosizionePartecipanti::nome('de rossi', 'ANNAMARIA'));
        $this->assertSame('', PosizionePartecipanti::nome(null, null));
        $this->iscrivi($this->socio(['codice_fiscale' => null, 'nome' => 'Niccolò', 'cognome' => "D'Amico"]));
        $this->prenota([['nome' => 'niccolo', 'cognome' => 'd amico', 'data_nascita' => '1980-01-01']]);
        $this->assertSame([PosizionePartecipanti::VALIDA], $this->posizioni());
    }

    public function test_chi_vede_una_sede_conta_anche_i_soci_delle_altre(): void
    {
        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $this->evento->update(['sede_id' => $nord->id]);
        $this->iscrivi($this->socio(['sede_id' => $nord->id, 'nome' => 'Ada', 'cognome' => 'Alba', 'codice_fiscale' => 'LBADAA80A41H501X', 'telefono' => '3200000001']));
        $this->iscrivi($this->socio(['sede_id' => $sud->id, 'nome' => 'Bea', 'cognome' => 'Bosco', 'codice_fiscale' => 'BSCBEA80A41H501X', 'telefono' => '3200000002'], null));
        $limitato = $this->entra('segretario');
        $limitato->assegnaSedi([$nord->id]);
        $this->actingAs($limitato->fresh());

        $foglio = app(FoglioAccompagnatore::class)->per($this->evento, true);
        $this->assertSame([['Alba Ada', '3200000001', 'LBADAA80A41H501X', '01/01/1980', PosizionePartecipanti::VALIDA], ['Bosco Bea', null, null, null, PosizionePartecipanti::SENZA_TESSERA]],
            array_map(fn (array $r): array => [$r['nome'], $r['telefono'], $r['cf'], $r['nascita'], $r['posizione']], $foglio['confermati']));
        $this->assertSame(1, $foglio['posizioni']['Soci senza tessera valida']);
        $righe = $this->csv();
        $this->assertSame(['Alba', 'Ada', 'LBADAA80A41H501X', '01/01/1980', '', '3200000001'], array_slice($righe[1], 2, 6));
        $this->assertSame(['Bosco', 'Bea', '', '', '', ''], array_slice($righe[2], 2, 6));
    }

    public function test_senza_nominativo_un_posto_solo_e_di_chi_ha_prenotato(): void
    {
        $socio = $this->socio();
        $sola = $this->prenota([], [], $socio);
        $this->assertSame([PosizionePartecipanti::VALIDA], $this->posizioni());
        $sola->update(['posti' => 2]);
        $this->assertSame([PosizionePartecipanti::DA_VERIFICARE, PosizionePartecipanti::DA_VERIFICARE], $this->posizioni());
        $sola->delete();
        $this->prenota([]);
        $this->assertSame([PosizionePartecipanti::DA_VERIFICARE], $this->posizioni());
    }

    public function test_conteggi_uguali_nel_foglio_nella_pagina_e_nel_file(): void
    {
        // Un socio di un'altra sede resta un socio
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $this->socio(['sede_id' => $sede->id]);
        $this->prenota([['codice_fiscale' => self::CF], ['nome' => 'Anna', 'cognome' => 'Verdi', 'data_nascita' => '1985-01-01']]);
        $this->prenota([['nome' => 'Ugo', 'cognome' => 'Blu']], ['stato' => Prenotazione::STATO_ACCONTO_PAGATO]);
        $this->iscrivi($this->socio(['nome' => 'Elsa', 'cognome' => 'Bruni', 'codice_fiscale' => null, 'telefono' => '3201112223'], null));
        $atteso = ['Soci con tessera valida' => 1, 'Soci senza tessera valida' => 1, 'Esterni' => 1, 'Da verificare' => 1];
        $foglio = app(FoglioAccompagnatore::class)->per($this->evento, true);
        $this->assertSame($atteso, $foglio['posizioni']);
        $riassunto = 'Soci con tessera valida: 1 · Soci senza tessera valida: 1 · Esterni: 1 · Da verificare: 1';
        $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertSee($riassunto);
        $this->assertStringContainsString($riassunto, $this->foglio());

        $righe = $this->csv();
        $this->assertSame('Posizione', end($righe[0]));
        $this->assertSame([PosizionePartecipanti::VALIDA, PosizionePartecipanti::ESTERNO, PosizionePartecipanti::DA_VERIFICARE, PosizionePartecipanti::SENZA_TESSERA], array_map(fn (array $r): string => (string) end($r), array_slice($righe, 1)));
        $this->assertSame(['', 'iscritto dalla segreteria', 'Bruni', 'Elsa', '', '01/01/1980', '', '3201112223'], array_slice($righe[4], 0, 8));
    }

    public function test_chi_non_vede_i_soci_non_sa_chi_lo_e(): void
    {
        $this->iscrivi($this->socio(['nome' => 'Elsa', 'cognome' => 'Bruni', 'telefono' => '3201112223']));
        $utente = $this->entra('operatore');
        $utente->syncRoles([]);
        $utente->syncPermissions(['eventi.view', 'eventi.update']);
        $this->actingAs($utente->fresh());
        $foglio = app(FoglioAccompagnatore::class)->per($this->evento, false);
        $this->assertNull($foglio['posizioni']);
        $this->assertSame([null], array_column($foglio['confermati'], 'posizione'));
        $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertDontSee('tessera valida');
        $this->assertStringNotContainsString('Posizione', $this->foglio());
        $righe = $this->csv();
        $this->assertSame('Email di chi ha prenotato', end($righe[0]));
        $this->assertSame(['', 'iscritto dalla segreteria', 'Bruni', 'Elsa', '', '', '', '', '', ''], $righe[1]);
    }

    public function test_auto_nel_foglio_solo_se_richieste_e_senza_telefoni(): void
    {
        $soci = [];
        foreach (['Anna', 'Bruno', 'Carla', 'Dino'] as $i => $nome) {
            $soci[$nome] = $this->socio(['nome' => $nome, 'cognome' => 'Neri', 'codice_fiscale' => null], null);
            $this->iscrivi($soci[$nome]);
        }
        $auto = fn (string $chi): PassaggioAuto => PassaggioAuto::create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'socio_id' => $soci[$chi]->id, 'posti' => 3, 'partenza' => 'Stazione', 'telefono' => '333 111 1111']);
        $sale = fn (PassaggioAuto $a, string $chi) => PostoAuto::create(['associazione_id' => $this->associazione->id, 'passaggio_id' => $a->id, 'socio_id' => $soci[$chi]->id, 'telefono' => '333 222 2222']);
        $sale($auto('Anna'), 'Bruno');
        $sale($auto('Carla'), 'Dino');
        // Spenti: niente opzione e niente riquadro
        $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertDontSee('name="con_auto"', false);
        $this->assertStringNotContainsString('Passaggi in auto', $this->foglio('?con_auto=1'));
        $this->associazione->impostazioni(VitaSocialeSettings::class)->aggiorna(['passaggi' => true]);
        $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertSee('name="con_auto"', false)->assertSee(route('passaggi.index'), false);
        $this->assertStringNotContainsString('Passaggi in auto', $this->foglio());
        $this->assertStringContainsString('Soci senza passaggio: 0', $this->foglio('?con_auto=1'));

        // Carla si ritira: la sua auto non parte e Dino resta a piedi. Si ritira anche Bruno: non sale e non si conta
        EventoPartecipante::query()->whereIn('socio_id', [$soci['Carla']->id, $soci['Bruno']->id])->update(['stato_partecipazione' => EventoPartecipante::STATO_NON_PARTECIPA]);
        $this->assertSame([$soci['Dino']->id], app(PassaggiAuto::class)->aPiedi($this->evento)->all());
        $this->assertSame([[true, 0], [false, 1]], app(PassaggiAuto::class)->equipaggi($this->evento)->sortByDesc('parte')->map(fn (array $a): array => [$a['parte'], $a['aBordo']->count()])->values()->all());
        $foglio = $this->foglio('?con_auto=1');
        $this->assertStringContainsString('Passaggi in auto (1)', $foglio);
        $this->assertMatchesRegularExpression('/Soci senza passaggio: 1 – (Neri Dino|Dino Neri)\. Gli esterni/', $foglio);
        $this->assertStringNotContainsString('333 111', $foglio);
        $this->assertStringNotContainsString('333 222', $foglio);
        // Chi vede solo la sede dell'evento non legge nomi e partenze delle altre
        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $this->evento->update(['sede_id' => $nord->id]);
        $soci['Anna']->update(['sede_id' => $sud->id]);
        $soci['Dino']->update(['sede_id' => $sud->id]);
        $admin = auth()->user();
        $limitato = $this->entra('operatore');
        $limitato->assegnaSedi([$nord->id]);
        $this->actingAs($limitato->fresh());
        $altrove = $this->foglio('?con_auto=1');
        $this->assertStringContainsString("Un'auto di un'altra sede", $altrove);
        $this->assertStringContainsString('Soci senza passaggio: 1. Gli esterni', $altrove);
        $this->assertStringNotContainsString('Stazione', $altrove);
        $this->actingAs($admin);

        $this->get(route('passaggi.index'))->assertOk()->assertSee('non parte più, chi guida si è ritirato')->assertSee('un posto è di chi si è ritirato')->assertSee('Soci senza passaggio: 1');
    }

    /** Il testo del foglio, dopo aver verificato che il PDF si scarica. */
    private function foglio(string $query = ''): string
    {
        $dati = [];
        View::composer('eventi.pdf.foglio-accompagnatore', function ($view) use (&$dati): void {
            $dati = $dati ?: $view->getData();
        });
        $this->get(route('eventi.dati-partecipanti.foglio', $this->evento).$query)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        return (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(view('eventi.pdf.foglio-accompagnatore', $dati)->render())));
    }

    /** @return list<list<string|null>> */
    private function csv(): array
    {
        $testo = $this->get(route('eventi.dati-partecipanti.export', $this->evento))->assertOk()->streamedContent();

        return array_map(fn (string $r): array => str_getcsv($r, ';', '"', ''), explode("\n", trim(substr($testo, 3), "\n")));
    }
}
