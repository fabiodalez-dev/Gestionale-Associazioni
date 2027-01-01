<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Issue #83, fase 6 — codice fiscale del tutore nella scheda del socio
 * (SocioRequest, form di creazione e modifica, scheda): facoltativo,
 * validato, in maiuscolo; un form senza il campo non lo azzera.
 */
class TutoreCodiceFiscaleTest extends TestCase
{
    use RefreshDatabase;

    private const CF_TUTORE = 'BNCNNA80A41H501R';

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return array_merge([
            'nome' => 'Luca',
            'cognome' => 'Giovane',
            'email' => 'luca.giovane@example.com',
            'data_iscrizione' => OraItaliana::oggi()->toDateString(),
            'data_nascita' => OraItaliana::giorno()->subYears(12)->toDateString(),
            'stato' => Socio::STATO_ATTIVO,
            'telefono' => '3331234567',
            'privacy_consenso' => '1',
            'genera_tessera' => '0',
            'tutore_nome' => 'Anna Giovane',
            'tutore_telefono' => '3399876543',
            'tutore_email' => 'anna.giovane@example.com',
        ], $override);
    }

    public function test_salvato_in_maiuscolo_e_mostrato_nella_scheda(): void
    {
        $this->actingAs($this->admin)->get('/soci/crea')->assertOk()->assertSee('name="tutore_codice_fiscale"', false);

        $this->actingAs($this->admin)
            ->post('/soci', $this->payload(['tutore_codice_fiscale' => ' '.strtolower(self::CF_TUTORE).' ']))
            ->assertSessionHasNoErrors();

        $socio = Socio::query()->withoutGlobalScopes()->where('email', 'luca.giovane@example.com')->sole();
        $this->assertSame(self::CF_TUTORE, $socio->tutore_codice_fiscale);

        $this->actingAs($this->admin)->get(route('soci.show', $socio))->assertOk()
            ->assertSee('data-tutore-cf', false)
            ->assertSee('C.F. '.self::CF_TUTORE);
        $this->actingAs($this->admin)->get(route('soci.edit', $socio))->assertOk()
            ->assertSee('value="'.self::CF_TUTORE.'"', false);
    }

    public function test_codice_non_valido_rifiutato_e_campo_facoltativo(): void
    {
        $this->actingAs($this->admin)
            ->post('/soci', $this->payload(['tutore_codice_fiscale' => 'BNCNNA80A41H501X']))
            ->assertSessionHasErrors('tutore_codice_fiscale');

        $this->actingAs($this->admin)
            ->post('/soci', $this->payload(['tutore_codice_fiscale' => '']))
            ->assertSessionHasNoErrors();
        $this->assertNull(Socio::query()->withoutGlobalScopes()->where('email', 'luca.giovane@example.com')->sole()->tutore_codice_fiscale);
    }

    public function test_un_form_senza_il_campo_non_lo_azzera(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'codice_fiscale' => null,
            'email' => 'luca.giovane@example.com',
            'tutore_codice_fiscale' => self::CF_TUTORE,
        ]);

        $this->actingAs($this->admin)
            ->put(route('soci.update', $socio), $this->payload(['numero_socio' => $socio->numero_socio]))
            ->assertSessionHasNoErrors();
        $this->assertSame(self::CF_TUTORE, $socio->fresh()->tutore_codice_fiscale);

        $this->actingAs($this->admin)
            ->put(route('soci.update', $socio), $this->payload(['numero_socio' => $socio->numero_socio, 'tutore_codice_fiscale' => '']))
            ->assertSessionHasNoErrors();
        $this->assertNull($socio->fresh()->tutore_codice_fiscale);
    }
}
