<?php

namespace Tests\Feature\Sistema;

use App\Models\Associazione;
use App\Models\Socio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Tests\NomiDiProva;
use Tests\TestCase;

/** Un nome generato a caso non deve mai coincidere con quello che una prova cerca. */
class NomiDiProvaTest extends TestCase
{
    use RefreshDatabase;

    public function test_i_nomi_non_si_ripetono_finche_ce_ne_sono(): void
    {
        $cognomi = array_map(fn (): string => fake()->lastName(), range(1, 484));
        $this->assertCount(484, array_unique($cognomi));
        $this->assertContains(fake()->lastName(), $cognomi, 'Finiti i cognomi si ricomincia.');

        $nomi = array_map(fn (): string => fake()->firstName(), range(1, 48));
        $this->assertCount(48, array_unique($nomi));
        foreach (['male' => 'firstNameMale', 'female' => 'firstNameFemale'] as $genere => $metodo) {
            $uno = array_map(fn (): string => fake()->firstName($genere), range(1, 100));
            $altro = array_map(fn (): string => fake()->$metodo(), range(1, 100));
            $this->assertEqualsCanonicalizing(array_values(array_unique($uno)), array_values(array_unique($altro)));
        }
    }

    public function test_li_usano_le_factory_e_i_testi_composti_di_faker(): void
    {
        $tutti = NomiDiProva::tutti();
        $socio = Socio::factory()->create(['associazione_id' => Associazione::factory()]);
        $this->assertContains($socio->nome, $tutti);
        $this->assertContains($socio->cognome, $tutti);
        foreach ([fake()->name(), $socio->indirizzo, $socio->citta] as $testo) {
            $this->assertTrue(Str::contains($testo, $tutti), $testo);
        }
    }

    /** «Serra» dentro «Serrano»: anche un pezzo basta a far fallire un assertDontSee. */
    public function test_nessun_nome_ne_contiene_un_altro(): void
    {
        $tutti = NomiDiProva::tutti();
        $this->assertSame($tutti, array_values(array_unique($tutti)));
        foreach ($tutti as $nome) {
            $this->assertMatchesRegularExpression('/^[A-Z][a-z]+$/', $nome);
            $this->assertCount(1, array_filter($tutti, fn (string $altro): bool => stripos($altro, $nome) !== false), $nome);
        }
    }

    /** Se fallisce, scegli un altro nome nella prova indicata: quello può capitare a chiunque. */
    public function test_nessuna_prova_cerca_che_manchi_un_nome_generabile(): void
    {
        $tutti = implode("\n", NomiDiProva::tutti());
        $trovati = [];
        $letti = 0;
        foreach (Finder::create()->files()->in(base_path('tests'))->name('*.php')->notName('NomiDiProvaTest.php') as $file) {
            foreach (explode("\n", $file->getContents()) as $numero => $riga) {
                preg_match_all('/(?:assertDontSee\w*|NotContainsString\w*|assertNotContains)\((.*)/', $riga, $chiamate);
                preg_match_all('/\'([A-Z][a-z]{2,})\'/', implode(' ', $chiamate[1]), $testi);
                foreach ($testi[1] as $testo) {
                    $letti++;
                    if (str_contains($tutti, $testo)) {
                        $trovati[] = $file->getRelativePathname().':'.($numero + 1)." «{$testo}»";
                    }
                }
            }
        }

        $this->assertGreaterThan(50, $letti);
        $this->assertSame([], $trovati);
    }
}
