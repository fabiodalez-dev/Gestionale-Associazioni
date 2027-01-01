<?php

namespace Tests\Feature\quote_pagamenti;

use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\RigaBanca;
use App\Notifications\Economia\SollecitoQuotaNotification;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Pagamenti\BonificoQuota;
use App\Settings\BonificoSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bonifico con codice in causale e QR: impostazioni, pagina di pagamento,
 * contenuto del QR, solleciti e abbinamento con l'estratto conto.
 */
class BonificoQuotaTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private const IBAN = 'IT60X0542811101000000123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function attiva(): void
    {
        $this->associazione->impostazioni(BonificoSettings::class)->aggiorna(['attivo' => true, 'iban' => self::IBAN, 'intestatario' => 'Circolo Prova APS']);
    }

    /** @param array<string, mixed> $dati */
    private function quota(string $nome, string $cognome, array $dati = []): Quota
    {
        return $this->creaQuota($this->creaSocio(['nome' => $nome, 'cognome' => $cognome]), $dati + [
            'importo' => '30.00', 'payment_token' => bin2hex(random_bytes(32)), 'payment_token_expires' => now()->addHours(72),
        ]);
    }

    public function test_si_attiva_dalle_impostazioni_solo_con_un_iban_valido(): void
    {
        $quota = $this->quota('Anna', 'Bianchi');
        $this->get(route('pagamento.show', $quota->payment_token))->assertOk()->assertDontSee('data-bonifico', false);

        $dati = ['paypal_mode' => 'sandbox', 'valuta' => 'EUR', 'bonifico_attivo' => '1'];
        $this->put(route('quote.impostazioni.update'), $dati)->assertSessionHasErrors('bonifico_iban');
        $this->put(route('quote.impostazioni.update'), $dati + ['bonifico_iban' => 'IT60X0542811101000000123457'])->assertSessionHasErrors('bonifico_iban');
        $this->put(route('quote.impostazioni.update'), $dati + ['bonifico_iban' => 'IT60 X054 2811 1010 0000 0123 456'])->assertSessionHasNoErrors();
        $this->assertSame(self::IBAN, $this->associazione->fresh()->impostazioni(BonificoSettings::class)->iban);
        $this->get(route('quote.impostazioni.edit'))->assertOk()->assertSee(self::IBAN);

        $this->get(route('pagamento.show', $quota->payment_token))->assertOk()
            ->assertSee('IT60 X054 2811 1010 0000 0123 456')->assertSee($quota->codice_pagamento.' Quota '.$quota->anno.' Bianchi Anna')
            ->assertSee('data:image/svg+xml;base64,', false)->assertDontSee('Nessun metodo di pagamento');

        // Link scaduto o quota pagata: niente coordinate
        $quota->update(['payment_token_expires' => now()->subHour()]);
        $this->get(route('pagamento.show', $quota->payment_token))->assertDontSee('data-bonifico', false);
    }

    public function test_contenuto_del_qr_e_codici(): void
    {
        $this->attiva();
        $servizio = app(BonificoQuota::class);
        $quota = $this->quota('Anna', 'Bianchi', ['importo' => '1234.50']);
        $this->assertMatchesRegularExpression('/^[2-9A-HJKMNP-TV-Z]{8}$/', $quota->codice_pagamento);
        $this->assertSame(
            "BCD\n002\n1\nSCT\n\nCircolo Prova APS\n".self::IBAN."\nEUR1234.50\n\n\n{$quota->codice_pagamento} Quota {$quota->anno} Bianchi Anna",
            $servizio->contenutoQr($servizio->coordinate($quota)),
        );

        // Quota nata prima dei codici: lo riceve una volta sola
        Quota::query()->whereKey($quota->id)->update(['codice_pagamento' => null]);
        $codice = $quota->fresh()->codicePagamento();
        $this->assertSame(8, strlen($codice));
        $this->assertSame($codice, $quota->fresh()->codice_pagamento);

        $mail = (new SollecitoQuotaNotification($quota->fresh()))->toMail($quota->socio);
        $this->assertStringContainsString($codice, implode(' ', $mail->introLines));

        $quota->update(['data_pagamento' => OraItaliana::giorno()]);
        $this->assertNull($servizio->coordinate($quota));
        PaymentGatewaySetting::query()->updateOrCreate(['associazione_id' => $this->associazione->id], ['valuta' => 'CHF']);
        $this->assertNull($servizio->coordinate($this->quota('Ugo', 'Neri')));
    }

    public function test_il_codice_abbina_anche_se_paga_un_altra_persona(): void
    {
        $figlia = $this->quota('Giulia', 'Verdi');
        $padre = $this->quota('Marco', 'Rossi');
        $codice = $figlia->codice_pagamento;
        $servizio = app(AbbinamentoBanca::class);
        // Il padre paga la quota della figlia; la banca spezza il codice
        $servizio->importa([['data' => OraItaliana::oggi()->toDateString(), 'importo' => 30.0, 'descrizione' => 'BONIF. DA ROSSI MARCO CAUS. '.substr($codice, 0, 5).' '.substr($codice, 5).' QUOTA']], 'estratto.csv', $this->admin);

        $riga = RigaBanca::query()->sole();
        $proposte = $servizio->proposte(RigaBanca::query()->get())[$riga->id];
        $this->assertSame('quota:'.$figlia->id, $proposte[0]['valore']);
        $this->assertTrue($proposte[0]['sicura']);
        $this->assertSame(1, $servizio->abbinaSicure($this->admin));
        $this->assertTrue($figlia->fresh()->isPagata());
        $this->assertFalse($padre->fresh()->isPagata());
    }

    public function test_un_importo_diverso_non_si_abbina_con_il_codice(): void
    {
        $quota = $this->quota('Giulia', 'Verdi');
        $servizio = app(AbbinamentoBanca::class);
        $servizio->importa([['data' => OraItaliana::oggi()->toDateString(), 'importo' => 25.0, 'descrizione' => $quota->codice_pagamento]], 'estratto.csv', $this->admin);
        $this->assertSame(0, $servizio->abbinaSicure($this->admin));
        $this->assertFalse($quota->fresh()->isPagata());
    }

    public function test_il_codice_di_un_altra_quota_ferma_l_abbinamento_per_nome(): void
    {
        $pagata = $this->quota('Marco', 'Rossi', ['anno' => 2025]);
        $aperta = $this->creaQuota($pagata->socio, ['anno' => 2026, 'importo' => '30.00']);
        $pagata->update(['data_pagamento' => OraItaliana::giorno()]);
        $servizio = app(AbbinamentoBanca::class);
        // Paga due volte la quota vecchia: quella nuova si propone, ma decide una persona
        $servizio->importa([['data' => OraItaliana::oggi()->toDateString(), 'importo' => 30.0, 'descrizione' => 'BONIFICO ROSSI MARCO '.$pagata->codice_pagamento]], 'estratto.csv', $this->admin);
        $proposte = collect($servizio->proposte(RigaBanca::query()->get())[RigaBanca::query()->sole()->id]);
        $this->assertFalse($proposte->firstWhere('valore', 'quota:'.$aperta->id)['sicura']);
        $this->assertSame(0, $servizio->abbinaSicure($this->admin));
    }
}
