<?php

namespace Tests\Feature\Sistema;

use App\Models\Accesso;
use App\Models\Account;
use App\Models\DocumentoVerificabile;
use App\Models\Donazione;
use App\Models\DonazioneRicorrente;
use App\Models\EmailLog;
use App\Models\EstrattoContoRiga;
use App\Models\Evento;
use App\Models\Movimento;
use App\Models\PagamentoDaVerificare;
use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use App\Models\PresenzaSede;
use App\Models\Proposta;
use App\Models\Socio;
use App\Notifications\Economia\RicevutaDonazioneNotification;
use App\Services\Economia\EstrattoContoService;
use App\Services\Economia\PrevisioneCassa;
use App\Services\Economia\PrimaNotaService;
use App\Services\Economia\RiepilogoDonazioni;
use App\Services\Economia\TracciatoErogazioni;
use App\Services\Membri\RegistroPresenzeService;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Relazioni\BilancioSocialeService;
use App\Services\Relazioni\StatisticheAnnualiService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/**
 * Pagamenti, check-in, ingressi ed email hanno l'istante vero in UTC: pagine,
 * ricevute, prima nota ed elenchi per periodo usano l'ora e il giorno che
 * erano in Italia.
 */
class IstantiOraItalianaTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    /** Le 00:30 del 1° gennaio 2027 in Italia. */
    private const CAPODANNO = '2026-12-31 23:30:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-10 09:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        session(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $dati */
    private function prenotazione(array $dati = []): Prenotazione
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Cena sociale', 'capienza' => 50]);
        $socio = $this->creaSocio(['stato' => Socio::STATO_ATTIVO]);

        $account = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $account->forceFill(['socio_id' => $socio->id])->save();

        return Prenotazione::factory()->create($dati + [
            'associazione_id' => $this->associazione->id, 'evento_id' => $evento->id,
            'account_id' => $account->id,
            'stato' => Prenotazione::STATO_CONFERMATA, 'prezzo_unitario' => 25, 'importo_totale' => 25, 'gateway' => 'stripe', 'pagata_at' => self::CAPODANNO,
        ]);
    }

    /** @param array<string, mixed> $dati */
    private function donazione(array $dati = []): Donazione
    {
        return Donazione::factory()->pagata()->create($dati + ['associazione_id' => $this->associazione->id, 'importo' => 50, 'donatore_nome' => 'Ada Donatrice', 'donatore_codice_fiscale' => 'RSSDAA80A41F205X', 'pagata_at' => self::CAPODANNO]);
    }

    #[TestWith(['2027-06-30 22:30:00', '2027-07-01 00:30'])]
    #[TestWith(['2026-12-31 23:30:00', '2027-01-01 00:30'])]
    #[TestWith(['2026-12-31 22:59:59', '2026-12-31 23:59'])]
    #[TestWith(['2027-07-01 00:00:00', '2027-07-01 02:00'])]
    public function test_un_istante_diventa_ora_italiana(string $utc, string $italiana): void
    {
        $istante = Carbon::parse($utc);
        $this->assertSame($italiana, OraItaliana::di($istante)->format('Y-m-d H:i'));
        // L'originale non si muove, e resta lo stesso istante
        $this->assertSame($utc, $istante->format('Y-m-d H:i:s'));
        $this->assertTrue(OraItaliana::di($istante)->equalTo($istante));
        $this->assertNull(OraItaliana::di(null));
    }

    public function test_periodo_e_anno_hanno_gli_estremi_dei_giorni_italiani(): void
    {
        $scrivi = fn (array $p): array => array_map(fn (Carbon $c): string => $c->format('Y-m-d H:i:s T'), $p);
        $this->assertSame(['2027-06-30 22:00:00 UTC', '2027-07-31 21:59:59 UTC'], $scrivi(OraItaliana::periodo('2027-07-01', Carbon::parse('2027-07-31 15:00'))));
        // Il giorno in cui cambia l'ora dura 23 ore
        $this->assertSame(['2027-03-27 23:00:00 UTC', '2027-03-28 21:59:59 UTC'], $scrivi(OraItaliana::periodo('2027-03-28', '2027-03-28')));
        $this->assertSame(['2026-12-31 23:00:00 UTC', '2027-12-31 22:59:59 UTC'], $scrivi(OraItaliana::anno(2027)));
    }

    public function test_una_prenotazione_pagata_a_capodanno_e_dell_anno_nuovo(): void
    {
        $prenotazione = $this->prenotazione();
        app(PrimaNotaService::class)->registraIncassoPrenotazioneBestEffort($prenotazione);
        app(EstrattoContoService::class)->sincronizzaPrenotazione($prenotazione);
        $ricevuta = app(RicevutaService::class)->emettiPerPrenotazione($prenotazione);

        $this->assertSame('2027-01-01', Movimento::query()->where('origine_id', $prenotazione->id)->sole()->data->toDateString());
        $this->assertSame('2027-01-01', EstrattoContoRiga::query()->where('origine_id', $prenotazione->id)->where('tipo', EstrattoContoRiga::TIPO_PAGAMENTO)->sole()->data->toDateString());
        $this->assertSame([2027, '2027-01-01'], [(int) $ricevuta?->anno, $ricevuta?->data_pagamento?->toDateString()]);
    }

    public function test_anche_un_acconto_prende_il_giorno_italiano(): void
    {
        $prenotazione = $this->prenotazione(['pagata_at' => null, 'stato' => Prenotazione::STATO_IN_ATTESA_PAGAMENTO]);
        $acconto = PagamentoPrenotazione::query()->forceCreate(['associazione_id' => $this->associazione->id, 'prenotazione_id' => $prenotazione->id, 'tipo' => 'acconto', 'importo' => 10, 'gateway' => 'stripe', 'pagato_at' => self::CAPODANNO]);
        app(PrimaNotaService::class)->registraPagamentoPrenotazioneBestEffort($acconto);

        $this->assertSame('2027-01-01', Movimento::query()->where('origine_id', $acconto->id)->sole()->data->toDateString());
        $this->assertSame(2027, (int) app(RicevutaService::class)->emettiPerPrenotazione($prenotazione, $acconto->id)?->anno);
        $this->assertSame([10.0, 0.0], [$this->incassato('2027-01'), $this->incassato('2026-12')]);
    }

    private function incassato(string $mese): float
    {
        $primo = Carbon::parse($mese.'-01');

        return Prenotazione::incassato(Prenotazione::query(), [$primo->copy()->startOfMonth(), $primo->copy()->endOfMonth()]);
    }

    public function test_l_incassato_del_mese_segue_il_calendario_italiano(): void
    {
        $this->prenotazione();
        $this->assertSame([25.0, 0.0, 25.0], [$this->incassato('2027-01'), $this->incassato('2026-12'), Prenotazione::incassato(Prenotazione::query())]);
    }

    public function test_una_donazione_di_capodanno_e_dell_anno_nuovo(): void
    {
        $donazione = $this->donazione();
        app(PrimaNotaService::class)->registraDonazioneBestEffort($donazione);

        $this->assertSame('2027-01-01', Movimento::query()->where('origine_id', $donazione->id)->sole()->data->toDateString());
        $ricevuta = app(RicevutaService::class)->emettiPerDonazione($donazione);
        $this->assertSame([2027, '2027-01-01'], [(int) $ricevuta?->anno, $ricevuta?->data_pagamento?->toDateString()]);
        $this->assertSame([1, 0], array_map(fn (int $anno): int => app(RiepilogoDonazioni::class)->donatori($this->associazione->id, $anno)->count(), [2027, 2026]));
        $this->assertSame([50.0, 0.0], array_map(fn (int $anno): float => app(StatisticheAnnualiService::class)->metriche($anno)['donazioni'], [2027, 2026]));
        $this->assertStringContainsString('01/01/2027', (string) json_encode((new RicevutaDonazioneNotification($donazione))->toMail($donazione)->toArray(), JSON_UNESCAPED_SLASHES));
    }

    public function test_le_donazioni_dei_bordi_restano_nel_loro_anno(): void
    {
        // Scritta a mano con la sola data, e l'ultimo istante dell'anno in Italia
        $this->donazione(['pagata_at' => '2027-01-01', 'donatore_email' => 'a@example.test']);
        $this->donazione(['pagata_at' => '2026-12-31 22:59:59', 'donatore_email' => 'b@example.test']);
        $email = fn (int $anno): array => app(RiepilogoDonazioni::class)->donatori($this->associazione->id, $anno)->pluck('email')->all();
        $this->assertSame([['a@example.test'], ['b@example.test']], [$email(2027), $email(2026)]);
    }

    public function test_il_tracciato_mette_il_rimborso_nell_anno_italiano_della_donazione(): void
    {
        $this->donazione(['rimborsata_il' => '2028-02-01']);
        // Nell'anno del pagamento il rimborso è già tolto dal totale
        $this->assertSame([], app(TracciatoErogazioni::class)->rimborsi($this->associazione->id, 2027)->all());
        $this->assertSame([2027], app(TracciatoErogazioni::class)->rimborsi($this->associazione->id, 2028)->pluck('anno')->all());
    }

    public function test_l_elenco_donazioni_mostra_l_ora_italiana_solo_quando_c_e(): void
    {
        $this->donazione();
        $this->donazione(['pagata_at' => '2027-02-03', 'gateway' => 'bonifico']);
        $this->get(route('donazioni.index'))->assertOk()->assertSee('01/01/2027 00:30')->assertSee('03/02/2027')->assertDontSee('03/02/2027 0');
    }

    public function test_la_previsione_parte_dal_giorno_italiano_della_donazione_ricorrente(): void
    {
        DonazioneRicorrente::query()->forceCreate(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Ada', 'donatore_email' => 'a@example.test', 'importo' => 10, 'frequenza' => 'month', 'stato' => DonazioneRicorrente::STATO_ATTIVA, 'created_at' => '2027-02-14 23:30:00']);
        $date = (string) json_encode(app(PrevisioneCassa::class)->calcola(1));
        $this->assertStringContainsString('2027-03-15', $date);
        $this->assertStringNotContainsString('2027-03-14', $date);
    }

    public function test_il_riepilogo_presenze_conta_giorno_e_ora_italiani(): void
    {
        foreach (['2027-02-28 23:10:00', '2027-03-01 22:59:00', '2027-03-01 23:00:00'] as $istante) {
            PresenzaSede::query()->create(['associazione_id' => $this->associazione->id, 'metodo' => PresenzaSede::METODO_OSPITE, 'nome_ospite' => 'Ospite', 'entrata_at' => $istante]);
        }
        $riepilogo = app(RegistroPresenzeService::class)->riepilogo(null, Carbon::parse('2027-03-01'), Carbon::parse('2027-03-01'));
        $this->assertSame([2, ['2027-03-01' => 2], 1, 1], [$riepilogo['totale'], $riepilogo['per_giorno'], $riepilogo['per_fascia'][0], $riepilogo['per_fascia'][23]]);
        $this->assertCount(2, $this->get(route('presenze-sede.index', ['da' => '2027-03-01', 'a' => '2027-03-01']))->assertOk()->viewData('ultimi'));
    }

    public function test_il_registro_email_filtra_e_mostra_l_ora_italiana(): void
    {
        foreach (['prima' => '2027-02-28 22:59:59', 'dentro' => '2027-02-28 23:30:00', 'dopo' => '2027-03-01 23:00:00'] as $oggetto => $istante) {
            $log = EmailLog::query()->forceCreate(['associazione_id' => $this->associazione->id, 'to_email' => 'a@example.test', 'subject' => $oggetto, 'status' => EmailLog::STATUS_SENT, 'sent_at' => $istante]);
            if ($oggetto === 'dentro') {
                $this->getJson(route('email-log.show', $log))->assertOk()->assertJsonPath('log.sent_at', '01/03/2027 00:30');
            }
        }
        $oggetti = fn (array $filtri): array => $this->get(route('email-log.index', $filtri))->assertOk()->viewData('logs')->pluck('subject')->all();
        $this->assertSame(['dentro'], $oggetti(['from' => '2027-03-01', 'to' => '2027-03-01']));
        $this->assertSame(['dentro', 'prima'], $oggetti(['to' => '2027-03-01']));
        // Un valore che non è una data si ignora
        $this->assertCount(3, $oggetti(['from' => 'domani']));
        $this->assertCount(3, $oggetti(['to' => ['2027-03-01']]));
    }

    public function test_check_in_e_pagamento_nell_elenco_e_nel_file(): void
    {
        $prenotazione = $this->prenotazione(['checkin_at' => '2027-03-05 20:15:00']);
        $this->get(route('eventi.prenotazioni.index', $prenotazione->evento_id))->assertOk()->assertSee('21:15')->assertDontSee('20:15');
        $file = $this->get(route('eventi.prenotazioni.export', $prenotazione->evento_id))->assertOk()->streamedContent();
        $this->assertStringContainsString('05/03/2027 21:15', $file);
        $this->assertStringContainsString('01/01/2027 00:30', $file);
    }

    public function test_le_proposte_del_bilancio_sociale_seguono_l_anno_italiano(): void
    {
        Proposta::query()->forceCreate(['associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id, 'titolo' => 'Panchine', 'testo' => 'Nuove', 'categoria' => 'altro', 'destinatario' => 'direttivo', 'stato' => Proposta::STATO_ACCOLTA, 'created_at' => self::CAPODANNO, 'esito_at' => self::CAPODANNO]);
        foreach ([2027 => 1, 2026 => 0] as $anno => $quante) {
            $dati = (string) json_encode(app(BilancioSocialeService::class)->calcola($this->associazione, $anno));
            $this->assertStringContainsString('"proposte_presentate":'.$quante, $dati);
            $this->assertStringContainsString('"proposte_accolte":'.$quante, $dati);
        }
    }

    public function test_il_registro_degli_accessi_si_filtra_per_giorno_italiano(): void
    {
        Accesso::factory()->create(['associazione_id' => $this->associazione->id, 'guard' => 'web', 'email_tentata' => 'mezzanotte@example.test'])
            ->forceFill(['created_at' => '2027-03-01 23:30:00'])->saveQuietly();
        foreach (['2027-03-02' => true, '2027-03-01' => false] as $giorno => $esce) {
            $pagina = $this->get(route('audit-accessi.index', ['dal' => $giorno, 'al' => $giorno]))->assertOk();
            $esce ? $pagina->assertSee('mezzanotte@example.test')->assertSee('02/03/2027 00:30') : $pagina->assertDontSee('mezzanotte@example.test');
        }
    }

    public function test_un_incasso_da_verificare_scritto_con_la_sola_data_non_ha_un_ora(): void
    {
        foreach (['2027-03-05' => 'a', '2027-03-06 08:15:00' => 'b'] as $quando => $codice) {
            PagamentoDaVerificare::query()->create([
                'associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id, 'gateway' => 'bonifico', 'transaction_id' => $codice,
                'importo' => 40, 'ricevuto_il' => $quando, 'stato' => PagamentoDaVerificare::STATO_DA_VERIFICARE,
            ]);
        }
        $this->get(route('quote.da-verificare'))->assertOk()->assertSee('05/03/2027')->assertDontSee('05/03/2027 0')->assertSee('06/03/2027 09:15');
    }

    public function test_una_ricevuta_ristampata_tiene_la_data_della_prima_volta(): void
    {
        $ricevuta = app(RicevutaService::class)->emettiPerDonazione($this->donazione());
        $this->assertNotNull($ricevuta);
        $ricevuta->forceFill(['emessa_at' => '2027-03-01 23:30:00'])->save();
        $testo = fn (?DocumentoVerificabile $verifica): string => view('email-conferme.ricevuta-pdf', [
            'ricevuta' => $ricevuta, 'quota' => null, 'associazione' => $this->associazione, 'socio' => null,
            'dati' => $ricevuta->datiStampa(null, null), 'verifica' => $verifica, 'verificaUrl' => null, 'qr' => null,
        ])->render();

        $this->assertStringContainsString('emessa il 02/03/2027', $testo(null));
        // Stampata prima della 0.26.0, con il giorno UTC
        $this->assertStringContainsString('emessa il 01/03/2027', $testo((new DocumentoVerificabile)->forceFill(['data_documento' => '2027-03-01'])));
    }
}
