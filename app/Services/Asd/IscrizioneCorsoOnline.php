<?php

namespace App\Services\Asd;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\PeriodoCorso;
use App\Models\PianoAbbonamento;
use App\Models\ServizioCorso;
use App\Models\Socio;
use App\Models\Tutela;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as Raccolta;
use Illuminate\Validation\ValidationException;

/**
 * Iscrizione ai corsi dal sito e dall'area soci. Chi sceglie piano, periodi
 * e servizi passa dallo stesso CorsiService della segreteria: posti, lista
 * d'attesa e quote seguono le stesse regole. Il tutore iscrive solo i minori
 * con una tutela attiva.
 */
class IscrizioneCorsoOnline
{
    public function __construct(
        private readonly CorsiService $corsi,
        private readonly PeriodiCentroEstivo $periodiCentro,
    ) {}

    /**
     * Corsi da mostrare: sul sito quelli scelti per il sito, in area soci
     * anche quelli che accettano solo iscrizioni online.
     *
     * @return Builder<Corso>
     */
    public function catalogo(Associazione $associazione, bool $sito): Builder
    {
        $query = Corso::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('associazione_id', $associazione->id)
            ->where('stato', Corso::STATO_ATTIVO)
            ->where(fn (Builder $q) => $q->whereNull('data_fine')->orWhereDate('data_fine', '>=', OraItaliana::oggi()->toDateString()))
            ->where(fn (Builder $q) => $q->where('sul_sito', true)->when(! $sito, fn (Builder $w) => $w->orWhere('iscrizioni_online', true)))
            ->orderBy('nome');

        return $associazione->corsi() === null ? $query->whereRaw('1 = 0') : $query;
    }

    /** Le iscrizioni online sono aperte oggi? */
    public function aperte(Corso $corso): bool
    {
        return $corso->iscrizioni_online && $corso->stato === Corso::STATO_ATTIVO
            && ($corso->iscrizioni_dal === null || $corso->iscrizioni_dal->lte(OraItaliana::giorno()))
            && ($corso->iscrizioni_al === null || $corso->iscrizioni_al->gte(OraItaliana::giorno()))
            && ($corso->data_fine === null || $corso->data_fine->gte(OraItaliana::giorno()));
    }

    /**
     * Quello che serve alla pagina del corso.
     *
     * @return array{piani: Collection<int, PianoAbbonamento>, periodi: Collection<int, PeriodoCorso>, pieni: list<string>, servizi: Collection<int, ServizioCorso>, posti: int|null, orari: Raccolta<int, string>, aperte: bool}
     */
    public function scheda(Corso $corso): array
    {
        $periodi = PeriodoCorso::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('corso_id', $corso->id)->whereDate('data_inizio', '>=', OraItaliana::oggi()->toDateString())->orderBy('data_inizio')->get();

        return [
            'piani' => PianoAbbonamento::query()->withoutGlobalScopes()->whereNull('deleted_at')
                ->where('corso_id', $corso->id)->where('attivo', true)->orderBy('prezzo')->get(),
            'periodi' => $periodi,
            'pieni' => array_values($this->periodiCentro->alCompleto($periodi)->pluck('id')->all()),
            'servizi' => ServizioCorso::query()->withoutGlobalScopes()->whereNull('deleted_at')
                ->where('corso_id', $corso->id)->where('attivo', true)->orderBy('nome')->get(),
            'posti' => $corso->capienza !== null && $periodi->isEmpty() ? max(0, $corso->capienza - $this->corsi->postiOccupati($corso)) : null,
            // Giorni e ore delle prossime lezioni, senza ripetizioni
            'orari' => Evento::query()->withoutGlobalScopes()->whereNull('deleted_at')->nonAnnullati()
                ->where('corso_id', $corso->id)->where('stato_pubblicazione', Evento::STATO_PUBBLICATO)
                ->whereBetween('data_evento', [OraItaliana::giorno(), OraItaliana::giorno()->addDays(28)])->orderBy('data_evento')->get(['id', 'data_evento', 'data_fine'])
                ->map(fn (Evento $l): string => $l->data_evento->translatedFormat('l H:i').($l->data_fine ? '–'.$l->data_fine->format('H:i') : ''))
                ->unique()->values(),
            'aperte' => $this->aperte($corso),
        ];
    }

