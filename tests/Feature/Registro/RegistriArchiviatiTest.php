<?php

namespace Tests\Feature\Registro;

use App\Models\Associazione;
use App\Models\DocumentoVerificabile;
use App\Models\RegistrazioneProtocollo;
use App\Models\RegistroArchiviato;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Registro\RegistriArchiviati;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Copie archiviate e verificabili di protocollo, libro soci e registro dei volontari (#384). */
class RegistriArchiviatiTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    /** @var list<string> testo di ogni PDF reso, nell'ordine */
    private array $pdf = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-01-10 10:00:00');
        Storage::fake('media_private');
        $this->configuraTenant();
        $this->entra($this->admin);
        foreach (['adempimenti.pdf.protocollo', 'registro.libro-soci.pdf', 'adempimenti.pdf.volontari'] as $vista) {
            View::composer($vista, function ($view): void {
                static $dentro = false;
                if (! $dentro) {
                    $dentro = true;
                    $this->pdf[] = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('</td>', ' </td>', view($view->name(), $view->getData())->render()))));
                    $dentro = false;
                }
            });
        }
    }

    private function entra(Utente $utente): void
    {
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    private function protocolla(string $oggetto, string $giorno = '2025-11-20'): RegistrazioneProtocollo
    {
        $oggi = now();
        $this->travelTo($giorno.' 09:00:00');
        $registrazione = DB::transaction(fn () => RegistrazioneProtocollo::registra($this->associazione->id, ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => $giorno, 'corrispondente' => 'Comune', 'oggetto' => $oggetto]));
        $this->travelTo($oggi);

        return $registrazione;
    }

    /** @param  list<string>  $permessi */
    private function operatore(array $permessi): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncPermissions($permessi);

        return $utente;
    }

    public function test_la_copia_fatta_dopo_mezzanotte_porta_il_giorno_italiano(): void
    {
        $this->protocolla('Richiesta contributo');
        $this->travelTo('2026-01-10 23:30:00');
        $this->post(route('registri-archiviati.store', 'protocollo'), ['anno' => 2025])->assertSessionHasNoErrors();
        $this->assertStringContainsString('situazione al 11/01/2026', $this->pdf[0]);
    }

    public function test_protocollo_di_un_anno_finito_con_codice_e_impronta_del_file(): void
    {
        $this->protocolla('Richiesta contributo');
        $this->protocolla('Di quest\'anno', '2026-01-05');
        $this->get(route('protocollo.index', ['anno' => 2026]))->assertOk()->assertDontSee('Copie archiviate');
        $this->get(route('protocollo.index', ['anno' => 2025]))->assertOk()->assertSee('Archivia il registro del 2025');

        $archivia = fn (int $anno) => $this->post(route('registri-archiviati.store', 'protocollo'), ['anno' => $anno]);
        $archivia(2026)->assertSessionHasErrors(['anno' => 'Si archivia solo un anno finito.']);
        $archivia(2024)->assertSessionHasErrors('registro');
        $this->assertSame(0, RegistroArchiviato::query()->count());

        $archivia(2025)->assertSessionHasNoErrors()->assertRedirect(route('protocollo.index', ['anno' => 2025]));
        $registro = RegistroArchiviato::query()->sole();
        $documento = $registro->verifica;
        $this->assertSame(['protocollo', 2025, 1, 1, $this->admin->id], [$registro->tipo, $registro->anno, $registro->parti, $registro->righe, $registro->archiviato_da]);
        $this->assertStringContainsString('Registro di protocollo 2025', $this->pdf[0]);
        $this->assertStringContainsString('Richiesta contributo', $this->pdf[0]);
        $this->assertStringContainsString($documento->codice_formattato, $this->pdf[0]);
        $this->assertStringContainsString('situazione al 10/01/2026', $this->pdf[0]);

        // Si scarica sempre lo stesso file, e la sua impronta è quella pubblica
        $this->travelTo('2026-03-01 10:00:00');
        $file = (string) file_get_contents($this->get(route('registri-archiviati.show', $registro))->assertOk()->assertDownload('protocollo-2025-archiviato-20260110.pdf')->baseResponse->getFile()->getPathname());
        $this->assertStringStartsWith('%PDF', $file);
        $this->assertSame(hash('sha256', $file), $documento->impronta);
        $this->assertCount(1, $this->pdf);
        $this->assertSame('Registro di protocollo 2025 (copia archiviata)', Activity::query()->where('event', 'esportato')->sole()->description);
        $this->app['auth']->forgetGuards();
        $this->get(route('verifica-documento.show', ['codice' => $documento->codice_formattato]))->assertOk()->assertSee('Documento valido')->assertSee('Registro di protocollo')->assertSee('10/01/2026')->assertSee($documento->impronta)->assertDontSee('Richiesta contributo');
    }

    public function test_se_il_registro_cambia_la_copia_nuova_annulla_il_codice_della_vecchia(): void
    {
        $prima = $this->protocolla('Prima');
        $seconda = $this->protocolla('Seconda');
        $archivia = fn () => $this->post(route('registri-archiviati.store', 'protocollo'), ['anno' => 2025]);
        $archivia()->assertSessionHasNoErrors();
        $vecchia = RegistroArchiviato::query()->sole();
        // Uguale: niente seconda copia
        $archivia()->assertSessionHasErrors('registro');
        $this->get(route('protocollo.index', ['anno' => 2025]))->assertDontSee('è cambiato');

        // Il termine non si stampa; il collegamento e l'annullo sì
        $this->put(route('protocollo.collega', $seconda), ['scadenza_il' => '2026-02-01']);
        $this->get(route('protocollo.index', ['anno' => 2025]))->assertDontSee('è cambiato');
        $this->put(route('protocollo.collega', $seconda), ['precedente' => $prima->numero_completo])->assertSessionHasNoErrors();
        $this->get(route('protocollo.index', ['anno' => 2025]))->assertSee('il registro del 2025 è cambiato');
        $this->assertFalse($vecchia->verifica->fresh()->isAnnullato(), 'Finché non ce n\'è una nuova, la vecchia resta valida');

        $this->travelTo('2026-01-12 10:00:00');
        $archivia()->assertSessionHasNoErrors();
        $this->assertTrue($vecchia->verifica->fresh()->isAnnullato());
        $nuova = RegistroArchiviato::query()->whereKeyNot($vecchia->id)->sole();
        $this->assertFalse($nuova->verifica->isAnnullato());
        $this->get(route('protocollo.index', ['anno' => 2025]))->assertDontSee('è cambiato')->assertSee('Sostituita');
        $this->get(route('registri-archiviati.show', $vecchia))->assertOk()->assertDownload();

        $this->post(route('protocollo.annulla', $prima), ['motivo_annullo' => 'Doppia']);
        $this->get(route('protocollo.index', ['anno' => 2025]))->assertSee('è cambiato');
    }

    public function test_libro_soci_intero_in_piu_parti_ognuna_col_suo_codice_e_senza_indirizzi(): void
    {
        $base = Socio::factory()->make(['associazione_id' => $this->associazione->id, 'indirizzo' => 'Via Segreta 9', 'data_iscrizione' => '2024-05-05', 'stato' => Socio::STATO_ATTIVO])->getAttributes();
        $righe = [];
        for ($i = 1; $i <= RegistriArchiviati::BLOCCO + 1; $i++) {
            $righe[] = ['id' => (string) Str::uuid(), 'numero_socio' => 'L-'.$i, 'cognome' => sprintf('Cognome%03d', $i), 'codice_fiscale' => null, 'email' => null, 'created_at' => now()->addSeconds($i), 'updated_at' => now()] + $base;
        }
        foreach (array_chunk($righe, 50) as $blocco) {
            Socio::query()->insert($blocco);
        }

        $this->get(route('libro-soci.index'))->assertOk()->assertSee('Archivia la situazione di oggi')->assertSee('non riporta gli indirizzi');
        $this->post(route('registri-archiviati.store', 'libro_soci'))->assertSessionHasNoErrors()->assertRedirect(route('libro-soci.index'))->assertSessionHas('success', 'Copia archiviata in 2 file.');
        $parti = RegistroArchiviato::query()->orderBy('parte')->get();
        $this->assertSame([[1, 2, 151], [2, 2, 151]], $parti->map(fn (RegistroArchiviato $r): array => [$r->parte, $r->parti, $r->righe])->all());
        $this->assertSame([1, 2, 2], [$parti->pluck('lotto')->unique()->count(), $parti->pluck('verifica.codice')->unique()->count(), $parti->pluck('verifica.impronta')->unique()->count()]);
        $this->assertSame(['(1/2)', '(2/2)'], $parti->pluck('verifica.riferimento')->all());
        foreach ($parti as $i => $parte) {
            $this->assertStringContainsString($parte->verifica->codice_formattato, $this->pdf[$i]);
            $this->assertStringContainsString('Gli indirizzi non sono riportati', $this->pdf[$i]);
            $this->assertStringNotContainsString('Via Segreta', $this->pdf[$i]);
            $this->assertStringNotContainsString('Estratto', $this->pdf[$i]);
        }
        $this->assertStringContainsString('Cognome151', $this->pdf[1]);
        $this->get(route('registri-archiviati.show', $parti[1]))->assertDownload('libro-soci-archiviato-20260110-parte-2.pdf');

        // Di un altro giorno è un'altra fotografia: la prima resta valida
        $this->post(route('registri-archiviati.store', 'libro_soci'))->assertSessionHasErrors('registro');
        $this->travelTo('2026-02-10 10:00:00');
        $this->post(route('registri-archiviati.store', 'libro_soci'))->assertSessionHasNoErrors();
        $this->assertSame(4, DocumentoVerificabile::query()->whereNull('annullato_at')->count());
        $this->get(route('libro-soci.index'))->assertOk()->assertDontSee('Sostituita')->assertDontSee('è cambiato');

        // Una copia si elimina con tutte le sue parti
        $this->delete(route('registri-archiviati.destroy', $parti[0]))->assertSessionHasNoErrors();
        $this->assertSame(2, RegistroArchiviato::query()->count());
        $this->assertSame(2, DocumentoVerificabile::query()->whereNotNull('annullato_at')->count());
        $this->get(route('verifica-documento.show', ['codice' => $parti[0]->verifica->codice_formattato]))->assertSee('Documento annullato');
    }

    public function test_registro_dei_volontari_e_file_manomesso(): void
    {
        VolontarioRegistro::create(['associazione_id' => $this->associazione->id, 'numero' => 1, 'sezione' => 'stabile', 'nome' => 'Ada', 'cognome' => 'Neri', 'residenza' => 'Via Lunga 3', 'iniziato_il' => '2025-01-01']);
        $this->get(route('registro-volontari.index'))->assertOk()->assertSee('Archivia la situazione di oggi');
        $this->post(route('registri-archiviati.store', 'volontari'))->assertSessionHasNoErrors()->assertRedirect(route('registro-volontari.index'));
        $registro = RegistroArchiviato::query()->sole();
        $this->assertStringContainsString('Via Lunga 3', $this->pdf[0]);
        $this->assertStringContainsString($registro->verifica->codice_formattato, $this->pdf[0]);

        $media = $registro->getFirstMedia(RegistroArchiviato::COLLEZIONE);
        Storage::disk('media_private')->put($media->getPathRelativeToRoot(), '%PDF altro');
        $this->get(route('registri-archiviati.show', $registro))->assertRedirect(route('registro-volontari.index'))->assertSessionHas('error');
        Storage::disk('media_private')->delete($media->getPathRelativeToRoot());
        $this->get(route('registri-archiviati.show', $registro))->assertRedirect(route('registro-volontari.index'))->assertSessionHas('error');
    }

    public function test_se_qualcosa_va_storto_non_resta_niente(): void
    {
        // Due parti: la seconda non si salva quando la prima ha già il suo file
        for ($i = 0; $i <= RegistriArchiviati::BLOCCO; $i++) {
            $this->protocolla('Numero '.$i);
        }
        $this->partialMock(PdfABlocchi::class)->shouldReceive('renderizza')->andReturnUsing(function (iterable $blocchi, string $vista, string $cartella): array {
            file_put_contents($cartella.'/buono.pdf', '%PDF buono');

            return [$cartella.'/buono.pdf', $cartella.'/manca.pdf'];
        });
        $this->withoutExceptionHandling();
        try {
            $this->post(route('registri-archiviati.store', 'protocollo'), ['anno' => 2025]);
        } catch (\Exception $e) {
            $errore = $e->getMessage();
        }
        $this->assertStringContainsString('manca.pdf', $errore ?? '');
        $this->assertSame([0, 0, []], [RegistroArchiviato::query()->count(), DocumentoVerificabile::query()->count(), Storage::disk('media_private')->allFiles()]);
    }

    public function test_chi_puo_archiviare_scaricare_ed_eliminare(): void
    {
        $this->protocolla('Riservata');
        $this->creaSocio();
        $this->post(route('registri-archiviati.store', 'protocollo'), ['anno' => 2025])->assertSessionHasNoErrors();
        $this->post(route('registri-archiviati.store', 'libro_soci'))->assertSessionHasNoErrors();
        [$protocollo, $libro] = [RegistroArchiviato::query()->where('tipo', 'protocollo')->sole(), RegistroArchiviato::query()->where('tipo', 'libro_soci')->sole()];

        // Chi legge i verbali da fuori non legge il protocollo, neanche archiviato
        $this->entra($this->operatore(['verbali.view', 'verbali.create', 'soci.view']));
        $this->get(route('registri-archiviati.show', $protocollo))->assertForbidden();
        $this->post(route('registri-archiviati.store', 'protocollo'), ['anno' => 2025])->assertForbidden();
        $this->get(route('registri-archiviati.show', $libro))->assertOk();
        $this->post(route('registri-archiviati.store', 'libro_soci'))->assertForbidden();
        $this->delete(route('registri-archiviati.destroy', $libro))->assertForbidden();
        $this->get(route('libro-soci.index'))->assertOk()->assertSee('Copie archiviate')->assertDontSee('Archivia la situazione di oggi');

        // La copia contiene i soci di tutte le sedi
        $diSede = $this->operatore(['soci.view', 'soci.create', 'soci.delete']);
        $diSede->assegnaSedi([Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord'])->id]);
        $this->entra($diSede->fresh());
        $this->get(route('libro-soci.index'))->assertOk()->assertDontSee('Copie archiviate');
        $this->get(route('registri-archiviati.show', $libro))->assertForbidden();
        $this->post(route('registri-archiviati.store', 'libro_soci'))->assertForbidden();

        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $this->entra($estraneo);
        $this->get(route('registri-archiviati.show', $libro))->assertNotFound();
        $this->delete(route('registri-archiviati.destroy', $libro))->assertNotFound();
        $this->assertSame(2, RegistroArchiviato::query()->withoutGlobalScopes()->count());
    }
}
