<?php

namespace Tests\Feature\Permessi;

use App\Models\Associazione;
use App\Models\Corso;
use App\Models\DocumentoSocio;
use App\Models\Evento;
use App\Models\Scadenza;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseraTemplate;
use App\Models\Utente;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** I pulsanti e i moduli si vedono solo se quella persona può davvero usarli (#483). */
class PulsantiPerRuoloTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Sede $padova;

    private Socio $attivo;

    private Socio $inAttesa;

    private Socio $daPagare;

    private Tessera $tessera;

    private TesseraTemplate $modello;

    private Evento $evento;

    private Evento $diTutti;

    private Scadenza $scadenza;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $socio = fn (string $stato): Socio => Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $this->padova->id, 'stato' => $stato]);
        $this->attivo = $socio(Socio::STATO_ATTIVO);
        $this->inAttesa = $socio(Socio::STATO_IN_ATTESA);
        $this->daPagare = $socio(Socio::STATO_IN_ATTESA_DI_PAGAMENTO);
        $this->tessera = Tessera::factory()->create(['socio_id' => $this->attivo->id]);
        $this->modello = TesseraTemplate::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Base', 'contenuto' => '{NOME}', 'attivo' => true]);
        $this->evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $this->padova->id, 'titolo' => 'Cena di Padova', 'data_evento' => OraItaliana::giorno()->startOfMonth()->addDays(14)->setTime(20, 0)]);
        $this->diTutti = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => null, 'titolo' => 'Festa di tutti', 'data_evento' => OraItaliana::giorno()->startOfMonth()->addDays(15)->setTime(20, 0)]);
        $this->scadenza = Scadenza::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Bilancio', 'data_scadenza' => OraItaliana::giorno()->addWeek()->toDateString(), 'tipo_scadenza' => 'Generale', 'priorita' => 'Media', 'stato' => 'Attiva', 'promemoria_giorni' => 7]);
    }

    private function entra(?string $ruolo, string ...$permessi): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles($ruolo === null ? [] : [$ruolo]);
        $utente->givePermissionTo($permessi);
        if ($ruolo === 'responsabile_sede') {
            $utente->assegnaSedi([$this->padova->id]);
        }
        $this->actingAs($utente->fresh())->withSession(['associazione_id' => $this->associazione->id]);

        return $utente;
    }

    /** @return array<string, array<string, string>> pagina => [nome del comando => come si riconosce] */
    private function comandi(): array
    {
        return [
            route('soci.index') => [
                'importa' => 'href="'.route('soci.import').'" class="btn', 'cestino' => 'href="'.route('soci.cestino').'" class="btn', 'nuovo socio' => 'href="'.route('soci.create').'" class="btn btn-primary"',
                'modifica socio' => route('soci.edit', $this->attivo), 'elimina socio' => 'Spostare il socio nel cestino?', 'approva' => route('soci.approva', $this->inAttesa),
                'rifiuta' => route('soci.rifiuta', $this->inAttesa), 'rifiuta chi deve pagare' => route('soci.rifiuta', $this->daPagare), 'conferma pagamento' => route('soci.conferma-pagamento', $this->daPagare),
            ],
            route('soci.show', $this->attivo) => ['modifica dalla scheda' => 'href="'.route('soci.edit', $this->attivo).'" class="btn btn-primary"'],
            route('tessere.index') => [
                'genera tessere' => 'data-bs-target="#generaMassivoModal"', 'modulo genera' => 'id="generaMassivoModal"', 'nuova tessera' => 'id="btnNuovaTessera"', 'modulo tessera' => 'id="tesseraModal"',
                'modifica tessera' => 'data-update-url="'.route('tessere.update', $this->tessera).'"', 'elimina tessera' => 'Eliminare definitivamente la tessera',
            ],
            route('tessere.templates.index') => [
                'nuovo modello' => 'id="btnNuovoTemplate"', 'modulo modello' => 'id="templateModal"', 'modifica modello' => 'data-update-url="'.route('tessere.templates.update', $this->modello).'"', 'elimina modello' => 'Eliminare questo template?',
            ],
            route('eventi.index') => [
                'evento ricorrente' => 'href="'.route('eventi-ricorrenti.create').'" class="btn', 'nuovo evento' => 'id="btnNuovoEvento"', 'modulo evento' => 'id="eventoModal"',
                'modifica evento' => 'edit='.$this->evento->id, 'modifica evento di tutti' => 'edit='.$this->diTutti->id,
                'elimina evento' => 'action="'.route('eventi.destroy', $this->evento).'"', 'elimina evento di tutti' => 'action="'.route('eventi.destroy', $this->diTutti).'"',
            ],
            route('documenti.index') => ['carica documento' => 'data-bs-target="#uploadModal"', 'modulo documento' => 'id="uploadModal"'],
            route('scadenze.index') => [
                'nuova scadenza' => 'data-bs-target="#scadenzaModal"', 'modulo scadenza' => 'id="scadenzaModal"', 'completa' => route('scadenze.completa', $this->scadenza),
                'modifica scadenza' => 'edit='.$this->scadenza->id, 'elimina scadenza' => 'Sei sicuro di voler eliminare questa scadenza?',
            ],
        ];
    }

    /** @return array<string, array{string, list<string>}> ruolo e comandi che deve vedere */
    public static function ruoli(): array
    {
        $soci = ['importa', 'nuovo socio', 'modifica socio', 'approva', 'conferma pagamento', 'modifica dalla scheda'];
        $tessere = ['genera tessere', 'modulo genera', 'nuova tessera', 'modulo tessera', 'modifica tessera'];
        $modelli = ['nuovo modello', 'modulo modello', 'modifica modello'];
        $eliminaSoci = ['cestino', 'elimina socio', 'rifiuta', 'rifiuta chi deve pagare'];
        $eventi = ['evento ricorrente', 'nuovo evento', 'modulo evento', 'modifica evento', 'elimina evento'];
        $eventiDiTutti = ['modifica evento di tutti', 'elimina evento di tutti'];
        $documenti = ['carica documento', 'modulo documento'];
        $scadenze = ['nuova scadenza', 'modulo scadenza', 'completa', 'modifica scadenza'];

        return [
            'chi guarda soltanto' => ['consigliere', []],
            'chi modifica le tessere e non le crea' => ['tesoriere', ['conferma pagamento', 'modulo tessera', 'modifica tessera', ...$modelli, ...$documenti, ...$scadenze]],
            'chi approva e non elimina' => ['presidente', [...$soci, ...$tessere, ...$modelli, ...$eventi, ...$eventiDiTutti, ...$documenti, ...$scadenze, 'elimina scadenza']],
            'chi segue una sede' => ['responsabile_sede', [...$soci, ...$tessere, ...$modelli, ...$eventi, ...$documenti]],
            'chi fa tutto' => ['operatore', [...$soci, ...$eliminaSoci, ...$tessere, 'elimina tessera', ...$modelli, 'elimina modello', ...$eventi, ...$eventiDiTutti, ...$documenti, ...$scadenze, 'elimina scadenza']],
        ];
    }

    /** @param list<string> $attesi */
    #[DataProvider('ruoli')]
    public function test_ogni_ruolo_vede_solo_i_comandi_che_puo_usare(string $ruolo, array $attesi): void
    {
        $this->entra($ruolo);

        $visti = [];
        foreach ($this->comandi() as $pagina => $comandi) {
            $html = (string) $this->get($pagina)->assertOk()->getContent();
            array_push($visti, ...array_keys(array_filter($comandi, fn (string $segno): bool => str_contains($html, $segno))));
        }

        $this->assertEqualsCanonicalizing($attesi, $visti);
    }

    public function test_il_cestino_dei_soci_e_solo_per_chi_puo_eliminare(): void
    {
        $this->attivo->delete();
        foreach (['consigliere', 'presidente'] as $ruolo) {
            $this->entra($ruolo);
            $this->get(route('soci.cestino'))->assertForbidden();
        }

        $this->entra('segretario');
        $this->get(route('soci.cestino'))->assertOk()->assertSee($this->attivo->cognome)
            ->assertSee(route('soci.restore', $this->attivo->id))->assertSee(route('soci.force-destroy', $this->attivo->id));
    }

    public function test_nel_cestino_unico_i_soci_li_vede_solo_chi_puo_ripristinarli(): void
    {
        $this->attivo->update(['cognome' => 'Cestinatissimi', 'email' => 'cestinatissimi@example.test']);
        $this->attivo->delete();
        $this->diTutti->delete();

        foreach (['consigliere', 'presidente', 'tesoriere'] as $ruolo) {
            $this->entra($ruolo);
            $this->get(route('cestino.index'))->assertOk()->assertSee('Festa di tutti')->assertDontSee('estinatissimi')->assertDontSee('<option value="soci"', false);
            $this->get(route('cestino.index', ['tipo' => 'soci']))->assertOk()->assertDontSee('estinatissimi');
        }

        $this->entra('segretario');
        $this->get(route('cestino.index', ['tipo' => 'soci']))->assertOk()->assertSee('Cestinatissimi')->assertSee('cestinatissimi@example.test');

        // Chi vede soltanto i soci non ha più niente da aprire: nemmeno la voce nel menu
        $this->entra(null, 'soci.view');
        $this->get(route('cestino.index'))->assertForbidden();
        $this->get(route('soci.index'))->assertOk()->assertDontSee('href="'.route('cestino.index').'"', false);
        $this->entra(null, 'soci.view', 'soci.delete');
        $this->get(route('soci.index'))->assertOk()->assertSee('href="'.route('cestino.index').'"', false);
    }

    public function test_il_modulo_in_modifica_si_apre_solo_a_chi_puo_salvarlo(): void
    {
        $evento = fn (Evento $e): string => route('eventi.index', ['edit' => $e->id]);
        $scadenza = route('scadenze.index', ['edit' => $this->scadenza->id]);

        $this->entra('consigliere');
        $this->get($evento($this->evento))->assertOk()->assertDontSee('eventoModal', false);
        $this->get($scadenza)->assertOk()->assertDontSee('scadenzaModal', false);

        // Crea eventi, ma quello di tutta l'associazione non lo può modificare: il modulo resta quello nuovo, chiuso
        $this->entra('responsabile_sede');
        $this->get($evento($this->evento))->assertOk()->assertSee('Modifica Evento')->assertSee('new bootstrap.Modal(modalEl).show()', false);
        $this->get($evento($this->diTutti))->assertOk()->assertDontSee('Modifica Evento')->assertDontSee('new bootstrap.Modal(modalEl).show()', false)->assertSee('id="btnNuovoEvento"', false);

        // Modifica senza creare: il modulo c'è solo quando si modifica
        $this->entra(null, 'eventi.view', 'eventi.update', 'scadenze.view', 'scadenze.update');
        $this->get(route('eventi.index'))->assertOk()->assertDontSee('eventoModal', false)->assertSee('edit='.$this->evento->id, false);
        $this->get($evento($this->evento))->assertOk()->assertSee('Modifica Evento');
        $this->get(route('scadenze.index'))->assertOk()->assertDontSee('scadenzaModal', false);
        $this->get($scadenza)->assertOk()->assertSee('Modifica Scadenza')->assertSee("getElementById('scadenzaModal')", false);
    }

    public function test_una_scadenza_completata_non_si_completa_di_nuovo(): void
    {
        $this->scadenza->update(['stato' => Scadenza::STATO_COMPLETATA]);
        $this->entra('operatore');

        $this->get(route('scadenze.index', ['stato' => Scadenza::STATO_COMPLETATA]))->assertOk()->assertDontSee(route('scadenze.completa', $this->scadenza));
    }

    public function test_dal_calendario_chi_non_modifica_arriva_all_evento_nell_elenco(): void
    {
        $this->entra('consigliere');
        $this->get(route('calendario-eventi.index'))->assertOk()->assertDontSee('edit='.$this->evento->id, false)->assertSee(route('eventi.index', ['search' => 'Cena di Padova']));
        $this->get(route('eventi.index', ['search' => 'Cena di Padova']))->assertOk()->assertSee('Cena di Padova')->assertDontSee('Festa di tutti');

        $this->entra('operatore');
        $this->get(route('calendario-eventi.index'))->assertOk()->assertSee('edit='.$this->evento->id, false);
    }

    /** Una lezione nell'elenco si vede solo con il filtro delle lezioni: il link lo accende. */
    public function test_dal_calendario_chi_non_modifica_arriva_anche_alle_lezioni(): void
    {
        $corso = Corso::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Vela', 'stato' => Corso::STATO_ATTIVO]);
        $this->evento->update(['corso_id' => $corso->id, 'titolo' => 'Lezione di vela']);
        $this->entra('consigliere');

        $link = route('eventi.index', ['search' => 'Lezione di vela', 'lezioni' => 1]);
        $this->get(route('calendario-eventi.index'))->assertOk()->assertSee($link);
        $this->get($link)->assertOk()->assertViewHas('eventi', fn ($eventi): bool => $eventi->pluck('id')->all() === [$this->evento->id]);
    }

    public function test_dalla_serie_e_dal_calendario_solo_i_comandi_che_si_possono_usare(): void
    {
        $this->evento->forceFill(['serie_id' => fake()->uuid()])->save();
        $modifica = ['Modifica occorrenza', 'Annulla o rinvia questa data', 'valgono per TUTTA la serie', 'Modifica tutta la serie', 'Applica a tutta la serie'];
        $elimina = ['Elimina occorrenza', 'action="'.route('eventi.destroy', $this->evento).'"', "Elimina l'intera serie"];

        foreach ([['consigliere', false, false, false], ['segretario', true, true, false], ['operatore', true, true, true]] as [$ruolo, $crea, $puoModificare, $puoEliminare]) {
            $this->entra($ruolo);
            $html = (string) $this->get(route('eventi.serie.show', $this->evento))->assertOk()->getContent();
            foreach ([[$modifica, $puoModificare], [$elimina, $puoEliminare]] as [$segni, $atteso]) {
                foreach ($segni as $segno) {
                    $this->assertSame($atteso, str_contains($html, $segno), "{$ruolo}: {$segno}");
                }
            }
            $calendario = (string) $this->get(route('calendario-eventi.index'))->assertOk()->getContent();
            $this->assertSame($crea, str_contains($calendario, route('eventi-ricorrenti.create')), $ruolo);
        }
    }

    public function test_i_documenti_del_socio_si_caricano_e_si_eliminano_solo_con_il_permesso(): void
    {
        $documento = DocumentoSocio::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->attivo->id, 'nome_file' => 'modulo.pdf', 'percorso_file' => 'documenti/modulo.pdf']);

        // L'operatore modifica i soci ma non elimina i documenti
        foreach ([['consigliere', false, false], ['tesoriere', false, false], ['operatore', true, false], ['segretario', true, true]] as [$ruolo, $carica, $elimina]) {
            $this->entra($ruolo);
            $html = (string) $this->get(route('soci.show', ['socio' => $this->attivo, 'tab' => 'documenti']))->assertOk()->assertSee('modulo.pdf')->getContent();
            $this->assertSame([$carica, $elimina], [
                str_contains($html, 'action="'.route('soci.documenti.store', $this->attivo).'"'),
                str_contains($html, 'action="'.route('soci.documenti.destroy', [$this->attivo, $documento]).'"'),
            ], $ruolo);
        }
    }

    public function test_dalla_modifica_del_socio_rifiuta_solo_chi_puo_eliminare(): void
    {
        foreach (['presidente' => false, 'operatore' => true] as $ruolo => $rifiuta) {
            $this->entra($ruolo);
            $html = (string) $this->get(route('soci.edit', $this->inAttesa))->assertOk()->getContent();
            $this->assertSame([true, $rifiuta], [str_contains($html, route('soci.approva', $this->inAttesa)), str_contains($html, route('soci.rifiuta', $this->inAttesa))], $ruolo);
        }
    }

    public function test_un_modello_di_tessera_lo_elimina_solo_chi_elimina_le_tessere(): void
    {
        $altrui = TesseraTemplate::query()->withoutGlobalScopes()->create(['associazione_id' => Associazione::factory()->create()->id, 'titolo' => 'Altrui', 'contenuto' => '{NOME}', 'attivo' => true]);

        $this->entra('tesoriere');
        $this->delete(route('tessere.templates.destroy', $this->modello))->assertForbidden();
        $operatore = $this->entra('operatore');
        $this->assertFalse($operatore->fresh()->can('delete', $altrui));
        $this->delete(route('tessere.templates.destroy', $this->modello))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($this->modello->fresh());

        $this->assertTrue(Utente::factory()->superAdmin()->create()->can('delete', $altrui));
    }
}
