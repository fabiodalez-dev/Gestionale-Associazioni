<?php

namespace App\Services\Struttura;

use App\Models\AttivitaAdmin;
use App\Models\ConsegnaMateriale;
use App\Models\ManualePagina;
use App\Models\OpportunitaCrm;
use App\Models\PassaggioConsegne;
use App\Models\PrestitoAttrezzatura;
use App\Models\Progetto;
use App\Models\RichiestaSegreteria;
use App\Models\Scadenza;
use App\Models\Utente;
use App\Models\VerbaleFirmatario;
use App\Models\VocePassaggioConsegne;
use App\Services\Accesso\CambioCariche;
use App\Services\Segreteria\RichiesteSegreteria;
use App\Support\RuoliAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Raccoglie ciò che una persona ha in mano, lo passa ad altri e tiene la
 * lista fino al verbale. L'accesso finisce solo con terminaAccesso(), che
 * parte dalla conferma di chi può cambiare i ruoli.
 */
class PassaggioDiConsegne
{
    /** Voci che hanno una persona responsabile, e la colonna dove sta scritta. */
    public const CON_RESPONSABILE = [
        'scadenza' => [Scadenza::class, 'assegnato_a'],
        'attivita' => [AttivitaAdmin::class, 'assegnatario_id'],
        'progetto' => [Progetto::class, 'responsabile_id'],
        'trattativa' => [OpportunitaCrm::class, 'responsabile_id'],
        'procedura' => [ManualePagina::class, 'responsabile_utente_id'],
        'richiesta' => [RichiestaSegreteria::class, 'assegnata_a'],
    ];

    /** Cose che il gestionale non può sapere, proposte quando si apre un passaggio. */
    public const PROMEMORIA = [
        'banca' => 'Firma in banca, carte e accessi al conto',
        'pec' => 'Casella PEC, SPID e firma digitale dell\'associazione',
        'caselle' => 'Caselle email, sito e pagine social',
        'chiavi' => 'Chiavi, timbri, libri sociali e documenti su carta',
        'cassa' => 'Cassa contanti: conteggio e consegna',
        'comunicazioni' => 'Comunicazione del cambio a RUNTS e Agenzia delle Entrate, se cambia chi rappresenta l\'associazione',
    ];

    public function __construct(private readonly CambioCariche $cambio, private readonly RichiesteSegreteria $richieste) {}

    /**
     * @param  array{socio_id: ?string, utente_id: ?string, persona: string, incarico: ?string, data: string, note: ?string}  $dati
     * @param  list<string>  $promemoria  chiavi di PROMEMORIA
     */
    public function apri(string $associazioneId, array $dati, array $promemoria): PassaggioConsegne
    {
        return DB::transaction(function () use ($associazioneId, $dati, $promemoria): PassaggioConsegne {
            $passaggio = PassaggioConsegne::create(['associazione_id' => $associazioneId] + $dati);
            $this->aggiorna($passaggio);
            foreach (array_intersect_key(self::PROMEMORIA, array_flip($promemoria)) as $titolo) {
                $this->aggiungi($passaggio, $titolo, null);
            }

            return $passaggio;
        });
    }

    /**
     * Rilegge ciò che la persona ha in mano: aggiunge le cose nuove e segna
     * come fatte quelle sistemate altrove. Ciò che ha deciso una persona resta.
     *
     * @return int voci nuove, o tornate da fare
     */
    public function aggiorna(PassaggioConsegne $passaggio): int
    {
        return DB::transaction(function () use ($passaggio): int {
            $this->blocca($passaggio);
            $note = $passaggio->voci()->whereNotNull('riferimento_id')->get()->keyBy(fn (VocePassaggioConsegne $v): string => $v->tipo.'|'.$v->riferimento_id);
            $trovate = $this->raccogli($passaggio);
            $nuove = 0;
            foreach ($trovate as $chiave => $dati) {
                $voce = $note->get($chiave);
                if ($voce === null) {
                    $passaggio->voci()->create($dati + ['associazione_id' => $passaggio->associazione_id]);
                    $nuove++;
                } elseif ($voce->esito === VocePassaggioConsegne::PASSATA) {
                    // Passata a qualcuno e poi ridata a chi lascia
                    $voce->update($dati + ['esito' => VocePassaggioConsegne::DA_FARE, 'passata_a' => null, 'fatta_il' => null, 'fatta_da' => null]);
                    $nuove++;
                } else {
                    $voce->update(['titolo' => $dati['titolo'], 'dettaglio' => $dati['dettaglio']]);
                }
            }
            foreach ($note->diffKeys($trovate) as $voce) {
                if ($voce->esito === VocePassaggioConsegne::DA_FARE) {
                    $voce->update(['esito' => VocePassaggioConsegne::FATTA, 'nota' => $voce->nota ?? 'Risulta già sistemata', 'fatta_il' => now()]);
                }
            }

            return $nuove;
        });
    }

