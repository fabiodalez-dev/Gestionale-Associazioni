<?php

namespace App\Services\VolontariTurni;

use App\Models\Associazione;
use App\Models\CandidaturaVolontario;
use App\Models\Mansione;
use App\Models\RegolaConservazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Notifications\VolontariTurni\CandidaturaVolontarioNotification;
use App\Services\Soci\SocioService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/** Posizioni aperte sul sito: candidature ricevute e volontari che ne nascono. */
class CandidatureVolontari
{
    /** Mesi dopo cui si può cancellare una candidatura chiusa, se l'associazione non ha scelto altro. */
    private const MESI_CONSERVAZIONE = 6;

    public function __construct(private readonly SocioService $soci, private readonly RegistroVolontari $registro) {}

    /**
     * Alla prima posizione messa sul sito nasce la regola di conservazione;
     * dopo, se l'associazione la toglie, non torna da sola.
     *
     * @return int|null mesi della regola appena creata
     */
    public function preparaConservazione(string $associazioneId): ?int
    {
        $regola = ['associazione_id' => $associazioneId, 'categoria' => 'candidature_volontari'];
        if (RegolaConservazione::allTenants()->where($regola)->exists() || CandidaturaVolontario::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->exists()) {
            return null;
        }
        RegolaConservazione::create($regola + ['mesi' => self::MESI_CONSERVAZIONE]);

        return self::MESI_CONSERVAZIONE;
    }

    /** @param  array<string, mixed>  $dati  dati validati del modulo pubblico */
    public function ricevi(Mansione $posizione, array $dati): void
    {
        $dati['email'] = mb_strtolower(trim((string) $dati['email']));
        $candidatura = DB::transaction(function () use ($posizione, $dati): ?CandidaturaVolontario {
            // Due invii insieme passano uno alla volta
            Mansione::query()->withoutGlobalScopes()->whereKey($posizione->id)->lockForUpdate()->first();
            $nuova = new CandidaturaVolontario($dati + [
                'associazione_id' => $posizione->associazione_id, 'mansione_id' => $posizione->id, 'posizione' => $posizione->nome, 'sede_id' => $posizione->sede_id,
            ]);
            // Stessa email con un altro nome: può essere un genitore che scrive per due figli
            $doppia = CandidaturaVolontario::query()->withoutGlobalScopes()->where('associazione_id', $posizione->associazione_id)
                ->where('mansione_id', $posizione->id)->where('email', $dati['email'])->whereIn('stato', CandidaturaVolontario::APERTE)->get()
                ->contains(fn (CandidaturaVolontario $c): bool => $c->stessoNome($nuova->nome, $nuova->cognome));

            return $doppia ? null : tap($nuova)->save();
        });

        if ($candidatura !== null) {
            $this->avvisa($candidatura);
        }
    }

    /** La scheda della stessa persona: stesso nome, più email o data di nascita. Anche nel cestino o di un'altra sede. */
    public function schedaEsistente(CandidaturaVolontario $candidatura): ?Socio
    {
        return Socio::query()->withoutGlobalScopes()->where('associazione_id', $candidatura->associazione_id)
            ->where(fn ($q) => $q->whereRaw('LOWER(email) = ?', [$candidatura->email])->orWhereDate('data_nascita', $candidatura->data_nascita->toDateString()))
            ->orderByRaw('deleted_at IS NOT NULL')->orderBy('created_at')->get()
            ->first(fn (Socio $s): bool => $candidatura->stessoNome($s->nome, $s->cognome));
    }

