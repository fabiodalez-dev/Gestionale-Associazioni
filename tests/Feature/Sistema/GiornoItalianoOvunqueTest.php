<?php

namespace Tests\Feature\Sistema;

use App\Models\Account;
use App\Models\Carica;
use App\Models\Convenzione;
use App\Models\Donazione;
use App\Models\EmailLog;
use App\Models\MandatoSepa;
use App\Models\PresenzaSede;
use App\Models\Socio;
use App\Models\Tutela;
use App\Services\Comunicazione\CompleanniService;
use App\Services\Membri\RegistroPresenzeService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/**
 * Fra mezzanotte e le due in Italia il server è ancora a ieri: moduli, elenchi
 * e calcoli seguono il calendario italiano. GiornoItalianoGuardiaTest tiene
 * fuori le forme vecchie, qui si prova che cosa cambia per chi usa il gestionale.
 */
class GiornoItalianoOvunqueTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    /** Le 00:30 del 1° luglio in Italia: in UTC sono le 22:30 del 30 giugno. */
    private const NOTTE = '2027-06-30 22:30:00';

    private const OGGI = '2027-07-01';

    private const IERI = '2027-06-30';

    private const DOMANI = '2027-07-02';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOTTE);
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        session(['associazione_id' => $this->associazione->id]);
    }

    public function test_giorno_e_mezzanotte(): void
    {
        $this->assertInstanceOf(Carbon::class, OraItaliana::giorno());
        $this->assertSame(self::OGGI.' 00:00:00 UTC', OraItaliana::giorno()->format('Y-m-d H:i:s T'));
        // Modificarlo non tocca quello chiesto dopo
        OraItaliana::giorno()->addDay();
        $this->assertSame(self::OGGI, OraItaliana::giorno()->toDateString());

        $this->assertSame(self::IERI.' 22:00:00 UTC', OraItaliana::mezzanotte()->format('Y-m-d H:i:s T'));
        $this->travelTo('2027-01-09 23:30:00');
        $this->assertSame('2027-01-09 23:00:00 UTC', OraItaliana::mezzanotte()->format('Y-m-d H:i:s T'));
        $this->travelTo('2027-01-09 22:59:59');
        $this->assertSame('2027-01-08 23:00:00 UTC', OraItaliana::mezzanotte()->format('Y-m-d H:i:s T'));
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> rotta, campo, altri dati */
    public static function moduli(): array
    {
        return [
            'donazione' => ['donazioni.store', 'pagata_at', ['donatore_nome' => 'Ada', 'importo' => 10, 'gateway' => 'bonifico']],
            'mandato SEPA' => ['sepa.mandati.store', 'firmato_il', ['numero_socio' => 'M-77', 'intestatario' => 'Ada', 'iban' => 'IT60X0542811101000000123456']],
            'ore di volontariato' => ['registro-ore.manuali', 'data', ['socio_id' => 'socio', 'ore' => 2]],
        ];
    }

    /** @param array<string, mixed> $dati */
    #[DataProvider('moduli')]
    public function test_i_moduli_accettano_oggi_e_rifiutano_domani(string $rotta, string $campo, array $dati): void
    {
        $socio = $this->creaSocio(['stato' => Socio::STATO_ATTIVO, 'numero_socio' => 'M-77', 'volontario_attivo' => true]);
        $dati = array_replace($dati, array_key_exists('socio_id', $dati) ? ['socio_id' => $socio->id] : []);

        $this->post(route($rotta), [$campo => self::DOMANI] + $dati)->assertSessionHasErrors($campo);
        $this->post(route($rotta), [$campo => self::OGGI] + $dati)->assertSessionHasNoErrors();
    }

    public function test_i_moduli_propongono_oggi(): void
    {
        $this->get(route('donazioni.index'))->assertOk()->assertSee('value="'.self::OGGI.'"', false)->assertDontSee('value="'.self::IERI.'"', false);
        $this->get(route('sepa.index'))->assertOk()->assertSee('value="'.self::OGGI.'"', false);
        $this->get(route('registro-ore.index'))->assertOk()->assertSee('max="'.self::OGGI.'"', false);
    }

    public function test_un_mandato_sostituito_e_revocato_oggi(): void
    {
        $socio = $this->creaSocio(['stato' => Socio::STATO_ATTIVO, 'numero_socio' => 'M-78']);
        $invia = fn () => $this->post(route('sepa.mandati.store'), ['numero_socio' => 'M-78', 'intestatario' => 'Ada', 'iban' => 'IT60X0542811101000000123456', 'firmato_il' => self::OGGI])->assertSessionHasNoErrors();
        $invia();
        $invia();
        $this->assertSame([self::OGGI], MandatoSepa::query()->where('socio_id', $socio->id)->whereNotNull('revocato_il')->get()->map(fn (MandatoSepa $m): string => $m->revocato_il->toDateString())->all());
    }

    public function test_si_diventa_maggiorenni_a_mezzanotte_in_italia(): void
    {
        $this->assertFalse($this->creaSocio(['data_nascita' => '2009-07-01'])->isMinorenne());
        $this->assertTrue($this->creaSocio(['data_nascita' => '2009-07-02'])->isMinorenne());
        $this->assertTrue($this->creaSocio(['data_nascita' => '2009-07-01'])->isMinorenne(self::IERI));
    }

    public function test_una_carica_vale_fino_all_ultimo_giorno_compreso(): void
    {
        $attesi = [[self::IERI, false], [self::OGGI, true], [self::DOMANI, true], [null, true]];
        foreach ($attesi as [$fine, $attiva]) {
            $carica = Carica::factory()->create(['socio_id' => $this->creaSocio()->id, 'inizio' => '2026-01-01', 'fine' => $fine]);
            $this->assertSame([$attiva, $attiva], [$carica->isAttiva(), Carica::query()->attive()->whereKey($carica->id)->exists()], (string) $fine);
        }
        $this->assertTrue(Carica::factory()->create(['socio_id' => $this->creaSocio()->id, 'inizio' => self::OGGI])->isAttiva());
        $this->assertFalse(Carica::factory()->create(['socio_id' => $this->creaSocio()->id, 'inizio' => self::DOMANI])->isAttiva());
    }

    public function test_le_convenzioni_seguono_il_giorno_italiano(): void
    {
        foreach (['Finita ieri' => [null, self::IERI], 'Fino a oggi' => [null, self::OGGI], 'Da oggi' => [self::OGGI, null], 'Da domani' => [self::DOMANI, null]] as $nome => [$dal, $al]) {
            Convenzione::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'vantaggio' => '10%', 'dal' => $dal, 'al' => $al]);
        }
        $this->assertEqualsCanonicalizing(['Fino a oggi', 'Da oggi'], Convenzione::query()->valide()->pluck('nome')->all());
    }

    public function test_gli_auguri_partono_nel_giorno_italiano(): void
    {
        Notification::fake();
        $this->associazione->update(['auguri_automatici' => true]);
        foreach (['oggi' => '1980-07-01', 'ieri' => '1980-06-30'] as $chi => $nascita) {
            $this->creaSocio(['stato' => Socio::STATO_ATTIVO, 'email' => $chi.'@example.test', 'data_nascita' => $nascita]);
        }
        $this->assertSame(1, app(CompleanniService::class)->inviaAuguri($this->associazione->fresh()));
        $this->assertSame(['oggi@example.test'], app(CompleanniService::class)->compleanniDelMese($this->associazione->id)->pluck('email')->all());
    }

    public function test_presenze_ed_email_di_oggi_partono_dalla_mezzanotte_italiana(): void
    {
        // Le 23:59 di ieri e le 00:00 di oggi, come istanti del server
        foreach (['2027-06-30 21:59:59', '2027-06-30 22:00:00'] as $istante) {
            PresenzaSede::query()->create(['associazione_id' => $this->associazione->id, 'metodo' => PresenzaSede::METODO_OSPITE, 'nome_ospite' => 'Ospite', 'entrata_at' => $istante]);
            EmailLog::query()->forceCreate(['associazione_id' => $this->associazione->id, 'to_email' => 'a@example.test', 'subject' => 'Prova', 'status' => EmailLog::STATUS_SENT, 'sent_at' => $istante]);
        }
        $this->assertSame(1, app(RegistroPresenzeService::class)->oggi(null));
        $this->assertSame(1, $this->get(route('email-impostazioni.index'))->assertOk()->viewData('stats')['inviate_oggi']);
    }

    public function test_chi_nasce_oggi_ha_un_codice_fiscale(): void
    {
        $chiedi = fn (string $nascita) => $this->postJson(route('soci.calcolo-codice-fiscale'), ['nome' => 'Ada', 'cognome' => 'Rossi', 'sesso' => 'F', 'data_nascita' => $nascita, 'luogo_nascita' => 'Milano', 'provincia_nascita' => 'MI'])->assertOk();
        $domani = $chiedi(self::DOMANI)->assertJsonPath('codice', null)->json('motivo');
        // Con la data di oggi, se qualcosa manca non è la data
        $this->assertNotSame($domani, $chiedi(self::OGGI)->json('motivo'));
    }

    public function test_una_tutela_vale_fino_all_ultimo_giorno_compreso(): void
    {
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        foreach ([[self::IERI, false], [self::OGGI, true], [null, true]] as [$al, $vale]) {
            $minore = $this->creaSocio(['data_nascita' => '2015-01-01']);
            Tutela::query()->forceCreate(['associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'socio_id' => $minore->id, 'valida_dal' => '2027-01-01', 'valida_al' => $al, 'verificata_at' => now()]);
            $this->assertSame($vale, Tutela::valePer($this->associazione->id, $account->id, $minore->id), (string) $al);
        }
    }

    /** Alle 00:30 del 1° gennaio le pagine con l'anno si aprono su quello nuovo. */
    public function test_a_capodanno_le_pagine_si_aprono_sull_anno_nuovo(): void
    {
        $this->travelTo('2026-12-31 23:30:00');
        foreach (['fatture.index', 'fatture-ricevute.index', 'registro-ore.index', 'protocollo.index'] as $rotta) {
            $this->assertSame(2027, (int) $this->get(route($rotta))->assertOk()->viewData('anno'), $rotta);
        }
        $this->post(route('donazioni.store'), ['donatore_nome' => 'Ada', 'importo' => 10, 'pagata_at' => '2027-01-01', 'gateway' => 'bonifico'])->assertSessionHasNoErrors();
        $this->assertSame('2027-01-01', Donazione::query()->sole()->pagata_at->toDateString());
    }
}