    /**
     * Chi l'account può iscrivere: se stesso, se è socio, e i minori di cui è
     * tutore. La chiave è "me" o l'id della tutela.
     *
     * @return array<string, Socio>
     */
    public function persone(Account $account): array
    {
        $proprio = $account->socio_id === null ? null
            : Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('associazione_id', $account->associazione_id)->find($account->socio_id);
        $persone = $proprio instanceof Socio && $proprio->isAttivo() ? ['me' => $proprio] : [];
        foreach (Tutela::attivePer($account)->get() as $tutela) {
            if ($tutela->socio !== null && $tutela->socio->isAttivo()) {
                $persone[$tutela->id] = $tutela->socio;
            }
        }

        return $persone;
    }

    public function iscriviDa(Request $request, Corso $corso, Socio $socio): IscrizioneCorso
    {
        $dati = $request->validate([
            'piano_id' => ['nullable', 'uuid'],
            'periodi_scelti' => ['nullable', 'array', 'max:100'],
            'periodi_scelti.*' => ['uuid', 'distinct'],
            'servizi' => ['nullable', 'array', 'max:50'],
            'servizi.*' => ['uuid', 'distinct'],
        ], [], ['piano_id' => 'piano', 'periodi_scelti' => 'periodi']);

        if (! $socio->isAttivo()) {
            throw ValidationException::withMessages(['corso' => 'Per iscriversi ai corsi bisogna essere soci attivi.']);
        }
        if (! $this->aperte($corso)) {
            throw ValidationException::withMessages(['corso' => 'Le iscrizioni a questo corso sono chiuse.']);
        }
        $this->controllaEta($corso, $socio);

        $scheda = $this->scheda($corso);
        $piano = filled($dati['piano_id'] ?? null) ? $scheda['piani']->firstWhere('id', $dati['piano_id']) : null;
        if ($piano === null && $scheda['piani']->isNotEmpty() && $scheda['periodi']->isEmpty()) {
            throw ValidationException::withMessages(['piano_id' => 'Scegli un piano.']);
        }
        // Un periodo già cominciato non si sceglie da soli
        if (array_diff($dati['periodi_scelti'] ?? [], $scheda['periodi']->modelKeys()) !== []) {
            throw ValidationException::withMessages(['periodi' => 'Uno dei periodi scelti non è più disponibile.']);
        }

        return $this->corsi->iscrivi($corso, $socio, $piano, servizi: $dati['servizi'] ?? [], periodiScelti: $dati['periodi_scelti'] ?? [], online: true);
    }

    /** Età compiuta all'inizio del corso (o oggi, se è già cominciato). */
    private function controllaEta(Corso $corso, Socio $socio): void
    {
        if ($corso->eta_min === null && $corso->eta_max === null) {
            return;
        }
        if ($socio->data_nascita === null) {
            throw ValidationException::withMessages(['corso' => 'Per questo corso serve la data di nascita: chiedi alla segreteria di aggiungerla.']);
        }
        $giorno = $corso->data_inizio !== null && $corso->data_inizio->gt(OraItaliana::giorno()) ? $corso->data_inizio : OraItaliana::giorno();
        $eta = (int) $socio->data_nascita->diffInYears($giorno);
        if ($eta < ($corso->eta_min ?? 0) || $eta > ($corso->eta_max ?? 200)) {
            throw ValidationException::withMessages(['corso' => 'L\'età non rientra in quella prevista dal corso.']);
        }
    }

    /** Messaggio dopo l'invio, secondo lo stato in cui è nata l'iscrizione. */
    public function messaggio(IscrizioneCorso $iscrizione): string
    {
        return match (true) {
            $iscrizione->stato === IscrizioneCorso::STATO_IN_APPROVAZIONE => 'Richiesta inviata: l\'associazione ti risponde per email.',
            $iscrizione->stato === IscrizioneCorso::STATO_LISTA_ATTESA => 'Il corso è al completo: sei in lista d\'attesa.',
            $iscrizione->daPagareEntro() !== null => 'Iscrizione registrata. Paga la prima quota entro la scadenza per tenere il posto.',
            default => 'Iscrizione registrata.',
        };
    }

    /**
     * @param  list<string>  $socioIds
     * @return Collection<int, IscrizioneCorso>
     */
    public function delle(array $socioIds): Collection
    {
        return IscrizioneCorso::query()->withoutGlobalScopes()
            ->with(['corso' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()->select('id', 'nome'), 'socio' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'nome', 'cognome'), 'quota' => fn ($q) => $q->withoutGlobalScopes(['associazione', 'sede'])])
            ->whereIn('socio_id', $socioIds)
            ->where('stato', '!=', IscrizioneCorso::STATO_RITIRATA)
            ->where(fn (Builder $q) => $q->whereNull('data_fine')->orWhereDate('data_fine', '>=', OraItaliana::oggi()->toDateString()))
            ->orderByDesc('created_at')->get();
    }
}
