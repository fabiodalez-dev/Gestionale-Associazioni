<?php

namespace App\Services\Adempimenti;

use App\Models\AffiliazioneSportiva;
use App\Models\Associazione;
use App\Models\Carica;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\PraticaRegistro;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Models\VolontarioRegistro;
use App\Support\OraItaliana;
use Illuminate\Support\Carbon;

/**
 * Dati già presenti nel gestionale da riportare sul portale del RUNTS o del
 * Registro delle attività sportive.
 */
class DatiRegistri
{
    /** Intestazioni di attivita(), nello stesso ordine. */
    public const COLONNE_ATTIVITA = ['Attività', 'Tipo', 'Disciplina', 'Dal', 'Al', 'Partecipanti'];

    /**
     * @return array<string, string> etichetta => valore, vuoto se manca
     */
    public function perPratica(Associazione $associazione, PraticaRegistro $pratica): array
    {
        $dati = [
            'Denominazione' => (string) $associazione->nome,
            'Codice fiscale' => (string) $associazione->codice_fiscale,
            'Partita IVA (se c\'è)' => (string) $associazione->partita_iva,
            'Sede legale' => trim(implode(' ', array_filter([$associazione->indirizzo, $associazione->cap, $associazione->citta, $associazione->provincia]))),
            'Email' => (string) $associazione->email,
            'Telefono' => (string) $associazione->telefono,
        ];
        if (in_array($pratica->tipo, ['iscrizione', 'cariche', 'sport'], true)) {
            foreach (Carica::query()->with('socio')->attive()->orderBy('ruolo')->get() as $carica) {
                $socio = $carica->socio;
                $voce = $carica->ruolo.': '.($socio->nome_completo ?? '');
                $dati[$voce] = trim(($socio->codice_fiscale ?? '').', dal '.$carica->inizio->format('d/m/Y'), ', ');
            }
        }
        if (in_array($pratica->tipo, ['iscrizione', 'numeri'], true)) {
            $al = $pratica->tipo === 'numeri' ? Carbon::create($pratica->evento_il->year, 12, 31) : OraItaliana::giorno();
            $dati['Soci attivi oggi'] = (string) Socio::query()->where('stato', Socio::STATO_ATTIVO)->count();
            $dati['Volontari nel registro al '.$al->format('d/m/Y')] = (string) VolontarioRegistro::query()->where('sezione', 'stabile')->whereDate('iniziato_il', '<=', $al)
                ->where(fn ($q) => $q->whereNull('cessato_il')->orWhereDate('cessato_il', '>', $al))->count();
        }
        if ($pratica->tipo === 'sport') {
            foreach (AffiliazioneSportiva::query()->where('attiva', true)->get() as $affiliazione) {
                $dati['Affiliazione a '.$affiliazione->nome] = (string) $affiliazione->codice_affiliazione;
            }
            $anno = $pratica->evento_il->year;
            $tesserati = TesseramentoSportivo::query()->with('socio')->whereDate('data_inizio', '<=', "$anno-12-31")
                ->where(fn ($q) => $q->whereNull('data_scadenza')->orWhereDate('data_scadenza', '>=', "$anno-01-01"))->get();
            foreach (TesseramentoSportivo::QUALIFICHE as $codice => $nome) {
                $numero = $tesserati->where('qualifica_sportiva', $codice)->unique('socio_id')->count();
                if ($numero > 0) {
                    $dati['Tesserati nel '.$anno.', '.mb_strtolower($nome)] = (string) $numero;
                }
            }
            $dati['Tesserati minorenni al 31/12/'.$anno] = (string) $tesserati->unique('socio_id')
                ->filter(fn (TesseramentoSportivo $t) => $t->socio?->data_nascita?->copy()->addYears(18)->gt(Carbon::create($anno, 12, 31)) ?? false)->count();
        }

        return $dati;
    }

    /**
     * Corsi e centri estivi dell'anno: l'attività didattica e formativa che
     * l'associazione carica da sé (quella sportiva la carica l'ente affiliante).
     *
     * @return list<array{nome: string, tipo: string, disciplina: string, dal: string, al: string, partecipanti: int}>
     */
    public function attivita(int $anno): array
    {
        return array_values(Corso::query()->withCount(['iscrizioni' => fn ($q) => $q->whereIn('stato', IscrizioneCorso::STATI_OCCUPANO_POSTO)])->where('stato', '!=', Corso::STATO_BOZZA)
            ->whereDate('data_inizio', '<=', "$anno-12-31")->where(fn ($q) => $q->whereNull('data_fine')->orWhereDate('data_fine', '>=', "$anno-01-01"))
            ->orderBy('data_inizio')->get()
            ->map(fn (Corso $c) => [
                'nome' => $c->nome,
                'tipo' => Corso::TIPI[$c->tipo] ?? (string) $c->tipo,
                'disciplina' => (string) $c->disciplina,
                'dal' => (string) $c->data_inizio?->format('d/m/Y'),
                'al' => (string) $c->data_fine?->format('d/m/Y'),
                'partecipanti' => (int) $c->iscrizioni_count,
            ])->all());
    }
}
