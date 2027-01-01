<?php

namespace Tests\Feature\Sistema;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Il server lavora in UTC: «oggi», il mese e l'anno si chiedono a OraItaliana,
 * o fra mezzanotte e le due valgono quelli di ieri. Qui si controlla che nel
 * programma non tornino le forme vecchie.
 */
class GiornoItalianoGuardiaTest extends TestCase
{
    /** Dati finti per le prove e le anteprime, e nomi di file interni. */
    private const ESCLUSI = ['RotteMobileDati.php', 'E2eFixtureCommand.php', 'EmailAnteprimaService.php', 'EsempiWebhook.php', 'DumpDatabasePhp.php', 'UpdateService.php', 'UpdateController.php', 'EnvEditor.php'];

    private const FORME = [
        'regola di validazione' => '/[\'"|](?:before|after)(?:_or_equal)?:(?:today|tomorrow|yesterday)\b/',
        'today()' => '/(?<![\w>:\\\\])\\\\?today\(\)|Carbon(?:Immutable)?::(?:today|tomorrow|yesterday)\(\)/',
        'giorno, mese o anno di now()' => '/(?<![\w>:])now\(\)->(?:year|month|day|toDateString\(|startOf(?:Day|Week|Month|Year)|endOf(?:Day|Week|Month|Year)|isoFormat|translatedFormat)/',
        'data scritta da now()' => '/(?<![\w>:])now\(\)->format\(\'(?!YmdHis|Y-m-d_His|ymd\')/',
        'giorno calcolato da now()' => '/(?<![\w>:])now\(\)->(?:add|sub)\w+\([^()]*\)->(?:toDateString|startOf|endOf)/',
        'istante mostrato in UTC' => '/(?<!seconda_convocazione)(?<!expires)_at\??->(?:format|translatedFormat|isoFormat|toDateString|year|month|day)\b/',
        'istanti cercati per giorno UTC' => '/where(?:Date|Year|Month|Day)\(\'\w*_at\'/',
        'oggi del browser in UTC' => '/new Date\(\)\.toISOString\(\)\.(?:slice|split|substr)/',
    ];

    /** @return array<string, array{0: string}> */
    public static function forme(): array
    {
        return array_map(fn (string $forma): array => [$forma], self::FORME);
    }

    #[DataProvider('forme')]
    public function test_nel_programma_oggi_e_il_giorno_italiano(string $forma): void
    {
        $this->assertSame([], $this->cerca($forma), 'Usa App\Support\OraItaliana: oggi(), giorno(), adesso(), mezzanotte(), di() o periodo().');
    }

    /** @return list<string> */
    private function cerca(string $forma): array
    {
        $trovate = [];
        foreach (Finder::create()->files()->in([app_path(), resource_path('views'), public_path('assets/js')])->name(['*.php', '*.js'])->notName(self::ESCLUSI) as $file) {
            foreach (explode("\n", $file->getContents()) as $numero => $riga) {
                // I commenti possono nominarle
                if (preg_match('~^\s*(?:\*|//|/\*)~', $riga) === 0 && preg_match($forma, $riga) === 1) {
                    $trovate[] = $file->getRelativePathname().':'.($numero + 1).' '.trim($riga);
                }
            }
        }

        return $trovate;
    }

    /** isPast() su una data senza ora guarda la mezzanotte del server: scade un'ora dopo, due d'estate. */
    public function test_le_colonne_di_sola_data_si_confrontano_con_il_giorno_italiano(): void
    {
        $date = $istanti = [];
        foreach (Finder::create()->files()->in(app_path('Models'))->name('*.php') as $file) {
            preg_match_all("/'(\w+)'\s*=>\s*'(?:immutable_)?date(time)?(?::[^']*)?'/", $file->getContents(), $colonne, PREG_SET_ORDER);
            foreach ($colonne as $colonna) {
                isset($colonna[2]) ? $istanti[] = $colonna[1] : $date[] = $colonna[1];
            }
        }
        $date = array_diff(array_unique($date), $istanti);
        $this->assertContains('data_nascita', $date);
        $forma = '/(?:->(?:'.implode('|', $date).')\)?|(?:start|end)Of\w+\(\))\??->is(?:Past|Future|Today|Yesterday|Tomorrow)\(/';
        $this->assertMatchesRegularExpression($forma, '$carica->data_nascita?->isPast()');
        $this->assertMatchesRegularExpression($forma, '$entro->copy()->endOfDay()->isPast()');
        $this->assertSame([], $this->cerca($forma), 'Confronta con App\Support\OraItaliana::oggi().');
    }

    public function test_la_guardia_riconosce_le_forme_vecchie(): void
    {
        foreach ([
            'regola di validazione' => "'before_or_equal:today'", 'today()' => 'whereDate(\'al\', today())', 'giorno, mese o anno di now()' => '$anno = now()->year;',
            'data scritta da now()' => "now()->format('d/m/Y')", 'giorno calcolato da now()' => 'now()->addDays(3)->toDateString()', 'istante mostrato in UTC' => '$socio->created_at?->format(\'H:i\')',
            'istanti cercati per giorno UTC' => "whereYear('pagata_at', 2027)", 'oggi del browser in UTC' => 'new Date().toISOString().slice(0, 10)',
        ] as $nome => $riga) {
            $this->assertMatchesRegularExpression(self::FORME[$nome], $riga);
        }
        foreach (['OraItaliana::oggi()->year', 'OraItaliana::giorno()->startOfMonth()', "now()->format('YmdHis')", 'now()->addDays(3)', 'OraItaliana::di($socio->created_at)?->format(\'H:i\')', '$r->seconda_convocazione_at->format(\'H:i\')'] as $riga) {
            foreach (self::FORME as $forma) {
                $this->assertDoesNotMatchRegularExpression($forma, $riga);
            }
        }
    }
}
