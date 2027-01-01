<?php

namespace Tests\Feature\Soci;

use App\Exports\AnagraficaPro\AnagraficaProExport;
use App\Exports\AnagraficaPro\QuoteAnnoSheet;
use App\Exports\StoricoTesseramentoExport;
use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Pagamenti\PaymentService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Role;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/** Quote e pagamenti nella scheda del socio (#178). */
class SchedaSocioQuoteTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Notification::fake();
    }

    /** @param list<string> $permessi */
    private function utenteCon(array $permessi): Utente
    {
        Role::findOrCreate('ruolo_prova', 'web')->syncPermissions($permessi);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles(['ruolo_prova']);

        return $utente;
    }

    public function test_stato_calcolato_e_totale_versato_dai_pagamenti(): void
    {
        $socio = $this->creaSocio();
        $this->creaQuota($socio, ['importo' => 41, 'data_scadenza' => OraItaliana::giorno()->subMonth()->toDateString()]);
        $contanti = $this->creaQuota($socio, ['importo' => 33]);
        app(PaymentService::class)->registerOfflinePayment($contanti, 'contanti', OraItaliana::oggi()->toDateString());

        $this->actingAs($this->admin)->get(route('soci.show', $socio))->assertOk()
            ->assertSee(Quota::STATO_SCADUTA)
            ->assertSeeInOrder(['Versato totale', '€ 33,00']);
    }

    public function test_senza_quote_view_nessun_importo_nella_scheda(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, ['importo' => 987.65, 'anno' => 2019]);
        app(PaymentService::class)->registerOfflinePayment($quota, 'contanti', OraItaliana::oggi()->toDateString());
        $utente = $this->utenteCon(['soci.view']);

        foreach (['quote-tessere', 'tesseramento', 'storico'] as $tab) {
            $this->actingAs($utente)->get(route('soci.show', [$socio, 'tab' => $tab]))->assertOk()
                ->assertDontSee('987,65')->assertDontSee('Versato totale')->assertDontSee('Pagamento Quota');
        }
        $this->actingAs($utente)->get(route('soci.index'))->assertOk()->assertDontSee('Quote non pagate');

        $this->actingAs($this->admin)->get(route('soci.show', $socio))->assertSee('987,65')->assertSee('Pagamento Quota');
        $this->actingAs($this->admin)->get(route('soci.index'))->assertSee('Quote non pagate');
    }

    public function test_senza_quote_view_export_campagna_e_carnet_non_hanno_importi(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $socio = $this->creaSocio();
        // Pagata ma senza tessera: il socio resta nella campagna rinnovi
        $quota = $this->creaQuota($socio, ['importo' => 987.65, 'anno' => (int) OraItaliana::oggi()->year, 'data_pagamento' => OraItaliana::oggi()->toDateString()]);
        // Colonna rimasta indietro, come nelle quote pagate prima della 0.11.1
        Quota::query()->withoutGlobalScopes()->whereKey($quota->id)->toBase()->update(['stato' => Quota::STATO_DA_PAGARE]);
        $carnet = Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'nome' => 'Dieci ingressi',
            'ingressi_totali' => 10, 'ingressi_residui' => 10, 'data_acquisto' => OraItaliana::oggi()->toDateString(),
            'stato' => Carnet::STATO_ATTIVO, 'quota_id' => $quota->id,
        ]);
        $senza = $this->utenteCon(['soci.view', 'corsi.view', 'tessere.view']);

        foreach ([[$senza, false], [$this->admin, true]] as [$utente, $vede]) {
            Excel::fake();
            Excel::matchByRegex();
            $verifica = $vede ? 'assertSee' : 'assertDontSee';
            $this->actingAs($utente)->get(route('carnet.show', $carnet))->assertOk()->assertSee('Ingressi residui')->{$verifica}('987,65');
            $this->actingAs($utente)->get(route('campagna-rinnovi.index'))->assertOk()->assertSee('Stato campagna')->{$verifica}('987,65');
            $this->actingAs($utente)->get(route('export-import.index'))->assertOk()->{$verifica}('Quote '.OraItaliana::oggi()->year);

            $this->actingAs($utente)->get(route('export-import.export'))->assertOk();
            Excel::assertDownloaded('/^anagrafica_.*\.xlsx$/', function (AnagraficaProExport $export) use ($vede, $quota): bool {
                $fogli = array_values(array_filter($export->sheets(), fn (object $f) => $f instanceof QuoteAnnoSheet));
                $this->assertCount($vede ? 1 : 0, $fogli);
                if ($vede) {
                    $this->assertSame(Quota::STATO_PAGATA, $fogli[0]->map($quota->fresh())[5]);
                }

                return true;
            });
        }
    }

    public function test_senza_quote_view_l_excel_non_ha_quote(): void
    {
        $socio = $this->creaSocio();
        $this->creaQuota($socio, ['importo' => 987.65, 'anno' => 2019]);
        Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id, 'anno_validita' => 2026]);
        Excel::fake();

        $controlla = function (Utente $utente, int $colonne, array $anni) use ($socio): void {
            $this->actingAs($utente)->get(route('soci.storico-tesseramento.export', $socio))->assertOk();
            $nome = 'storico-tesseramento_'.Str::slug($socio->cognome.'-'.$socio->nome).'_'.OraItaliana::adesso()->format('Ymd_His').'.xlsx';
            Excel::assertDownloaded($nome, function (StoricoTesseramentoExport $export) use ($colonne, $anni): bool {
                $this->assertCount($colonne, $export->headings());
                $this->assertSame($anni, $export->collection()->pluck(0)->all());
                $this->assertCount($colonne, $export->collection()->first());

                return true;
            });
        };

        $this->freezeSecond();
        $controlla($this->admin, 9, [2026, 2019]);
        $controlla($this->utenteCon(['soci.view']), 5, [2026]);
    }

    public function test_le_azioni_dalla_scheda_tornano_alla_scheda(): void
    {
        $socio = $this->creaSocio();
        $scheda = route('soci.show', ['socio' => $socio, 'tab' => 'quote-tessere']);
        $dati = ['socio_id' => $socio->id, 'anno' => 2026, 'importo' => '30', 'data_scadenza' => OraItaliana::giorno()->addDays(60)->toDateString(), 'tipo' => 'Quota Associativa'];
        $this->configuraStripe();
        $this->actingAs($this->admin);

        $this->post(route('quote.store'), $dati + ['da' => 'socio'])->assertRedirect($scheda)->assertSessionHas('success');
        $quota = Quota::query()->sole();
        $this->put(route('quote.update', $quota), ['importo' => '35'] + $dati + ['da' => 'socio'])->assertRedirect($scheda);
        $this->assertSame('35.00', $quota->fresh()->importo);

        $this->followingRedirects()->post(route('quote.payment-link', $quota), ['da' => 'socio'])->assertOk()
            ->assertViewIs('soci.show')->assertSee('id="paymentLinkInput"', false);

        $paga = ['payment_method' => 'contanti', 'payment_date' => OraItaliana::oggi()->toDateString(), 'da' => 'socio'];
        $this->post(route('quote.pagamento', $quota), $paga)->assertRedirect($scheda);
        $this->followingRedirects()->post(route('quote.pagamento', $quota), $paga)->assertOk()
            ->assertViewIs('soci.show')->assertSee('data-pagamento-doppio', false)->assertSee('Registra comunque');

        $this->post(route('quote.destroy', $quota), ['_method' => 'DELETE', 'da' => 'socio'])->assertRedirect($scheda);
        $this->assertSame(0, Quota::query()->count());

        // Senza `da`, o con un valore qualsiasi, si torna all'elenco delle quote
        $this->post(route('quote.store'), $dati)->assertRedirect(route('quote.index'));
        $this->post(route('quote.store'), $dati + ['da' => 'https://example.test'])->assertRedirect(route('quote.index'));
    }

    public function test_dalla_scheda_la_quota_resta_del_socio_e_gli_errori_riaprono_il_tab(): void
    {
        $socio = $this->creaSocio();
        $altro = $this->creaSocio();
        $quota = $this->creaQuota($socio);
        $dati = ['anno' => 2026, 'importo' => '30', 'data_scadenza' => '2026-12-31', 'tipo' => 'Quota Associativa', '_form' => 'quota'];
        $this->actingAs($this->admin);

        $this->put(route('quote.update', $quota), $dati + ['socio_id' => $altro->id, 'da' => 'socio'])->assertSessionHasErrors('socio_id');
        $this->assertSame($socio->id, $quota->fresh()->socio_id);

        // data_scadenza è anche un campo dei documenti, e l'indirizzo chiedeva un altro tab
        $this->from(route('soci.show', [$socio, 'tab' => 'documenti']))->followingRedirects()
            ->post(route('quote.store'), ['data_scadenza' => 'non una data', 'socio_id' => $socio->id, 'da' => 'socio'] + $dati)->assertOk()
            ->assertSee('class="tab-pane fade show active" id="tab-quote-tessere"', false)
            ->assertDontSee('class="tab-pane fade show active" id="tab-documenti"', false)
            ->assertDontSee('non una data');

        // Dall'elenco delle quote il socio si può ancora cambiare
        $this->put(route('quote.update', $quota), $dati + ['socio_id' => $altro->id])->assertRedirect(route('quote.index'));
        $this->assertSame($altro->id, $quota->fresh()->socio_id);
    }

    public function test_filtri_riepilogo_e_csv_solo_del_socio(): void
    {
        $socio = $this->creaSocio(['cognome' => 'Rossi', 'nome' => 'Ada']);
        $altro = $this->creaSocio(['cognome' => 'Estraneo']);
        $this->creaQuota($socio, ['tipo' => 'Vecchia pagata', 'anno' => 2024, 'importo' => 10, 'data_pagamento' => '2024-02-01', 'data_scadenza' => '2024-03-01']);
        $this->creaQuota($socio, ['tipo' => 'Scaduta ieri', 'anno' => 2025, 'importo' => 20, 'data_scadenza' => OraItaliana::giorno()->subDay()->toDateString()]);
        $this->creaQuota($socio, ['tipo' => 'Futura', 'anno' => 2026, 'importo' => 40, 'data_scadenza' => OraItaliana::giorno()->addDays(90)->toDateString()]);
        $this->creaQuota($altro, ['tipo' => 'Di un altro', 'anno' => 2025, 'data_scadenza' => OraItaliana::giorno()->subDay()->toDateString()]);
        $this->actingAs($this->admin);

        $this->get(route('soci.show', [$socio, 'tab' => 'quote-tessere']))->assertOk()
            ->assertSeeInOrder(['data-riepilogo-quote', '€ 10,00', '€ 60,00', '€ 20,00'], false);
        $risposta = $this->get(route('soci.show', [$socio, 'tab' => 'quote-tessere', 'status' => Quota::STATO_SCADUTA]))->assertOk();
        $this->assertSame(['Scaduta ieri'], $risposta->viewData('quoteFiltrate')->pluck('tipo')->all());
        // Il riepilogo resta su tutte le quote
        $this->assertSame(60.0, $risposta->viewData('riepilogoQuote')['da_pagare']);

        $csv = $this->get(route('quote.export', ['socio' => $socio->id, 'status' => Quota::STATO_SCADUTA]))->assertOk();
        $this->assertStringContainsString('quote-rossi-ada-', (string) $csv->headers->get('content-disposition'));
        $testo = $csv->streamedContent();
        $this->assertStringContainsString('Scaduta ieri', $testo);
        $this->assertStringNotContainsString('Futura', $testo);
        $this->assertStringNotContainsString('Di un altro', $testo);

        $estraneo = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->get(route('quote.export', ['socio' => $estraneo->id]))->assertNotFound();
        // Un valore vuoto non diventa "tutti i soci"
        $this->get(route('quote.export').'?socio=')->assertNotFound();
    }

    public function test_azioni_secondo_i_permessi_e_pagante_del_minorenne(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $socio = $this->creaSocio(['data_nascita' => OraItaliana::giorno()->subYears(10)->toDateString(), 'tutore_nome' => 'Tina Tutrice', 'tutore_codice_fiscale' => 'RSSTNI80A41H501X']);
        $this->creaQuota($socio);
        $url = route('soci.show', [$socio, 'tab' => 'quote-tessere']);

        $this->actingAs($this->admin)->get($url)->assertOk()
            ->assertSee('data-quota-pay', false)->assertSee('Tina Tutrice')->assertSee('btnNuovaQuota', false);
        // Solo modifica: la finestra c'è, "Nuova quota" ed "Elimina" no
        $this->actingAs($this->utenteCon(['soci.view', 'quote.view', 'quote.update']))->get($url)->assertOk()
            ->assertSee('id="quotaModal"', false)->assertDontSee('id="btnNuovaQuota"', false)->assertDontSee('Eliminare definitivamente questa quota?');
        $this->actingAs($this->utenteCon(['soci.view', 'quote.view']))->get($url)->assertOk()
            ->assertDontSee('id="quotaModal"', false)->assertDontSee('data-quota-pay=', false);
    }
}
