<?php

namespace Tests\Feature\Banca;

use App\Models\Donazione;
use App\Models\Movimento;
use App\Models\RigaBanca;
use App\Notifications\Economia\RicevutaDonazioneNotification;
use App\Services\Banca\AbbinamentoBanca;
use App\Support\OraItaliana;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Bonifici spontanei registrati come donazioni dall'estratto conto (#290). */
class DonazioniInBancaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private const CODICE = 'RSSMRA80A01H501U';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function riga(string $descrizione, float $importo = 50): RigaBanca
    {
        return RigaBanca::create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno()->subDays(3), 'importo' => $importo, 'descrizione' => $descrizione, 'impronta' => fake()->sha256()]);
    }

    /** @param  array<string, mixed>  $dati */
    private function registra(RigaBanca $riga, array $dati = []): TestResponse
    {
        return $this->post(route('banca.donazione', $riga), $dati + ['donatore_nome' => 'Mario Rossi', 'donatore_codice_fiscale' => strtolower(self::CODICE), 'donatore_email' => 'mario@example.org']);
    }

    /** @return array{nome: string, codice_fiscale: string, email: string} */
    private function proposto(string $descrizione): array
    {
        $riga = $this->riga($descrizione);

        return app(AbbinamentoBanca::class)->donatori(collect([$riga]))[$riga->id];
    }

    public function test_la_riga_diventa_una_donazione_con_importo_e_data_della_banca(): void
    {
        $riga = $this->riga('Erogazione liberale');
        // Importo e data mandati dal browser non contano
        $this->registra($riga, ['importo' => 999, 'pagata_at' => OraItaliana::oggi()->toDateString(), 'no_precompilata' => 1])->assertSessionHasNoErrors()->assertSessionHas('success');
        $donazione = Donazione::query()->sole();
        $this->assertSame(['50.00', OraItaliana::giorno()->subDays(3)->toDateString(), 'bonifico', Donazione::STATO_PAGATA, self::CODICE, true, false],
            [$donazione->importo, $donazione->pagata_at->toDateString(), $donazione->gateway, $donazione->stato, $donazione->donatore_codice_fiscale, $donazione->no_precompilata, (bool) $donazione->anonimo]);
        $movimento = Movimento::query()->sole();
        $this->assertSame([RigaBanca::STATO_ABBINATA, $movimento->id], [$riga->refresh()->stato, $riga->movimento_id]);
        $this->assertTrue($movimento->origine->is($donazione));
        Notification::assertNothingSent();

        // Una seconda scheda aperta non la registra due volte
        $this->registra($riga)->assertSessionHasErrors('riga');
        $this->assertSame([1, 1], [Donazione::query()->count(), Movimento::query()->count()]);
    }

    public function test_il_ringraziamento_parte_solo_se_richiesto(): void
    {
        $this->registra($this->riga('Donazione'), ['ricevuta' => 1])->assertSessionHasNoErrors();
        Notification::assertSentOnDemandTimes(RicevutaDonazioneNotification::class, 1);
    }

    public function test_senza_movimento_non_resta_niente(): void
    {
        $riga = $this->riga('Donazione');
        $evento = 'eloquent.creating: '.Movimento::class;
        Event::listen($evento, fn () => throw new QueryException('mysql', 'insert', [], new \PDOException('SQLSTATE[HY000]: errore qualunque')));
        $this->registra($riga, ['ricevuta' => 1])->assertSessionHasErrors('riga');
        Event::forget($evento);
        $this->assertSame([RigaBanca::STATO_NUOVA, null, 0], [$riga->refresh()->stato, $riga->movimento_id, Donazione::query()->count()]);
        Notification::assertNothingSent();
        $this->registra($riga)->assertSessionHasNoErrors();
    }

    public function test_dati_sbagliati_uscite_e_permessi(): void
    {
        $riga = $this->riga('Donazione');
        $this->registra($riga, ['donatore_nome' => ''])->assertSessionHasErrors('donatore_nome');
        $this->registra($riga, ['donatore_codice_fiscale' => 'RSSMRA80A01H501X'])->assertSessionHasErrors('donatore_codice_fiscale');
        $this->registra($riga, ['donatore_email' => 'no'])->assertSessionHasErrors('donatore_email');
        $this->registra($this->riga('Canone', -4))->assertSessionHasErrors('riga');
        $this->actingAs($this->creaUtenteSenzaPermessi());
        $this->registra($riga)->assertForbidden();
        $this->assertSame(0, Donazione::query()->count());
    }

    public function test_propone_il_donatore_solo_se_e_uno(): void
    {
        $this->creaSocio(['nome' => 'Mario', 'cognome' => 'Rossi', 'codice_fiscale' => self::CODICE, 'email' => 'mario@example.org']);
        $this->assertSame(['nome' => 'Mario Rossi', 'codice_fiscale' => self::CODICE, 'email' => 'mario@example.org'], $this->proposto('Bonifico da ROSSI MARIO donazione'));
        $this->assertSame(['nome' => 'Mario Rossi', 'codice_fiscale' => self::CODICE, 'email' => 'mario@example.org'], $this->proposto('Erogazione liberale cf '.strtolower(self::CODICE)));
        // Il codice scritto nella causale vince sul nome di chi ordina
        $this->assertSame(['nome' => '', 'codice_fiscale' => 'BNCLCU85A41F205B', 'email' => ''], $this->proposto('ROSSI MARIO per BNCLCU85A41F205B'));
        // Anche con l'omocodia, dove alcune cifre sono lettere; una parola lunga invece non è un codice
        $this->assertSame('BNCLCU85A41F20RB', $this->proposto('ROSSI MARIO per BNCLCU85A41F20RB')['codice_fiscale']);
        $this->assertSame('Mario Rossi', $this->proposto('ROSSI MARIO ABCDEFLLALLALLLA')['nome']);
        $this->assertSame(['nome' => '', 'codice_fiscale' => '', 'email' => ''], $this->proposto('Bonifico da VERDI UGO'));
        $this->creaSocio(['nome' => 'Mario', 'cognome' => 'Rossi']);
        $this->assertSame(['nome' => '', 'codice_fiscale' => '', 'email' => ''], $this->proposto('Bonifico da ROSSI MARIO'));
        $this->assertSame([], app(AbbinamentoBanca::class)->donatori(collect([$this->riga('ROSSI MARIO', -5)])));
    }

    public function test_il_modulo_compare_solo_sulle_entrate(): void
    {
        $entrata = $this->riga('Donazione cf '.self::CODICE);
        $uscita = $this->riga('Canone', -4);
        $this->get(route('banca.index'))->assertOk()->assertSee('value="'.self::CODICE.'"', false)
            ->assertSee(route('banca.donazione', $entrata), false)->assertDontSee(route('banca.donazione', $uscita), false);
    }
}
