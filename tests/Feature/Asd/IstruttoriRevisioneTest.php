<?php

namespace Tests\Feature\Asd;

use App\Http\Controllers\Asd\IstruttoreController;
use App\Models\Associazione;
use App\Models\CompensoIstruttore;
use App\Models\Movimento;
use App\Models\OraIstruttore;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CompensiService;
use App\Services\Asd\OreIstruttoriService;
use App\Services\Economia\UscitaNonRegistrata;
use Database\Seeders\RolesSeeder;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 4 — correzioni dalla revisione CodeRabbit della PR #90:
 * export CSV dei compensi, ore paginate, eliminazione dell'istruttore con
 * ore o compensi in sospeso, socio collegato nel form, liquidazione
 * coerente con le ore collegate, ore arrotondate una volta sola, lezioni
 * oltre 24 ore, uscita in prima nota obbligatoria e istruttore conservato
 * nella lezione.
 */
class IstruttoriRevisioneTest extends TestCase
{
    use DatiIstruttori;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Utente $tesoriere;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-12-05 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = $this->utenteCon('admin_associazione', $this->associazione);
        $this->tesoriere = $this->utenteCon('tesoriere', $this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ora(string $istruttoreId, string $data, float $ore = 2, float $importo = 40): OraIstruttore
    {
        return OraIstruttore::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'istruttore_id' => $istruttoreId,
            'data' => $data,
            'ore' => $ore,
            'tariffa_applicata' => 20,
            'importo' => $importo,
            'origine' => OraIstruttore::ORIGINE_MANUALE,
        ]);
    }

    public function test_export_csv_con_virgolette_e_backslash_resta_una_riga_di_tredici_colonne(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Rossi\\";=1+1;X']);
        $this->ora($istruttore->id, '2026-11-10');
        $compenso = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $csv = $this->entraCome($this->tesoriere)->get(route('compensi-istruttori.export', ['anno' => 2026]))
            ->assertOk()->streamedContent();

        $righe = array_values(array_filter(preg_split('/\r?\n/', substr($csv, 3)) ?: []));
        $this->assertCount(2, $righe);
        $colonne = str_getcsv($righe[1], ';', '"', '');
        $this->assertCount(13, $colonne);
        $this->assertSame('Rossi\\";=1+1;X', $colonne[0]);
        $this->assertSame('Ivo', $colonne[1]);
        $this->assertSame($compenso->periodo_dal->format('d/m/Y'), $colonne[4]);
    }

    public function test_le_ore_oltre_la_prima_pagina_restano_raggiungibili(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $piuVecchia = $this->ora($istruttore->id, '2026-01-01');
        for ($i = 1; $i <= IstruttoreController::ORE_PER_PAGINA; $i++) {
            $this->ora($istruttore->id, Carbon::parse('2026-02-01')->addDays($i)->toDateString());
        }
        $elimina = route('istruttori.ore.destroy', [$istruttore, $piuVecchia]);

        $this->entraCome($this->admin)->get(route('istruttori.show', $istruttore))
            ->assertOk()
            ->assertSee('data-paginazione-ore', false)
            ->assertDontSee($elimina, false);

        $this->get(route('istruttori.show', [$istruttore, 'pagina_ore' => 2]))
            ->assertOk()
            ->assertSee($elimina, false)
            ->assertSee('01/01/2026');
    }

    public function test_istruttore_con_ore_da_liquidare_o_compensi_da_pagare_non_si_elimina(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $this->ora($istruttore->id, '2026-11-10');

        $this->entraCome($this->admin)->delete(route('istruttori.destroy', $istruttore))
            ->assertRedirect(route('istruttori.show', $istruttore))
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'ha ore da liquidare'));
        $this->assertNotSoftDeleted($istruttore);

        $compenso = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->delete(route('istruttori.destroy', $istruttore))
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'ha compensi da pagare'));
        $this->assertNotSoftDeleted($istruttore);

        app(CompensiService::class)->registraPagamento($compenso, Carbon::parse('2026-12-01'), 'bonifico');
        $this->delete(route('istruttori.destroy', $istruttore))->assertRedirect(route('istruttori.index'));
        $this->assertSoftDeleted($istruttore);

        // Istruttore eliminato: il compenso pagato può tornare da pagare, ma
        // non si elimina (le ore tornerebbero da liquidare senza una scheda)
        $compenso = $compenso->fresh();
        app(CompensiService::class)->annullaPagamento($compenso);
        $this->entraCome($this->tesoriere)->delete(route('compensi-istruttori.destroy', $compenso))
            ->assertSessionHasErrors('compenso');
        $this->assertNotNull($compenso->fresh());
        $this->assertSame(1, OraIstruttore::query()->withoutGlobalScopes()->where('compenso_id', $compenso->id)->count());
    }

    public function test_il_form_di_modifica_contiene_sempre_il_socio_collegato(): void
    {
        $righe = [];
        for ($i = 0; $i < IstruttoreController::MASSIMO_SOCI; $i++) {
            $righe[] = [
                ...Socio::factory()->make()->getAttributes(),
                'id' => (string) Str::uuid(),
                'associazione_id' => $this->associazione->id,
                'nome' => 'Anna',
                'cognome' => 'Abate'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'email' => 'abate'.$i.'@example.test',
                'numero_socio' => 'A'.$i,
                'stato' => Socio::STATO_ATTIVO,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        foreach (array_chunk($righe, 250) as $blocco) {
            DB::table('soci')->insert($blocco);
        }
        $collegato = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'cognome' => 'Zanetti', 'nome' => 'Zeno']);
        $istruttore = $this->nuovoIstruttore($this->associazione, ['socio_id' => $collegato->id]);

        $this->entraCome($this->admin)->get(route('istruttori.edit', $istruttore))
            ->assertOk()
            ->assertSee('<option value="'.$collegato->id.'" selected', false);

        // Un socio oltre il limite e non collegato non compare
        $this->get(route('istruttori.edit', $this->nuovoIstruttore($this->associazione, ['cognome' => 'Altro'])))
            ->assertOk()
            ->assertDontSee('value="'.$collegato->id.'"', false);
    }

    public function test_liquidazione_annullata_se_le_ore_cambiano_tra_calcolo_e_collegamento(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $this->ora($istruttore->id, '2026-11-10');
        $sparisce = $this->ora($istruttore->id, '2026-11-12');

        // Simula un'eliminazione concorrente subito dopo la lettura del
        // calcolo (l'unica: le ore si leggono una volta, con il lock)
        $letture = 0;
        Event::listen('eloquent.retrieved: '.OraIstruttore::class, function (OraIstruttore $ora) use ($sparisce, &$letture): void {
            if ($ora->id === $sparisce->id && ++$letture === 1) {
                DB::table('ore_istruttori')->where('id', $sparisce->id)->delete();
            }
        });

        try {
            app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
            $this->fail('La liquidazione doveva essere rifiutata');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('periodo_dal', $e->errors());
        }

        $this->assertSame(0, CompensoIstruttore::query()->withoutGlobalScopes()->count());
        $this->assertSame(2, OraIstruttore::query()->withoutGlobalScopes()->whereNull('compenso_id')->count(), 'Tutto torna indietro');
    }

    public function test_ore_manuali_arrotondate_prima_dell_importo(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);

        $ora = app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-10'), 1.234);

        $this->assertSame('1.23', $ora->fresh()->ore);
        $this->assertSame('24.60', $ora->fresh()->importo);
    }

    public function test_lezione_oltre_24_ore_non_si_registra_in_automatico(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $corso = $this->nuovoCorso($this->associazione);
        $this->assegna($istruttore, $corso);
        $normale = $this->lezione($corso, Carbon::parse('2026-12-01 18:00'));
        $lunga = $this->lezione($corso, Carbon::parse('2026-12-02 09:00'), 26 * 60);

        $this->entraCome($this->admin)->post(route('istruttori.ore.lezioni', $istruttore), ['lezioni' => [$normale->id, $lunga->id]])
            ->assertSessionHasErrors(['lezioni' => 'La lezione del 02/12/2026 dura più di 24 ore: correggi l\'orario della lezione o registra le ore a mano.']);
        $this->assertSame(0, OraIstruttore::query()->withoutGlobalScopes()->count());

        // Una lezione di 24 ore esatte si registra per intero
        $giornata = $this->lezione($corso, Carbon::parse('2026-12-03 06:00'), 24 * 60);
        $this->post(route('istruttori.ore.lezioni', $istruttore), ['lezioni' => [$normale->id, $giornata->id]])->assertSessionHasNoErrors();
        $this->assertSame('24.00', OraIstruttore::query()->withoutGlobalScopes()->where('evento_id', $giornata->id)->value('ore'));
    }

    public function test_pagamento_annullato_se_l_uscita_in_prima_nota_non_si_salva(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $this->ora($istruttore->id, '2026-11-10');
        $compenso = app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        Movimento::creating(function (): void {
            throw new QueryException('sqlite', 'insert into movimenti', [], new Exception('Lock wait timeout exceeded'));
        });

        try {
            app(CompensiService::class)->registraPagamento($compenso, Carbon::parse('2026-12-01'), 'bonifico');
            $this->fail('Il pagamento doveva fallire');
        } catch (UscitaNonRegistrata) {
        }
        $this->assertNull($compenso->fresh()->data_pagamento);
        $this->assertSame(0, Movimento::allTenants()->count());

        $this->entraCome($this->tesoriere)->post(route('compensi-istruttori.pagamento', $compenso), ['data_pagamento' => '2026-12-01', 'metodo' => 'bonifico'])
            ->assertRedirect(route('compensi-istruttori.show', $compenso))
            ->assertSessionHas('error', 'Pagamento non registrato: non è stato possibile salvare l\'uscita in prima nota. Riprova.');
        $this->assertNull($compenso->fresh()->data_pagamento);
    }

    public function test_la_lezione_mostra_e_conserva_l_istruttore_tolto_dal_corso(): void
    {
        $corso = $this->nuovoCorso($this->associazione);
        $titolare = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Titolare']);
        $altro = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Altro']);
        $esterno = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Esterno']);
        $assegnazione = $this->assegna($titolare, $corso);
        $this->assegna($altro, $corso);
        $lezione = $this->lezione($corso, Carbon::parse('2026-12-10 18:00'), istruttore: $titolare);

        $assegnazione->delete();

        $this->entraCome($this->admin)->get(route('corsi.show', $corso))
            ->assertOk()
            ->assertSee('<option value="'.$titolare->id.'" selected data-istruttore-conservato>Titolare Ivo (non più assegnato)</option>', false);

        // Salvare senza cambiare nulla conserva l'istruttore
        $this->put(route('corsi.lezioni.istruttore', [$corso, $lezione]), ['istruttore_id' => $titolare->id])->assertSessionHasNoErrors();
        $this->assertSame($titolare->id, $lezione->fresh()->istruttore_id);

        // Un istruttore mai assegnato resta rifiutato
        $this->put(route('corsi.lezioni.istruttore', [$corso, $lezione]), ['istruttore_id' => $esterno->id])
            ->assertSessionHasErrors('istruttore_id');
        $this->assertSame($titolare->id, $lezione->fresh()->istruttore_id);

        // Scelta esplicita di un altro istruttore assegnato
        $this->put(route('corsi.lezioni.istruttore', [$corso, $lezione]), ['istruttore_id' => $altro->id])->assertSessionHasNoErrors();
        $this->assertSame($altro->id, $lezione->fresh()->istruttore_id);
    }
}