    public function aggiungi(PassaggioConsegne $passaggio, string $titolo, ?string $dettaglio): void
    {
        $this->blocca($passaggio);
        $passaggio->voci()->create(['associazione_id' => $passaggio->associazione_id, 'tipo' => VocePassaggioConsegne::ALTRO, 'titolo' => $titolo, 'dettaglio' => $dettaglio]);
    }

    /** Spunta una voce, o la riporta da fare. Una voce passata ha già cambiato persona e resta com'è. */
    public function segna(VocePassaggioConsegne $voce, string $esito, ?string $nota, Utente $chi): void
    {
        DB::transaction(function () use ($voce, $esito, $nota, $chi): void {
            $this->blocca($voce->passaggio()->withoutGlobalScopes()->sole());
            if ($voce->refresh()->esito === VocePassaggioConsegne::PASSATA) {
                throw ValidationException::withMessages(['esito' => 'Questa voce è già passata a '.$voce->passata_a.'.']);
            }
            $fatta = $esito !== VocePassaggioConsegne::DA_FARE;
            $voce->update(['esito' => $esito, 'nota' => $nota, 'fatta_il' => $fatta ? now() : null, 'fatta_da' => $fatta ? $chi->nome_completo : null]);
        });
    }

    /**
     * Passa le voci scelte a un'altra persona dello staff. Quelle che non può
     * seguire restano da fare, con il motivo.
     *
     * @param  list<string>  $voci
     * @return array{passate: int, no: list<string>}
     */
    public function passa(PassaggioConsegne $passaggio, array $voci, Utente $a, Utente $chi): array
    {
        return DB::transaction(function () use ($passaggio, $voci, $a, $chi): array {
            $this->blocca($passaggio);
            $esito = ['passate' => 0, 'no' => []];
            foreach ($passaggio->voci()->whereKey($voci)->where('esito', VocePassaggioConsegne::DA_FARE)->get() as $voce) {
                $riga = $this->riga($passaggio, $voce);
                if ($riga === null) {
                    $esito['no'][] = $voce->titolo.': non è più di '.$passaggio->persona.', aggiorna l\'elenco';
                } elseif (! $chi->can('update', $riga)) {
                    $esito['no'][] = $voce->titolo.': non hai il permesso di modificarla';
                } elseif (! $this->puoSeguire($a, $riga)) {
                    $esito['no'][] = $voce->titolo.': '.$a->nome_completo.' non può seguirla con i ruoli che ha';
                } else {
                    $riga->update([self::CON_RESPONSABILE[$voce->tipo][1] => $a->id]);
                    $voce->update(['esito' => VocePassaggioConsegne::PASSATA, 'passata_a' => $a->nome_completo, 'fatta_il' => now(), 'fatta_da' => $chi->nome_completo]);
                    $esito['passate']++;
                }
            }

            return $esito;
        });
    }

