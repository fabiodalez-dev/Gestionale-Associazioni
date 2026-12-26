<?php

namespace App\Services\Privacy;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Consenso;
use App\Models\EmailQueue;
use App\Models\PresaVisione;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\VersioneTesto;
use App\Services\Email\EmailLayout;
use App\Services\Email\EmailService;
use App\Settings\ModuliSettings;
use App\Settings\TestiSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Prese visione dei testi dell'associazione: chi deve leggerli, chi ha
 * confermato, email con il link per chi non entra. Non blocca mai niente.
 */
class PreseVisione
{
    public const TEMPLATE = 'presa_visione';

    private const GIORNI_LINK = 90;

    private const GIORNI_PROMEMORIA = 30;

    public function __construct(private readonly EmailService $email, private readonly EmailLayout $layout) {}

    /** @return Collection<int, VersioneTesto> */
    public function leggibili(string $associazioneId): Collection
    {
        return VersioneTesto::forAssociazione($associazioneId)->leggibili()->orderBy('tipo')->orderBy('numero')->get();
    }

    /** Testi e consensi che aspettano una risposta di chi guarda: per un minorenne risponde solo chi ne ha la tutela. */
    public function daGuardare(Socio $socio, bool $comeTutore = false): int
    {
        if (! $socio->partecipaAllaVitaSociale() || ($socio->isMinorenne() && ! $comeTutore)) {
            return 0;
        }

        return VersioneTesto::forAssociazione($socio->associazione_id)->correnti()->where('chiedi_presa_visione', true)
            ->whereNotIn('id', PresaVisione::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->select('versione_id'))->count()
            + count($this->consensiCambiati($socio));
    }

