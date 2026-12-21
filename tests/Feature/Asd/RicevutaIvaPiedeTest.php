<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\NotaFiscaleRicevuta;
use App\Services\Pagamenti\RicevutaService;
use App\Settings\AsdFiscoSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 6 — scorporo dell'IVA sulle ricevute delle quote
 * commerciali (solo con partita IVA e IVA attiva), nota commerciale e piede
 * configurabile. Le ricevute già emesse e quelle con la modalità spenta
 * stampano il piede di sempre, carattere per carattere.
 */
class RicevutaIvaPiedeTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    /** Piede del template prima della fase 6, con l'indentazione del PDF. */
    private const PIEDE_STORICO = "\n        Documento non valido ai fini fiscali se non accompagnato dalle registrazioni contabili dell'associazione.\n    </div>";

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->travelTo('2026-11-10 09:00:00');

        $this->associazione = Associazione::factory()->create(['nome' => 'Polisportiva Prova', 'partita_iva' => '01234567890']);
        $this->attivaAsd($this->associazione);
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function quota(array $attributi = []): Quota
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'codice_fiscale' => null]);

        return Quota::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'anno' => 2026,
            'importo' => 100,
            'tipo' => 'Corso di yoga',
            'categoria' => Quota::CATEGORIA_CORSO,
            'natura' => AsdFiscoSettings::NATURA_COMMERCIALE,
            'data_scadenza' => '2026-12-31',
            'data_pagamento' => '2026-11-05',
            'metodo_pagamento' => 'bonifico',
        ]);
    }

    private function emetti(Quota $quota): Ricevuta
    {
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota);
        $this->assertNotNull($ricevuta);

        return $ricevuta->refresh();
    }

    private function html(Ricevuta $ricevuta): string
    {
        $dati = null;
        View::composer('email-conferme.ricevuta-pdf', function ($view) use (&$dati): void {
            $dati ??= $view->getData();
        });
        app(RicevutaService::class)->pdfContent($ricevuta->fresh());
        $this->assertIsArray($dati);

        return view('email-conferme.ricevuta-pdf', $dati)->render();
    }

    public function test_scorporo_arrotondato_al_centesimo_con_la_somma_che_torna(): void
    {
        $casi = [
            [100.0, 22.0, 81.97, 18.03],
            [10.0, 22.0, 8.20, 1.80],
            [0.99, 22.0, 0.81, 0.18],
            [33.33, 10.0, 30.30, 3.03],
            [50.0, 4.0, 48.08, 1.92],
            [0.01, 22.0, 0.01, 0.0],
        ];

        foreach ($casi as [$totale, $aliquota, $imponibile, $imposta]) {
            $scorporo = NotaFiscaleRicevuta::scorporo($totale, $aliquota);
            $this->assertSame($imponibile, $scorporo['imponibile'], "imponibile di {$totale} al {$aliquota}%");
            $this->assertSame($imposta, $scorporo['imposta'], "imposta di {$totale} al {$aliquota}%");
            $this->assertSame(round($totale, 2), round($scorporo['imponibile'] + $scorporo['imposta'], 2));
        }
    }

    public function test_quota_commerciale_con_partita_iva_ha_lo_scorporo(): void
    {
        $this->associazione->asdFisco()->aggiorna(['nota_commerciale' => 'Nota scritta dal consulente.']);

        $ricevuta = $this->emetti($this->quota());

        $this->assertSame('commerciale', $ricevuta->natura);
        $this->assertSame('22.00', $ricevuta->aliquota_iva);
        $this->assertSame('81.97', $ricevuta->imponibile);
        $this->assertSame('18.03', $ricevuta->imposta);
        $this->assertSame('Nota scritta dal consulente.', $ricevuta->nota_fiscale);

        $html = $this->html($ricevuta);
        $this->assertStringContainsString('<tr><th>Imponibile</th><td>&euro; 81,97</td></tr>', $html);
        $this->assertStringContainsString('<tr><th>IVA 22%</th><td>&euro; 18,03</td></tr>', $html);
        $this->assertStringContainsString('<tr><th>Natura</th><td>Attività commerciale</td></tr>', $html);
        $this->assertStringContainsString('Nota scritta dal consulente.', $html);
    }

    public function test_aliquota_della_quota_e_predefinita_configurabile(): void
    {
        $this->assertSame('10.00', $this->emetti($this->quota(['aliquota_iva' => 10]))->aliquota_iva);

        $this->associazione->asdFisco()->aggiorna(['aliquota_iva_default' => '5,5']);
        $ricevuta = $this->emetti($this->quota());
        $this->assertSame('5.50', $ricevuta->aliquota_iva);
        $this->assertStringContainsString('<th>IVA 5,5%</th>', $this->html($ricevuta));
    }

    public function test_niente_iva_senza_partita_iva_con_iva_spenta_o_per_le_quote_istituzionali(): void
    {
        $this->assertNull($this->emetti($this->quota(['natura' => null]))->imponibile, 'quota senza natura: istituzionale');
        $this->assertNull($this->emetti($this->quota(['natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE]))->imponibile);

        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => false]);
        $ricevuta = $this->emetti($this->quota());
        $this->assertNull($ricevuta->imponibile);
        $this->assertSame('commerciale', $ricevuta->natura);

        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true]);
        $this->associazione->forceFill(['partita_iva' => null])->save();
        $this->associazione->refresh();
        $ricevuta = $this->emetti($this->quota());
        $this->assertNull($ricevuta->imponibile);
        $this->assertNull($ricevuta->aliquota_iva);
        $this->assertStringNotContainsString('Imponibile', $this->html($ricevuta));
    }

    public function test_l_iva_non_si_attiva_senza_partita_iva(): void
    {
        $this->associazione->forceFill(['partita_iva' => null])->save();
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');

        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd.fisco'), [
                'iva_attiva' => '1',
                'aliquota_iva_default' => '22',
                'detrazione_eta_min' => 5,
                'detrazione_eta_max' => 18,
            ])
            ->assertSessionHasErrors('iva_attiva');
    }

    public function test_piede_configurabile_istantanea_e_vuoto(): void
    {
        $this->associazione->asdFisco()->aggiorna(['ricevuta_piede' => "Prima riga & <seconda>\nSeconda riga"]);
        $personalizzata = $this->emetti($this->quota());

        $this->associazione->asdFisco()->aggiorna(['ricevuta_piede' => '']);
        $senzaPiede = $this->emetti($this->quota());

        $this->associazione->asdFisco()->aggiorna(['ricevuta_piede' => 'Cambiato dopo']);

        $html = $this->html($personalizzata);
        $this->assertStringContainsString("Prima riga &amp; &lt;seconda&gt;<br>\nSeconda riga\n    </div>", $html);
        $this->assertStringNotContainsString('Cambiato dopo', $html);
        $this->assertStringNotContainsString('Documento non valido', $html);

        $html = $this->html($senzaPiede);
        $this->assertSame('', $senzaPiede->piede);
        $this->assertStringNotContainsString('Documento non valido', $html);
        $this->assertStringContainsString("Polisportiva Prova.\n        \n    </div>", $html);
    }

    public function test_la_modalita_attiva_di_default_stampa_la_frase_di_sempre(): void
    {
        $this->assertSame(AsdFiscoSettings::PIEDE_PREDEFINITO, $this->associazione->asdFisco()->ricevuta_piede);

        $ricevuta = $this->emetti($this->quota(['natura' => null]));

        $this->assertSame(AsdFiscoSettings::PIEDE_PREDEFINITO, $ricevuta->piede);
        $this->assertStringEndsWith(self::PIEDE_STORICO, $this->footer($ricevuta));
    }

    public function test_ricevute_gia_emesse_e_modalita_spenta_stampano_il_piede_di_sempre(): void
    {
        // Ricevuta emessa prima della fase 6: nessun campo fiscale salvato
        $vecchia = $this->emetti($this->quota());
        $vecchia->forceFill(['natura' => null, 'aliquota_iva' => null, 'imponibile' => null, 'imposta' => null, 'nota_fiscale' => null, 'piede' => null])->save();
        $this->associazione->asdFisco()->aggiorna(['ricevuta_piede' => 'Piede nuovo']);

        $this->assertStringEndsWith(self::PIEDE_STORICO, $this->footer($vecchia));
        $this->assertSame(AsdFiscoSettings::PIEDE_PREDEFINITO, $vecchia->fresh()->datiStampa(null, null)['piede']);

        // Modalità spenta: nessun dato fiscale, piede di sempre anche con un piede configurato
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $spenta = $this->emetti($this->quota());
        $this->assertNull($spenta->piede);
        $this->assertNull($spenta->imponibile);
        $this->assertNull($spenta->natura);
        $html = $this->html($spenta);
        $this->assertStringEndsWith(self::PIEDE_STORICO, $this->footer($spenta));
        $this->assertStringNotContainsString('Imponibile', $html);
        $this->assertStringNotContainsString('nota-fiscale">', $html);
    }

    /**
     * Blocco del piede fino alla chiusura del div.
     */
    private function footer(Ricevuta $ricevuta): string
    {
        $html = $this->html($ricevuta);
        $inizio = strpos($html, '<div class="footer">');
        $this->assertNotFalse($inizio);

        return substr($html, $inizio, strpos($html, '</div>', $inizio) + 6 - $inizio);
    }
}