    /**
     * Ultimo giorno di accesso di un operatore. Chi chiama ha già controllato
     * assegnaRuoli e raccolto la conferma.
     */
    public function terminaAccesso(VocePassaggioConsegne $voce, Utente $utente, string $fino, Utente $chi): void
    {
        DB::transaction(function () use ($voce, $utente, $fino, $chi): void {
            $this->blocca($voce->passaggio()->withoutGlobalScopes()->sole());
            $utente->update(['accesso_fino_al' => $fino]);
            $voce->update([
                'esito' => VocePassaggioConsegne::FATTA, 'nota' => 'Ultimo giorno di accesso: '.Carbon::parse($fino)->format('d/m/Y'),
                'fatta_il' => now(), 'fatta_da' => $chi->nome_completo,
            ]);
        });
    }

    /** @return int voci ancora da fare: con zero il passaggio è chiuso */
    public function chiudi(PassaggioConsegne $passaggio, Utente $chi): int
    {
        return DB::transaction(function () use ($passaggio, $chi): int {
            $this->aggiorna($passaggio);
            $mancano = $passaggio->voci()->where('esito', VocePassaggioConsegne::DA_FARE)->count();
            if ($mancano === 0) {
                $passaggio->update(['stato' => PassaggioConsegne::CHIUSO, 'chiuso_il' => now(), 'chiuso_da' => $chi->nome_completo]);
            }

            return $mancano;
        });
    }

    /**
     * Staff a cui si può passare qualcosa, senza chi lascia.
     *
     * @return Collection<int, Utente>
     */
    public function riceventi(PassaggioConsegne $passaggio): Collection
    {
        return Utente::query()->conAccesso()->where('associazione_id', $passaggio->associazione_id)
            ->when($passaggio->utente_id !== null, fn (Builder $q) => $q->whereKeyNot($passaggio->utente_id))
            ->orderBy('nome')->orderBy('cognome')->get()->toBase();
    }

    /** @return array<string, array{tipo: string, riferimento_id: string, titolo: string, dettaglio: ?string}> */
    private function raccogli(PassaggioConsegne $passaggio): array
    {
        $voci = [];
        $metti = function (string $tipo, string $id, string $titolo, ?string $dettaglio) use (&$voci): void {
            $voci[$tipo.'|'.$id] = ['tipo' => $tipo, 'riferimento_id' => $id, 'titolo' => mb_substr($titolo, 0, 255), 'dettaglio' => $dettaglio === null ? null : mb_substr($dettaglio, 0, 255)];
        };
        $utente = $passaggio->utente_id === null ? null : Utente::query()->conAccesso()->where('associazione_id', $passaggio->associazione_id)->find($passaggio->utente_id);
        if ($utente !== null) {
            $metti('accesso', $utente->id, 'Accesso con '.$utente->email, 'Ruoli: '.(implode(', ', array_map(RuoliAssociazione::label(...), $this->cambio->ruoli($utente))) ?: 'operatore').' · '.$this->cambio->sedi($utente));
        }
        if ($passaggio->utente_id !== null) {
            foreach (array_keys(self::CON_RESPONSABILE) as $tipo) {
                foreach ($this->aperte($tipo, $passaggio)->get() as $riga) {
                    $metti($tipo, (string) $riga->getKey(), ...$this->descrivi($riga));
                }
            }
        }
        $firme = VerbaleFirmatario::query()->where('associazione_id', $passaggio->associazione_id)->whereNull('firmato_at')->whereHas('verbale')->with('verbale')
            ->where(fn (Builder $q) => $q->where(fn (Builder $s) => $s->whereNotNull('socio_id')->where('socio_id', $passaggio->socio_id))
                ->orWhere(fn (Builder $u) => $u->whereNotNull('utente_id')->where('utente_id', $passaggio->utente_id)));
        foreach ($firme->get() as $firma) {
            $metti('firma', $firma->id, $firma->verbale->titolo ?? 'Verbale', $firma->ruolo);
        }
        if ($passaggio->socio_id !== null) {
            $prestiti = PrestitoAttrezzatura::query()->withoutGlobalScope('sede')->attivi()->where('associazione_id', $passaggio->associazione_id)->where('socio_id', $passaggio->socio_id)
                ->with(['attrezzatura' => fn ($q) => $q->withoutGlobalScopes()]);
            foreach ($prestiti->get() as $prestito) {
                $metti('prestito', $prestito->id, $prestito->quantita.' × '.($prestito->attrezzatura->nome ?? 'Attrezzatura'), $this->entro($prestito->restituzione_prevista, 'da rendere entro il'));
            }
            $materiale = ConsegnaMateriale::query()->where('associazione_id', $passaggio->associazione_id)->where('socio_id', $passaggio->socio_id)->whereNull('reso_il')
                ->whereHas('articolo', fn (Builder $q) => $q->where('da_restituire', true))->with('articolo');
            foreach ($materiale->get() as $consegna) {
                $metti('materiale', $consegna->id, $consegna->quantita.' × '.($consegna->articolo->nome ?? 'Materiale').($consegna->taglia ? ' ('.$consegna->taglia.')' : ''), $this->entro($consegna->consegnato_il, 'consegnato il'));
            }
        }

        return $voci;
    }