    /**
     * Fa della persona un volontario: con una scheda socio (trovata o nuova),
     * con l'iscrizione nel registro dei volontari, o con tutte e due.
     *
     * @param  array<string, mixed>|null  $registro  dati validati per il registro, null = non iscrivere
     */
    public function accogli(CandidaturaVolontario $candidatura, bool $conScheda, ?array $registro): CandidaturaVolontario
    {
        return DB::transaction(function () use ($candidatura, $conScheda, $registro): CandidaturaVolontario {
            // Una alla volta per associazione: due candidature della stessa persona non fanno due schede
            Associazione::query()->whereKey($candidatura->associazione_id)->lockForUpdate()->first();
            $candidatura = CandidaturaVolontario::query()->lockForUpdate()->findOrFail($candidatura->id);
            if (! $candidatura->aperta()) {
                throw ValidationException::withMessages(['candidatura' => 'Questa candidatura è già stata chiusa.']);
            }
            if (! $conScheda && $registro === null) {
                throw ValidationException::withMessages(['candidatura' => 'Scegli almeno una cosa tra scheda e registro.']);
            }

            $socio = $conScheda ? $this->scheda($candidatura) : null;
            if ($registro !== null && ($socio === null || ! VolontarioRegistro::query()->where('socio_id', $socio->id)->attivi()->exists())) {
                Gate::authorize('create', VolontarioRegistro::class);
                $this->registro->iscrivi($candidatura->associazione_id, $registro, $socio);
            }
            $candidatura->update(['stato' => CandidaturaVolontario::ACCOLTA, 'decisa_il' => now(), 'socio_id' => $socio?->id]);

            return $candidatura;
        });
    }

    private function scheda(CandidaturaVolontario $candidatura): Socio
    {
        $socio = $this->schedaEsistente($candidatura);
        if ($socio !== null) {
            // Con i filtri di sede e cestino: se non si vede da qui, non si tocca da qui
            if (Socio::query()->whereKey($socio->id)->doesntExist() || $socio->isCessato()) {
                throw ValidationException::withMessages(['candidatura' => 'Questa persona ha già una scheda, ma è cessata, nel cestino o di un\'altra sede: sistemala prima di accogliere la candidatura.']);
            }
            Gate::authorize('update', $socio);
        } else {
            Gate::authorize('create', Socio::class);
            $occupata = Socio::query()->withoutGlobalScopes()->where('associazione_id', $candidatura->associazione_id)->whereRaw('LOWER(email) = ?', [$candidatura->email])->exists();
            $socio = $this->soci->crea([
                'associazione_id' => $candidatura->associazione_id,
                'sede_id' => $candidatura->sede_id,
                'nome' => $candidatura->nome,
                'cognome' => $candidatura->cognome,
                'data_nascita' => $candidatura->data_nascita->toDateString(),
                // L'email è unica tra i soci: quella di un genitore già socio resta solo tra i dati del tutore
                'email' => $occupata ? null : $candidatura->email,
                'telefono' => $candidatura->telefono,
                'tutore_nome' => $candidatura->tutore_nome,
                'tutore_telefono' => $candidatura->tutore_telefono,
                'tutore_email' => $candidatura->tutore_email,
                'data_iscrizione' => today()->toDateString(),
                // Fare il volontario non vuol dire essere socio: lo decide l'associazione
                'stato' => Socio::STATO_IN_ATTESA,
            ], generaTessera: false);
        }
        $socio->update(['volontario_attivo' => true]);
        if ($candidatura->mansione_id !== null) {
            $socio->mansioni()->syncWithoutDetaching([$candidatura->mansione_id]);
        }

        return $socio;
    }

    /** Se l'avviso non parte la candidatura resta valida. */
    private function avvisa(CandidaturaVolontario $candidatura): void
    {
        try {
            $admin = Utente::query()->withoutGlobalScopes()->where('associazione_id', $candidatura->associazione_id)
                ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)->where('attivo', true)->get();
            Notification::send($admin, new CandidaturaVolontarioNotification($candidatura));
        } catch (\Throwable $e) {
            Log::error('Candidatura volontario: avviso non inviato', ['candidatura_id' => $candidatura->id, 'error' => $e->getMessage()]);
        }
    }
}
