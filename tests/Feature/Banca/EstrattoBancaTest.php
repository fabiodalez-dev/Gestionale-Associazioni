<?php

namespace Tests\Feature\Banca;

use App\Models\Donazione;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\RigaBanca;
use App\Notifications\Quote\PagamentoQuotaNotification;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Banca\LetturaEstrattoConto;
use App\Services\Fatture\FattureService;
use App\Services\Pagamenti\PaymentService;
use App\Support\OraItaliana;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

class EstrattoBancaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function csv(string ...$righe): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('estratto.csv', "Conto;IT60X0542811101000000123456\nData contabile;Descrizione;Dare;Avere\n".implode("\n", $righe));
    }

    public function test_importa_senza_doppioni_e_abbina_da_sola_la_quota_del_socio(): void
    {
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']);
        $quota = $this->creaQuota($socio, ['importo' => 30]);
        $data = OraItaliana::giorno()->subDay()->format('d/m/Y');
        $file = fn () => $this->csv("$data;Bonifico da BIANCHI LUCIA quota;;30,00", "$data;Canone conto;-4,50;", "$data;Canone conto;-4,50;");

        $this->post(route('banca.importa'), ['file' => $file()])->assertRedirect(route('banca.index'))->assertSessionHasNoErrors();
        // Due righe uguali nello stesso file sono due movimenti veri
        $this->assertSame(3, RigaBanca::query()->count());
        $this->post(route('banca.importa'), ['file' => $file()])->assertSessionHasNoErrors();
        $this->assertSame(3, RigaBanca::query()->count());

        $this->get(route('banca.index'))->assertOk()->assertSee('Quota '.$quota->anno);
        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');
        $this->assertNotNull($quota->refresh()->data_pagamento);
        $this->assertSame('bonifico', $quota->metodo_pagamento);
        $riga = RigaBanca::query()->where('importo', 30)->firstOrFail();
        $this->assertSame(RigaBanca::STATO_ABBINATA, $riga->stato);
        $this->assertNotNull($riga->movimento_id);
        // Trattata: non si incassa due volte
        $this->post(route('banca.abbina', $riga), ['proposta' => 'quota:'.$quota->id])->assertSessionHasErrors('riga');

        $canone = RigaBanca::query()->where('importo', -4.5)->firstOrFail();
        $this->post(route('banca.movimento', $canone), ['descrizione' => 'Canone'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('movimenti', ['descrizione' => 'Canone', 'tipo' => Movimento::TIPO_USCITA, 'importo' => 4.5]);
    }

    public function test_con_due_candidate_non_decide_da_sola_e_rifiuta_un_importo_diverso(): void
    {
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']);
        $this->creaQuota($socio, ['importo' => 30, 'anno' => OraItaliana::oggi()->year]);
        $altra = $this->creaQuota($socio, ['importo' => 30, 'anno' => OraItaliana::oggi()->year - 1]);
        $diversa = $this->creaQuota($socio, ['importo' => 45, 'anno' => OraItaliana::oggi()->year - 2]);
        $this->post(route('banca.importa'), ['file' => $this->csv(OraItaliana::oggi()->format('d/m/Y').';Bianchi Lucia;;30,00')]);

        $this->post(route('banca.abbina-sicure'));
        $riga = RigaBanca::query()->firstOrFail();
        $this->assertSame(RigaBanca::STATO_NUOVA, $riga->stato);
        $this->post(route('banca.abbina', $riga), ['proposta' => 'quota:'.$diversa->id])->assertSessionHasErrors('riga');
        // Il rifiuto lascia la riga libera
        $this->post(route('banca.abbina', $riga), ['proposta' => 'quota:'.$altra->id])->assertSessionHasNoErrors();
        $this->assertNotNull($altra->refresh()->data_pagamento);
    }

    public function test_un_movimento_e_sicuro_solo_se_anche_il_nome_coincide(): void
    {
        $oggi = OraItaliana::oggi()->format('d/m/Y');
        $crea = fn (string $descrizione, float $importo, string $metodo = 'bonifico') => Movimento::create(['associazione_id' => $this->associazione->id, 'tipo' => 'entrata', 'importo' => $importo, 'data' => OraItaliana::oggi()->toDateString(), 'descrizione' => $descrizione, 'metodo' => $metodo]);
        // La quota di un altro, i contanti, e un cognome contenuto in una parola più lunga
        $crea('Quota 2026 — Verdi Anna', 30);
        $crea('Quota 2026 — Bianchi Lucia', 40, 'contanti');
        $this->creaQuota($this->creaSocio(['nome' => 'Mario', 'cognome' => 'Ros']), ['importo' => 50]);
        $giusto = $crea('Quota 2026 — Rossi Mario', 60);
        // Due bonifici uguali per un movimento solo
        $crea('Quota 2026 — Neri Ugo', 70);
        $this->post(route('banca.importa'), ['file' => $this->csv("$oggi;Bianchi Lucia;;30,00", "$oggi;Bianchi Lucia;;40,00", "$oggi;Mario Rossi;;50,00", "$oggi;Bonifico MARIO ROSSI;;60,00", "$oggi;Neri Ugo;;70,00", "$oggi;Neri Ugo saldo;;70,00")])->assertSessionHasNoErrors();

        $this->get(route('banca.index'))->assertSee('Verdi Anna')->assertDontSee('Quota 2026 — Bianchi Lucia');
        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');
        $this->assertSame($giusto->id, RigaBanca::query()->where('stato', RigaBanca::STATO_ABBINATA)->sole()->movimento_id);
        // Da sola la decide una persona
        $riga = RigaBanca::query()->where('importo', 70)->firstOrFail();
        $this->post(route('banca.abbina', $riga), ['proposta' => 'movimento:'.Movimento::query()->where('importo', 70)->value('id')])->assertSessionHasNoErrors();
    }

    public function test_un_bonifico_gia_registrato_non_paga_da_solo_un_altra_quota(): void
    {
        $lucia = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']);
        $anna = $this->creaSocio(['nome' => 'Anna', 'cognome' => 'Verdi']);
        $paga = fn (Quota $quota, int $giorniFa) => app(PaymentService::class)->registerOfflinePayment($quota, 'bonifico', OraItaliana::giorno()->subDays($giorniFa)->toDateString());
        // Rata di un corso già registrata, e quota associativa registrata con 5 giorni di scarto
        $paga($this->creaQuota($lucia, ['importo' => 30, 'categoria' => 'corso', 'tipo' => 'Corso di yoga']), 0);
        $rata = $this->creaQuota($lucia, ['importo' => 30, 'categoria' => 'corso', 'tipo' => 'Corso di yoga', 'anno' => OraItaliana::oggi()->year + 1]);
        $paga($this->creaQuota($lucia, ['importo' => 45]), 5);
        $nuova = $this->creaQuota($lucia, ['importo' => 45, 'anno' => OraItaliana::oggi()->year + 1]);
        // Il pagamento di un'altra persona non crea dubbi; un movimento scritto a mano sì
        $verdi = $this->creaQuota($anna, ['importo' => 30]);
        $aMano = $this->creaQuota($anna, ['importo' => 70, 'anno' => OraItaliana::oggi()->year + 1]);
        Movimento::create(['associazione_id' => $this->associazione->id, 'tipo' => 'entrata', 'importo' => 70, 'data' => OraItaliana::oggi()->toDateString(), 'descrizione' => 'Bonifico corso', 'metodo' => 'bonifico']);
        $oggi = OraItaliana::oggi()->format('d/m/Y');
        $this->post(route('banca.importa'), ['file' => $this->csv("$oggi;Bonifico da BIANCHI LUCIA;;30,00", "$oggi;Bonifico da BIANCHI LUCIA;;45,00", "$oggi;Verdi Anna;;30,00", "$oggi;Verdi Anna;;70,00")])->assertSessionHasNoErrors();

        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');

        $this->assertNotNull($verdi->refresh()->data_pagamento);
        foreach ([$rata, $nuova, $aMano] as $quota) {
            $this->assertNull($quota->refresh()->data_pagamento);
        }
        $this->assertSame(4, Movimento::query()->count());
        // Nell'elenco la voce preselezionata è il movimento, non la quota dubbia
        $righe = RigaBanca::query()->where('stato', RigaBanca::STATO_NUOVA)->get();
        $this->assertCount(3, $righe);
        foreach (app(AbbinamentoBanca::class)->proposte($righe) as $proposte) {
            $this->assertSame(['movimento', 'quota'], array_map(fn (array $p) => strtok($p['valore'], ':'), $proposte));
        }
    }

    public function test_una_prenotazione_pagata_crea_il_dubbio_e_la_quota_resta_fra_le_proposte(): void
    {
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']);
        $quota = $this->creaQuota($socio, ['importo' => 30]);
        // Nove quote di altri, già registrate, e una prenotazione che non dice chi ha pagato
        foreach (['Verdi', 'Neri', 'Gialli', 'Rossi', 'Viola', 'Blu', 'Rosa', 'Grigi', 'Marroni'] as $cognome) {
            app(PaymentService::class)->registerOfflinePayment($this->creaQuota($this->creaSocio(['nome' => 'Ugo', 'cognome' => $cognome]), ['importo' => 30]), 'bonifico', OraItaliana::oggi()->toDateString());
        }
        $prenotazione = Movimento::create(['associazione_id' => $this->associazione->id, 'tipo' => 'entrata', 'importo' => 30, 'data' => OraItaliana::giorno()->subDays(4)->toDateString(), 'descrizione' => 'Prenotazione ABC123 — Cena sociale', 'metodo' => 'manuale', 'origine_type' => (new Prenotazione)->getMorphClass(), 'origine_id' => (string) Str::uuid()]);
        $this->post(route('banca.importa'), ['file' => $this->csv(OraItaliana::oggi()->format('d/m/Y').';Bonifico da BIANCHI LUCIA;;30,00')])->assertSessionHasNoErrors();

        $this->post(route('banca.abbina-sicure'));
        $this->assertNull($quota->refresh()->data_pagamento);
        $valori = array_column(app(AbbinamentoBanca::class)->proposte(RigaBanca::query()->get())[RigaBanca::query()->value('id')], 'valore');
        $this->assertCount(8, $valori);
        $this->assertSame(['movimento:'.$prenotazione->id, 'quota:'.$quota->id], [$valori[0], $valori[7]]);

        // Una donazione anonima lascia il dubbio, quella di un altro e le quote degli altri no
        $prenotazione->update(['origine_type' => (new Donazione)->getMorphClass(), 'descrizione' => 'Donazione — Anonimo']);
        $this->post(route('banca.abbina-sicure'));
        $this->assertNull($quota->refresh()->data_pagamento);
        $prenotazione->update(['descrizione' => 'Donazione — Mario Rossi']);
        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');
        $this->assertNotNull($quota->refresh()->data_pagamento);
    }

    public function test_legge_camt_e_rifiuta_i_file_estranei(): void
    {
        $voce = fn (string $segno, string $importo) => "<Ntry><Amt Ccy=\"EUR\">$importo</Amt><CdtDbtInd>$segno</CdtDbtInd><BookgDt><Dt>2026-03-01</Dt></BookgDt><NtryDtls><TxDtls><RltdPties><Dbtr><Nm>Mario Rossi</Nm></Dbtr></RltdPties><RmtInf><Ustrd>Donazione</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry>";
        $xml = '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt><Stmt>'.$voce('CRDT', '50.00').$voce('DBIT', '7.10').'</Stmt></BkToCstmrStmt></Document>';
        $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->createWithContent('e.xml', $xml)])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('righe_banca', ['importo' => 50, 'descrizione' => 'Mario Rossi Donazione']);
        $this->assertDatabaseHas('righe_banca', ['importo' => -7.1]);

        $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->createWithContent('e.xml', '<!DOCTYPE a><a/>')])->assertSessionHasErrors('file');
        $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->createWithContent('e.csv', "a;b\n1;2")])->assertSessionHasErrors('file');
        $this->actingAs($this->creaUtenteSenzaPermessi())->get(route('banca.index'))->assertForbidden();
    }

    public function test_se_il_movimento_si_elimina_la_riga_torna_da_abbinare(): void
    {
        $fattura = FatturaRicevuta::create(['fornitore' => 'Tipografia', 'numero' => '7', 'data' => OraItaliana::giorno()->subDays(3), 'totale' => 50]);
        $data = OraItaliana::giorno()->subDay()->format('d/m/Y');
        $this->post(route('banca.importa'), ['file' => $this->csv("$data;Bonifico a Tipografia;-50,00;", "$data;Canone conto;-4,50;")])->assertSessionHasNoErrors();
        $riga = RigaBanca::query()->where('importo', -50)->sole();
        $canone = RigaBanca::query()->where('importo', -4.5)->sole();

        $this->post(route('banca.abbina', $riga), ['proposta' => 'ricevuta:'.$fattura->id])->assertSessionHasNoErrors();
        $this->post(route('banca.movimento', $canone), ['descrizione' => 'Canone'])->assertSessionHasNoErrors();
        app(FattureService::class)->annullaPagamento($fattura->refresh());

        $this->assertSame([RigaBanca::STATO_NUOVA, null], [$riga->refresh()->stato, $riga->movimento_id]);
        $this->assertSame(RigaBanca::STATO_ABBINATA, $canone->refresh()->stato);
        // E si può abbinare di nuovo
        $this->post(route('banca.abbina', $riga), ['proposta' => 'ricevuta:'.$fattura->id])->assertSessionHasNoErrors();
        $this->assertNotNull($riga->refresh()->movimento_id);

        $this->delete(route('prima-nota.destroy', $canone->movimento_id))->assertSessionHasNoErrors();
        $this->assertSame(RigaBanca::STATO_NUOVA, $canone->refresh()->stato);
    }

    public function test_un_deadlock_sulla_ricevuta_o_in_prima_nota_annulla_tutto_e_non_manda_email(): void
    {
        Notification::fake();
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']);
        $quota = $this->creaQuota($socio, ['importo' => 30]);
        $this->post(route('banca.importa'), ['file' => $this->csv(OraItaliana::oggi()->format('d/m/Y').';Bianchi Lucia;;30,00')]);
        $riga = RigaBanca::query()->sole();
        $abbina = fn () => $this->post(route('banca.abbina', $riga), ['proposta' => 'quota:'.$quota->id]);

        foreach ([Ricevuta::class, Movimento::class] as $modello) {
            $evento = 'eloquent.creating: '.$modello;
            Event::listen($evento, fn () => throw new QueryException('mysql', 'insert', [], new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction')));
            $abbina()->assertStatus(500);
            Event::forget($evento);

            $this->assertNull($quota->refresh()->data_pagamento, $modello);
            $this->assertSame([RigaBanca::STATO_NUOVA, null], [$riga->refresh()->stato, $riga->movimento_id], $modello);
            $this->assertSame([0, 0], [Ricevuta::query()->count(), Movimento::query()->count()], $modello);
        }
        Notification::assertNothingSent();

        $abbina()->assertSessionHasNoErrors();
        $this->assertNotNull($riga->refresh()->movimento_id);
        Notification::assertSentToTimes($socio, PagamentoQuotaNotification::class, 1);
    }

    public function test_le_fatture_emesse_e_ricevute_si_propongono_e_si_saldano(): void
    {
        $emessa = FatturaEmessa::query()->create(['associazione_id' => $this->associazione->id, 'data' => '2027-03-01', 'righe' => [], 'aliquota_iva' => 0, 'cliente' => ['nome' => 'Comune di Bracciano']]);
        $emessa->forceFill(['stato' => FatturaEmessa::STATO_EMESSA, 'anno' => 2027, 'numero' => 3, 'totale' => 250])->saveQuietly();
        $ricevuta = FatturaRicevuta::query()->create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Tipografia Lunare', 'numero' => 'A/77', 'data' => '2027-03-01', 'totale' => 80]);
        $this->post(route('banca.importa'), ['file' => $this->csv('05/03/2027;Bonifico COMUNE DI BRACCIANO;;250,00', '06/03/2027;Pagamento TIPOGRAFIA LUNARE;80,00;')])->assertSessionHasNoErrors();
        [$entrata, $uscita] = [RigaBanca::query()->where('importo', '>', 0)->sole(), RigaBanca::query()->where('importo', '<', 0)->sole()];

        $proposte = app(AbbinamentoBanca::class)->proposte(RigaBanca::query()->get());
        $this->assertSame([['emessa:'.$emessa->id, true]], array_map(fn (array $v): array => [$v['valore'], $v['sicura']], $proposte[$entrata->id]));
        $this->assertSame([['ricevuta:'.$ricevuta->id, true]], array_map(fn (array $v): array => [$v['valore'], $v['sicura']], $proposte[$uscita->id]));

        // Una fattura non paga una riga con il segno opposto
        $this->post(route('banca.abbina', $uscita), ['proposta' => 'emessa:'.$emessa->id])->assertSessionHasErrors();
        $this->assertNull($emessa->fresh()->incassata_il);

        $this->post(route('banca.abbina', $entrata), ['proposta' => 'emessa:'.$emessa->id])->assertSessionHasNoErrors();
        $this->post(route('banca.abbina', $uscita), ['proposta' => 'ricevuta:'.$ricevuta->id])->assertSessionHasNoErrors();
        $this->assertSame(['2027-03-05', '2027-03-06'], [$emessa->fresh()->incassata_il->toDateString(), $ricevuta->fresh()->pagata_il->toDateString()]);
        $this->assertSame([$entrata->fresh()->movimento_id, $uscita->fresh()->movimento_id], [
            Movimento::query()->where('origine_id', $emessa->id)->sole()->id, Movimento::query()->where('origine_id', $ricevuta->id)->sole()->id,
        ]);
    }

    public function test_una_quota_pagata_nel_frattempo_non_si_paga_due_volte(): void
    {
        $quota = $this->creaQuota($this->creaSocio(), ['importo' => 25, 'data_pagamento' => null]);
        $this->post(route('banca.importa'), ['file' => $this->csv('05/03/2027;Bonifico;;25,00')])->assertSessionHasNoErrors();
        $quota->forceFill(['stato' => Quota::STATO_PAGATA, 'data_pagamento' => '2027-03-04'])->save();
        $riga = RigaBanca::query()->sole();
        $this->post(route('banca.abbina', $riga), ['proposta' => 'quota:'.$quota->id])->assertSessionHasErrors(['riga' => 'La quota risulta già pagata.']);
        $this->assertNull($riga->fresh()->movimento_id);
        $this->assertSame(0, Movimento::query()->count());
    }

    public function test_un_camt_rotto_si_rifiuta_e_le_voci_senza_data_o_importo_si_saltano(): void
    {
        $lettura = app(LetturaEstrattoConto::class);
        $file = function (string $xml): string {
            $percorso = tempnam(sys_get_temp_dir(), 'camt');
            file_put_contents($percorso, $xml);

            return $percorso;
        };
        $voce = fn (string $data, string $importo): string => "<Ntry><Amt Ccy=\"EUR\">{$importo}</Amt><CdtDbtInd>CRDT</CdtDbtInd><BookgDt><Dt>{$data}</Dt></BookgDt><AddtlNtryInf>Prova</AddtlNtryInf></Ntry>";
        $documento = fn (string $voci): string => '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><Stmt>'.$voci.'</Stmt></BkToCstmrStmt></Document>';

        foreach (['', '<Document', '<Document xmlns="urn:altro"/>', '<!DOCTYPE x>'.$documento('')] as $rotto) {
            try {
                $lettura->leggi($file($rotto), 'xml');
                $this->fail('Accettato: '.$rotto);
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $righe = $lettura->leggi($file($documento($voce('', '10.00').$voce('2027-03-05', '0.00').$voce('2027-03-06', '12.50'))), 'xml');
        $this->assertSame([['2027-03-06', 12.5]], array_map(fn (array $r): array => [$r['data'], $r['importo']], $righe));
    }

    public function test_dal_csv_di_un_conto_online_restano_solo_gli_euro_arrivati(): void
    {
        $csv = "Data;Descrizione;Lordo;Commissione;Netto;Stato;Valuta\n01/03/2027;Buona;10,00;-0,50;9,50;Completato;EUR\n02/03/2027;In attesa;20,00;0,00;20,00;In sospeso;EUR\n03/03/2027;Dollari;30,00;0,00;30,00;Completato;USD\n;Senza data;40,00;0,00;40,00;Completato;EUR";
        $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->createWithContent('attivita.csv', $csv)])->assertSessionHasNoErrors();
        $this->assertSame(['-0.50', '10.00'], RigaBanca::query()->orderBy('importo')->pluck('importo')->map(fn ($i): string => number_format((float) $i, 2, '.', ''))->all());
    }

    public function test_senza_file_senza_scelta_o_senza_permessi_non_si_fa_nulla(): void
    {
        $this->post(route('banca.importa'))->assertSessionHasErrors('file');
        $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->create('foto.jpg', 5)])->assertSessionHasErrors('file');
        $this->post(route('banca.importa'), ['file' => $this->csv('05/03/2027;Bonifico;;25,00')])->assertSessionHasNoErrors();
        $riga = RigaBanca::query()->sole();
        $this->post(route('banca.abbina', $riga))->assertSessionHasErrors('proposta');
        $this->post(route('banca.abbina', $riga), ['proposta' => 'utente:'.$riga->id])->assertSessionHasErrors('proposta');
        $this->actingAs($this->creaUtenteSenzaPermessi());
        $this->post(route('banca.donazione', $riga), ['donatore_nome' => 'Ada'])->assertForbidden();
        $this->post(route('banca.abbina', $riga), ['proposta' => 'quota:'.$riga->id])->assertForbidden();
        $this->assertSame([RigaBanca::STATO_NUOVA, 0], [$riga->fresh()->stato, Movimento::query()->count()]);
    }
}