    /**
     * Righe ancora aperte affidate a chi lascia.
     *
     * @return Builder<covariant Model>
     */
    private function aperte(string $tipo, PassaggioConsegne $passaggio): Builder
    {
        [$modello, $colonna] = self::CON_RESPONSABILE[$tipo];
        $query = $modello::query()->withoutGlobalScope('sede')->where('associazione_id', $passaggio->associazione_id)->where($colonna, $passaggio->utente_id);

        return match ($tipo) {
            'scadenza' => $query->where('stato', Scadenza::STATO_ATTIVA),
            'attivita' => $query->where('stato', AttivitaAdmin::STATO_APERTA),
            'progetto' => $query->where('stato', '!=', Progetto::STATO_CONCLUSO),
            'trattativa' => $query->whereNull('esito'),
            'richiesta' => $query->where('stato', '!=', RichiestaSegreteria::CHIUSA),
            default => $query,
        };
    }

    /** @return array{0: string, 1: ?string} titolo e dettaglio */
    private function descrivi(Model $riga): array
    {
        return match (true) {
            $riga instanceof Scadenza => [$riga->titolo, $this->entro($riga->data_scadenza, 'entro il')],
            $riga instanceof AttivitaAdmin => [$riga->titolo, $this->entro($riga->scadenza, 'entro il')],
            $riga instanceof Progetto => [$riga->nome, $riga->stato],
            $riga instanceof OpportunitaCrm => [$riga->titolo, OpportunitaCrm::PIPELINE[$riga->pipeline]['nome'] ?? null],
            $riga instanceof ManualePagina => [$riga->titolo, null],
            // Il verbale gira fuori dalla segreteria: né chi ha scritto né l'oggetto
            $riga instanceof RichiestaSegreteria => ['Richiesta del '.$riga->created_at?->format('d/m/Y'), RichiestaSegreteria::ARGOMENTI[$riga->argomento] ?? null],
            default => ['', null],
        };
    }

    /** La riga da passare, solo se è ancora aperta e di chi lascia. */
    private function riga(PassaggioConsegne $passaggio, VocePassaggioConsegne $voce): ?Model
    {
        return $passaggio->utente_id === null || ! isset(self::CON_RESPONSABILE[$voce->tipo])
            ? null
            : $this->aperte($voce->tipo, $passaggio)->whereKey($voce->riferimento_id)->lockForUpdate()->first();
    }

    private function puoSeguire(Utente $utente, Model $riga): bool
    {
        return $riga instanceof RichiestaSegreteria
            ? $this->richieste->incaricabili($riga)->contains('id', $utente->id)
            : $utente->can('viewAny', $riga::class);
    }

    private function entro(?\DateTimeInterface $data, string $testo): ?string
    {
        return $data === null ? null : $testo.' '.$data->format('d/m/Y');
    }

    /** Rilegge la riga bloccandola: un passaggio chiuso è un verbale e non cambia. */
    private function blocca(PassaggioConsegne $passaggio): void
    {
        PassaggioConsegne::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($passaggio->id);
        if ($passaggio->refresh()->chiuso()) {
            throw ValidationException::withMessages(['passaggio' => 'Il passaggio di consegne è chiuso: non si può più cambiare.']);
        }
    }
}