    /**
     * Soci a cui è chiesta la presa visione e che non hanno confermato.
     *
     * @return Builder<Socio>
     */
    public function mancanti(VersioneTesto $versione): Builder
    {
        return Socio::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $versione->associazione_id)
            ->whereIn('stato', Socio::STATI_CON_ACCESSO_AREA_SOCI)->sociEffettivi($versione->associazione_id)
            ->whereNotIn('id', PresaVisione::query()->withoutGlobalScopes()->where('versione_id', $versione->id)->select('socio_id'))
            ->orderBy('cognome')->orderBy('nome')->orderBy('id');
    }

    /**
     * Una sola conferma per socio e versione: la prima resta.
     *
     * @param  array{modo: string, confermata_da: string, account_id?: string|null, registrata_da?: string|null}  $dati
     */
    public function conferma(VersioneTesto $versione, Socio $socio, array $dati): PresaVisione
    {
        return PresaVisione::query()->withoutGlobalScopes()->createOrFirst(
            ['versione_id' => $versione->id, 'socio_id' => $socio->id],
            ['associazione_id' => $versione->associazione_id, 'confermata_at' => now(), 'confermata_da' => mb_substr($dati['confermata_da'], 0, 200)] + $dati,
        );
    }

    /**
     * A chi scrivere: per un minorenne sempre a chi ne ha la tutela, anche se
     * il minorenne ha un suo indirizzo. L'indirizzo scritto nella scheda non
     * vale più se è quello di un account con la tutela revocata o scaduta: dal
     * link si conferma al posto del minorenne.
     *
     * @return array{email: string, nome: string}|null
     */
    public function recapito(Socio $socio): ?array
    {
        if (! $socio->isMinorenne()) {
            return filled($socio->email) ? ['email' => (string) $socio->email, 'nome' => $socio->nome_completo] : null;
        }
        if (filled($socio->tutore_email) && Tutela::indirizzoAffidabile($socio, (string) $socio->tutore_email)) {
            return ['email' => (string) $socio->tutore_email, 'nome' => $socio->tutore_nome ?: 'Tutore di '.$socio->nome_completo];
        }
        $account = Account::allTenants()->find(Tutela::perSocio($socio)?->account_id);

        return $account?->isAttivo() ? ['email' => $account->email, 'nome' => $account->nome_completo] : null;
    }

    /** @return array{email: string, nome: string}|null */
    public function recapitoAttivo(Socio $socio): ?array
    {
        return $socio->email_opt_out || $socio->emailNonFunziona() ? null : $this->recapito($socio);
    }

    /** Il link vale solo per chi lo ha ricevuto: se cambia l'indirizzo o la tutela, si chiude. */
    public function link(VersioneTesto $versione, Socio $socio, string $email): string
    {
        return URL::temporarySignedRoute('testi.link', now()->addDays(self::GIORNI_LINK), ['versione' => $versione->id, 'socio' => $socio->id, 'a' => self::impronta($email)]);
    }

    /** L'email come si mostra al pannello: chi legge lo storico non deve poter confermare al posto del socio. */
    public static function senzaLink(string $html): string
    {
        return (string) preg_replace('#href="[^"]*/condivisi/testi/[^"]*"#', '', $html);
    }

    public static function impronta(string $email): string
    {
        return substr(hash('sha256', mb_strtolower(trim($email))), 0, 20);
    }

    /**
     * Accoda l'avviso a chi non ha confermato: una volta sola per persona e
     * indirizzo, così si può ripetere per chi è arrivato dopo. Il promemoria
     * parte una volta sola. Il limite orario è quello della coda.
     *
     * @return int|null email accodate, null se non c'è nessuno a cui scrivere
     */
    public function accoda(VersioneTesto $versione, bool $promemoria = false, bool $ricorda = false): ?int
    {
        return DB::transaction(function () use ($versione, $promemoria, $ricorda): ?int {
            $versione = VersioneTesto::allTenants()->lockForUpdate()->findOrFail($versione->id);
            $campo = $promemoria ? 'promemoria_inviato_at' : 'avviso_inviato_at';
            if (($promemoria && $versione->promemoria_inviato_at !== null) || ! $versione->chiedi_presa_visione || ! $versione->corrente()) {
                return null;
            }
            $associazione = Associazione::query()->findOrFail($versione->associazione_id);
            if (! $this->email->isConfigured($associazione)) {
                return null;
            }
            // Gli avvisi di una versione stanno tutti nello stesso lotto: dice chi l'ha già ricevuto
            $lotto = $promemoria ? (string) Str::uuid() : $versione->id;
            $avvisati = EmailQueue::allTenants()->where('associazione_id', $associazione->id)->where('batch_id', $lotto)->where('status', '!=', EmailQueue::STATUS_CANCELLED)
                ->get(['socio_id', 'to_email'])->mapWithKeys(fn (EmailQueue $e): array => [$e->socio_id.self::impronta($e->to_email) => true]);
            // Dopo un'importazione la coda delle email non c'è più: chi era già socio al primo avviso l'ha ricevuto allora
            $soloNuovi = ! $promemoria && $versione->avviso_inviato_at !== null
                && EmailQueue::allTenants()->where('batch_id', $lotto)->where('created_at', '<=', $versione->avviso_inviato_at)->doesntExist();
            $accodate = 0;
            foreach ($this->mancanti($versione)->when($soloNuovi, fn (Builder $q) => $q->where('soci.created_at', '>', $versione->avviso_inviato_at))->get() as $socio) {
                $a = $this->recapitoAttivo($socio);
                if ($a === null || $avvisati->has($socio->id.self::impronta($a['email']))) {
                    continue;
                }
                $corpo = view('email.presa-visione', ['versione' => $versione, 'socio' => $socio, 'nome' => $a['nome'], 'minorenne' => $socio->isMinorenne(), 'promemoria' => $promemoria, 'link' => $this->link($versione, $socio, $a['email'])])->render();
                $this->email->queueEmail(
                    $associazione->id, $a['email'], $a['nome'],
                    ($promemoria ? 'Promemoria: ' : '').$versione->titolo.' — '.$associazione->nome,
                    $this->layout->wrap($corpo, $associazione, $socio),
                    $socio->id, $lotto, self::TEMPLATE, 8,
                );
                $accodate++;
            }
            // Nessuno aveva un indirizzo: il primo avviso è ancora da mandare
            if ($accodate === 0 && ! $promemoria) {
                return null;
            }
            if ($versione->getAttribute($campo) === null) {
                $versione->update([$campo => now()] + ($promemoria ? [] : ['promemoria' => $ricorda]));
            }

            return $accodate;
        });
    }

    /** Promemoria dopo 30 giorni, solo se scelto all'invio e se la versione è ancora l'ultima. */
    public function promemoria(): int
    {
        return (int) VersioneTesto::allTenants()->correnti()->where('promemoria', true)->whereNull('promemoria_inviato_at')
            ->where('avviso_inviato_at', '<=', now()->subDays(self::GIORNI_PROMEMORIA))
            ->whereIn('associazione_id', Associazione::query()->where('attiva', true)->select('id'))
            ->get()->sum(fn (VersioneTesto $v): int => (int) $this->accoda($v, promemoria: true));
    }

    /**
     * Consensi facoltativi a cui il socio aveva risposto con un testo diverso
     * da quello di oggi.
     *
     * @return array<string, array{chiave: string, testo: string, obbligatorio: bool, link_url: ?string}>
     */
    public function consensiCambiati(Socio $socio): array
    {
        $associazione = $socio->associazione;
        if ($associazione === null || ! $associazione->impostazioni(TestiSettings::class)->richiedi_consensi) {
            return [];
        }
        $dati = Consenso::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)->where('socio_id', $socio->id)->orderBy('created_at')->orderBy('id')->pluck('testo', 'chiave');
        $cambiati = [];
        foreach ($associazione->impostazioni(ModuliSettings::class)->elencoConsensi() as $consenso) {
            if (! $consenso['obbligatorio'] && $dati->has($consenso['chiave']) && $dati[$consenso['chiave']] !== $consenso['testo']) {
                $cambiati[$consenso['chiave']] = $consenso;
            }
        }

        return $cambiati;
    }

    /** Aggiunge la nuova risposta al registro dei consensi; la vecchia resta. */
    public function rispondiConsenso(Socio $socio, string $chiave, bool $accettato, string $origine, ?string $ip): bool
    {
        return DB::transaction(function () use ($socio, $chiave, $accettato, $origine, $ip): bool {
            Socio::allTenants()->withoutGlobalScope('sede')->lockForUpdate()->findOrFail($socio->id);
            $consenso = $this->consensiCambiati($socio)[$chiave] ?? null;
            if ($consenso === null) {
                return false;
            }
            Consenso::query()->withoutGlobalScopes()->create([
                'associazione_id' => $socio->associazione_id, 'socio_id' => $socio->id, 'chiave' => $chiave,
                'testo' => $consenso['testo'], 'accettato' => $accettato, 'origine' => $origine, 'ip' => $ip,
            ]);

            return true;
        });
    }
}
