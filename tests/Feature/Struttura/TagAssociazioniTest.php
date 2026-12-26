<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\TagAssociazione;
use App\Models\Utente;
use App\Settings\RegistroSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Tag con cui il super admin raggruppa le associazioni. */
class TagAssociazioniTest extends TestCase
{
    use RefreshDatabase;

    private Utente $super;

    private Associazione $alfa;

    private Associazione $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->super = Utente::factory()->superAdmin()->create();
        $this->alfa = Associazione::factory()->create(['nome' => 'Alfa Volley']);
        $this->beta = Associazione::factory()->create(['nome' => 'Beta Teatro']);
        $this->actingAs($this->super);
    }

    /** @param  list<Associazione>  $associazioni */
    private function tag(string $nome, array $associazioni = []): TagAssociazione
    {
        $tag = TagAssociazione::query()->create(['nome' => $nome]);
        $tag->associazioni()->sync(array_map(fn (Associazione $a): string => $a->id, $associazioni));

        return $tag;
    }

    /** @return list<string> */
    private function nomi(TagAssociazione $tag): array
    {
        return $tag->associazioni()->orderBy('nome')->pluck('nome')->all();
    }

    public function test_si_crea_un_tag_con_piu_associazioni(): void
    {
        $this->post(route('associazioni.tag.store'), ['nome' => 'Sportive', 'associazioni' => [$this->alfa->id, $this->beta->id]])
            ->assertRedirect(route('associazioni.tag.index'))->assertSessionHas('success', 'Tag «Sportive» creato.');

        $this->assertSame(['Alfa Volley', 'Beta Teatro'], $this->nomi(TagAssociazione::query()->firstWhere('nome', 'Sportive')));
    }

    public function test_si_rinomina_e_si_cambiano_le_associazioni(): void
    {
        $tag = $this->tag('Sportive', [$this->alfa]);

        $this->put(route('associazioni.tag.update', $tag), ['nome' => 'Culturali', 'associazioni' => [$this->beta->id]])->assertSessionHasNoErrors();
        $this->assertSame('Culturali', $tag->refresh()->nome);
        $this->assertSame(['Beta Teatro'], $this->nomi($tag));

        // Senza caselle spuntate il modulo non manda l'elenco: il tag resta vuoto
        $this->put(route('associazioni.tag.update', $tag), ['nome' => 'Culturali'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->nomi($tag));
    }

    public function test_eliminare_un_tag_lascia_le_associazioni_e_viceversa(): void
    {
        $sportive = $this->tag('Sportive', [$this->alfa, $this->beta]);
        $padova = $this->tag('Padova', [$this->alfa]);

        $this->delete(route('associazioni.tag.destroy', $sportive))->assertSessionHas('success', 'Tag «Sportive» eliminato. Le associazioni restano.');
        $this->assertModelMissing($sportive);
        $this->assertSame(2, Associazione::query()->count());
        $this->assertSame(1, DB::table('associazione_tag')->count());

        $this->delete(route('associazioni.destroy', $this->alfa), ['conferma_nome' => 'Alfa Volley']);
        $this->assertModelMissing($this->alfa);
        $this->assertModelExists($padova);
        $this->assertSame([], $this->nomi($padova));
    }

    public function test_nome_obbligatorio_unico_e_associazioni_che_esistono(): void
    {
        $tag = $this->tag('Sportive', [$this->alfa]);
        $altro = $this->tag('Padova');

        $this->post(route('associazioni.tag.store'), ['nome' => ''])->assertSessionHasErrorsIn('nuovo', 'nome');
        $this->post(route('associazioni.tag.store'), ['nome' => str_repeat('a', 61)])->assertSessionHasErrorsIn('nuovo', 'nome');
        $this->post(route('associazioni.tag.store'), ['nome' => 'Sportive'])->assertSessionHasErrorsIn('nuovo', ['nome' => 'C\'è già un tag con questo nome.']);
        $this->post(route('associazioni.tag.store'), ['nome' => 'Nuovo', 'associazioni' => [(string) Str::uuid()]])->assertSessionHasErrorsIn('nuovo', 'associazioni.0');
        $this->put(route('associazioni.tag.update', $altro), ['nome' => 'Sportive'])->assertSessionHasErrorsIn($altro->id, 'nome');
        // Il suo stesso nome va bene
        $this->put(route('associazioni.tag.update', $tag), ['nome' => 'Sportive'])->assertSessionHasNoErrors();
        $this->assertSame(2, TagAssociazione::query()->count());
    }

    public function test_dopo_un_errore_restano_i_dati_scritti_solo_in_quel_tag(): void
    {
        $sportive = $this->tag('Sportive', [$this->alfa]);
        $padova = $this->tag('Padova');

        $pagina = $this->followingRedirects()->from(route('associazioni.tag.index'))
            ->put(route('associazioni.tag.update', $padova), ['nome' => 'Sportive', 'associazioni' => [$this->beta->id]])->assertOk();

        // In alto, con il collegamento alla scheda, e dentro la scheda
        $pagina->assertSee('<a href="#tag-'.$padova->id.'" class="alert-link">«Padova» non è stato salvato</a>', false)->assertDontSee('«Sportive» non è stato salvato')->assertDontSee('«Nuovo tag» non');
        $this->assertSame(2, substr_count((string) $pagina->getContent(), 'C&#039;è già un tag con questo nome.'));
        $this->assertMatchesRegularExpression('/id="a-'.$padova->id.'-'.$this->beta->id.'"\s+checked/', (string) $pagina->getContent());
        $this->assertMatchesRegularExpression('/id="a-'.$sportive->id.'-'.$this->alfa->id.'"\s+checked/', (string) $pagina->getContent());
        $this->assertDoesNotMatchRegularExpression('/id="a-'.$sportive->id.'-'.$this->beta->id.'"\s+checked/', (string) $pagina->getContent());
    }

    public function test_solo_il_super_admin_apre_e_cambia_i_tag(): void
    {
        $tag = $this->tag('Sportive', [$this->alfa]);
        $this->actingAs(Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->alfa->id]));

        $this->get(route('associazioni.tag.index'))->assertForbidden();
        $this->post(route('associazioni.tag.store'), ['nome' => 'Altro'])->assertForbidden();
        $this->put(route('associazioni.tag.update', $tag), ['nome' => 'Altro'])->assertForbidden();
        $this->delete(route('associazioni.tag.destroy', $tag))->assertForbidden();
        $this->assertSame(['Sportive'], TagAssociazione::query()->pluck('nome')->all());

        $this->post(route('logout'));
        $this->get(route('associazioni.tag.index'))->assertRedirect();
    }

    public function test_l_elenco_delle_associazioni_mostra_i_tag_e_si_filtra(): void
    {
        $sportive = $this->tag('Sportive', [$this->alfa]);

        $this->get(route('associazioni.index'))->assertOk()->assertSee('Totale: 2 associazioni')
            ->assertSee(route('associazioni.index', ['tag' => $sportive->id]), false);

        $this->get(route('associazioni.index', ['tag' => $sportive->id]))->assertOk()
            ->assertSee('Con il tag «Sportive»: 1 associazione')
            ->assertSee('/a/'.$this->alfa->slug)->assertDontSee('/a/'.$this->beta->slug)
            // I numeri in alto restano quelli di tutta la piattaforma
            ->assertSee('<b>2 di 2</b>', false);

        // Un tag che non c'è più non nasconde niente
        $this->get(route('associazioni.index', ['tag' => 'non-ce']))->assertOk()->assertSee('Totale: 2 associazioni');
    }

    public function test_i_tag_si_scelgono_anche_dalla_scheda_dell_associazione(): void
    {
        $sportive = $this->tag('Sportive', [$this->alfa]);
        $padova = $this->tag('Padova');
        $dati = ['nome' => 'Alfa Volley', 'email' => $this->alfa->email, 'attiva' => '1'];

        $this->get(route('associazioni.index', ['edit' => $this->alfa->id]))->assertOk()->assertSee('name="tag_presenti"', false)
            ->assertSee('id="tag-'.$sportive->id.'" checked', false)->assertDontSee('id="tag-'.$padova->id.'" checked', false);

        $this->put(route('associazioni.update', $this->alfa), $dati + ['tag_presenti' => '1', 'tag_associazione' => [$padova->id]])->assertSessionHasNoErrors();
        $this->assertSame(['Padova'], $this->alfa->tagAssociazione()->pluck('nome')->all());

        // Chi non manda le caselle, come un modulo aperto prima, non li tocca
        $this->put(route('associazioni.update', $this->alfa), $dati)->assertSessionHasNoErrors();
        $this->assertSame(['Padova'], $this->alfa->tagAssociazione()->pluck('nome')->all());

        $this->put(route('associazioni.update', $this->alfa), $dati + ['tag_presenti' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->alfa->tagAssociazione()->pluck('nome')->all());

        $this->put(route('associazioni.update', $this->alfa), $dati + ['tag_presenti' => '1', 'tag_associazione' => ['x']])->assertSessionHasErrors('tag_associazione.0');
    }

    public function test_dopo_un_guasto_la_scheda_tiene_i_tag_appena_scelti(): void
    {
        $sportive = $this->tag('Sportive', [$this->alfa]);
        $padova = $this->tag('Padova');
        $pagina = route('associazioni.index', ['edit' => $this->alfa->id]);
        Associazione::updating(fn () => throw new RuntimeException('database fermo'));

        $risposta = $this->followingRedirects()->from($pagina)
            ->put(route('associazioni.update', $this->alfa), ['nome' => 'Alfa Nuova', 'email' => $this->alfa->email, 'attiva' => '1', 'tag_presenti' => '1', 'tag_associazione' => [$padova->id]])
            ->assertOk()->assertSee('Errore durante l');

        $risposta->assertSee('id="tag-'.$padova->id.'" checked', false)->assertDontSee('id="tag-'.$sportive->id.'" checked', false);
        $this->assertSame(['Sportive'], $this->alfa->tagAssociazione()->pluck('nome')->all());
    }

    public function test_con_dei_tag_nel_registro_un_associazione_si_elimina_e_il_registro_si_pulisce(): void
    {
        $this->post(route('associazioni.tag.store'), ['nome' => 'Sportive', 'associazioni' => [$this->alfa->id]]);
        $righe = fn (): int => Activity::query()->where('subject_type', TagAssociazione::class)->whereNull('associazione_id')->count();
        $this->assertSame(1, $righe());

        $this->delete(route('associazioni.destroy', $this->alfa), ['conferma_nome' => 'Alfa Volley'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertModelMissing($this->alfa);
        $this->assertSame(1, $righe());

        // Una durata diversa da quella comune fa guardare di chi sono le righe
        $this->beta->impostazioni(RegistroSettings::class)->aggiorna(['giorni' => 90]);
        $this->travel(100)->days();
        $this->artisan('activitylog:clean --force')->assertSuccessful();
        $this->assertSame(1, $righe());
    }

    public function test_una_nuova_associazione_nasce_gia_con_i_suoi_tag(): void
    {
        $tag = $this->tag('Sportive');

        $this->post(route('associazioni.store'), ['nome' => 'Gamma', 'email' => 'gamma@example.com', 'attiva' => '1', 'tag_presenti' => '1', 'tag_associazione' => [$tag->id]])->assertSessionHasNoErrors();

        $this->assertSame(['Gamma'], $this->nomi($tag));
    }

    public function test_con_una_sola_associazione_i_tag_non_si_propongono(): void
    {
        $this->beta->delete();
        $this->assertFalse(TagAssociazione::servono());
        $this->get(route('associazioni.index'))->assertOk()->assertDontSee(route('associazioni.tag.index'));

        // Chi ne aveva già li può ancora togliere
        $this->tag('Sportive');
        $this->assertTrue(TagAssociazione::servono());
        $this->get(route('associazioni.index'))->assertOk()->assertSee(route('associazioni.tag.index'));
    }

    public function test_ogni_modifica_resta_nel_registro_dell_installazione_e_non_di_un_associazione(): void
    {
        // Un super admin può essere anche collegato a un'associazione
        $this->super->forceFill(['associazione_id' => $this->alfa->id])->save();
        Activity::query()->delete();

        $this->post(route('associazioni.tag.store'), ['nome' => 'Sportive', 'associazioni' => [$this->alfa->id]]);
        $tag = TagAssociazione::query()->sole();
        $this->put(route('associazioni.tag.update', $tag), ['nome' => 'Sport', 'associazioni' => [$this->alfa->id]]);
        $this->put(route('associazioni.update', $this->alfa), ['nome' => 'Alfa Volley', 'email' => $this->alfa->email, 'attiva' => '1', 'tag_presenti' => '1']);
        $this->delete(route('associazioni.tag.destroy', $tag));

        $righe = Activity::query()->where('subject_type', TagAssociazione::class)->orderBy('id')->get();
        $this->assertSame(['Tag di associazioni creato', 'Tag di associazioni modificato', 'Tag di un\'associazione cambiati', 'Tag di associazioni eliminato'], $righe->pluck('description')->all());
        $this->assertSame([null], $righe->pluck('associazione_id')->unique()->all());
        $this->assertSame(['nome' => 'Sportive', 'associazioni' => ['Alfa Volley']], $righe[0]->properties->all());
        $this->assertSame(['nome' => 'Alfa Volley', 'aggiunti' => [], 'tolti' => ['Sport']], $righe[2]->properties->all());
        $this->assertTrue($righe[0]->causer->is($this->super));
    }

    public function test_ricerca_e_seleziona_tutte_compaiono_con_molte_associazioni(): void
    {
        $this->get(route('associazioni.tag.index'))->assertOk()->assertDontSee('data-scelta-cerca', false);

        Associazione::factory()->count(7)->create();
        $this->get(route('associazioni.tag.index'))->assertOk()->assertSee('data-scelta-cerca', false)->assertSee('Seleziona tutte')->assertSee('scelta-associazioni.js');
    }
}
