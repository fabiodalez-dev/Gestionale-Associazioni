<?php

namespace Tests\Concerns;

use App\Models\Associazione;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\Utente;
use Carbon\CarbonInterface;

/**
 * Istruttori, corsi e lezioni nei test della modalità ASD/SSD (issue #83,
 * fase 4).
 */
trait DatiIstruttori
{
    protected function utenteCon(string $ruolo, Associazione $associazione): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $associazione->id]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    protected function entraCome(Utente $utente): static
    {
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    protected function nuovoIstruttore(Associazione $associazione, array $attributi = []): Istruttore
    {
        return Istruttore::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $associazione->id,
            'nome' => 'Ivo',
            'cognome' => 'Allenatori',
            'tipo_compenso' => Istruttore::COMPENSO_ORARIO,
            'tariffa_oraria' => 20,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    protected function nuovoCorso(Associazione $associazione, array $attributi = []): Corso
    {
        return Corso::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $associazione->id,
            'nome' => 'Pallavolo under 14',
            'stato' => Corso::STATO_ATTIVO,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    protected function assegna(Istruttore $istruttore, Corso $corso, array $attributi = []): CorsoIstruttore
    {
        return CorsoIstruttore::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $corso->associazione_id,
            'corso_id' => $corso->id,
            'istruttore_id' => $istruttore->id,
        ]);
    }

    protected function lezione(Corso $corso, CarbonInterface $inizio, int $minuti = 90, ?Istruttore $istruttore = null, string $stato = Evento::STATO_PUBBLICATO): Evento
    {
        return Evento::factory()->create([
            'associazione_id' => $corso->associazione_id,
            'corso_id' => $corso->id,
            'istruttore_id' => $istruttore?->id,
            'titolo' => $corso->nome,
            'data_evento' => $inizio,
            'data_fine' => $inizio->copy()->addMinutes($minuti),
            'stato_pubblicazione' => $stato,
            'solo_soci' => true,
            'iscrizioni_aperte' => false,
        ]);
    }
}
