<?php

namespace App\Services\Privacy;

use App\Models\Abilitazione;
use App\Models\Accesso;
use App\Models\Appuntamento;
use App\Models\CalendarioFeedToken;
use App\Models\CandidatoSeduta;
use App\Models\CandidaturaVolontario;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Consenso;
use App\Models\DiscussioneIscrizione;
use App\Models\DiscussioneProfilo;
use App\Models\DocumentoSocio;
use App\Models\EmailLog;
use App\Models\EmailQueue;
use App\Models\FirmaDocumento;
use App\Models\FirmaModulo;
use App\Models\IscrizionePush;
use App\Models\Istruttore;
use App\Models\LinkAccesso;
use App\Models\MovimentoIngresso;
use App\Models\NotaSocio;
use App\Models\OpportunitaCrm;
use App\Models\PassaggioAuto;
use App\Models\PasskeySocio;
use App\Models\PostoAuto;
use App\Models\Prenotazione;
use App\Models\PresaVisione;
use App\Models\PromemoriaInviato;
use App\Models\Quota;
use App\Models\RichiestaConsultazione;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaModificaDati;
use App\Models\RichiestaPrestito;
use App\Models\RichiestaRecesso;
use App\Models\RichiestaSegreteria;
use App\Models\RimborsoSpese;
use App\Models\RispostaModulo;
use App\Models\RubricaContatto;
use App\Models\RubricaScheda;
use App\Models\SchedaMinore;
use App\Models\Socio;
use App\Models\SocioTag;
use App\Models\StoricoAttivitaSocio;
use App\Models\TurnoContributo;
use App\Models\Tutela;
use App\Models\Utente;
use App\Models\ValoreCampoPersonalizzato;
use App\Models\VerbaleFirmatario;
use App\Models\ViaggioMezzo;
use App\Services\PresenzeSede\AnonimizzaPresenzeService;
use App\Services\VolontariTurni\RelazioneTurno;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Riduce la scheda di un socio cessato a ciò che serve al libro soci: nome,
 * codice fiscale, data di nascita, date e numero. Cariche, assemblee, quote,
 * ricevute, movimenti e registro dei volontari non si toccano.
 */
class AnonimizzaSocio
{
    /** Righe legate al socio, senza file. */
    private const DA_CANCELLARE = [
        NotaSocio::class, ValoreCampoPersonalizzato::class, StoricoAttivitaSocio::class, SocioTag::class, EmailLog::class, EmailQueue::class,
        RubricaScheda::class, DiscussioneProfilo::class, DiscussioneIscrizione::class, IscrizionePush::class, SchedaMinore::class, MovimentoIngresso::class,
        PromemoriaInviato::class, RichiestaModificaDati::class, FirmaModulo::class, Tutela::class, CandidaturaVolontario::class, RichiestaConsultazione::class,
        RichiestaPrestito::class,
        Appuntamento::class,
        PassaggioAuto::class,
        PostoAuto::class,
        PasskeySocio::class,
    ];

    /** Righe con file da togliere dal disco: si eliminano una alla volta. */
    private const CON_FILE = [DocumentoSocio::class, RispostaModulo::class, Abilitazione::class, RichiestaSegreteria::class];

    /** Righe che restano, con i campi da vuotare. */
    private const DA_SVUOTARE = [
        OpportunitaCrm::class => ['email', 'telefono', 'descrizione'],
        Istruttore::class => ['email', 'telefono', 'note'],
        FirmaDocumento::class => ['ip', 'user_agent'],
        VerbaleFirmatario::class => ['ip', 'user_agent', 'codice'],
        Consenso::class => ['ip'],
        PresaVisione::class => ['confermata_da', 'account_id'],
        RichiestaRecesso::class => ['richiedente', 'motivo', 'account_id'],
        // Il foglio di viaggio resta, senza chi guidava
        ViaggioMezzo::class => ['socio_id'],
        // Com'è andato il turno resta all'associazione, senza chi l'ha scritto
        TurnoContributo::class => ['socio_id'],
    ];

    private const CAMPI_VUOTI = [
        'sesso', 'luogo_nascita', 'provincia_nascita', 'codice_catastale_nascita', 'email', 'telefono', 'telefono_normalizzato', 'indirizzo', 'citta', 'provincia', 'cap',
        'note', 'nucleo_id', 'tutore_nome', 'tutore_telefono', 'tutore_email', 'tutore_codice_fiscale', 'disponibilita', 'codice_referral', 'email_opt_out_token', 'lingua',
        'password_hash', 'password_reset_token', 'password_reset_expires', 'rinnovo_token', 'rinnovo_token_expires', 'email_errore', 'email_errore_il', 'oidc_issuer', 'oidc_sub', 'oidc_email', 'aspetto', 'contattato_il', 'contattato_da',
    ];

    public function __construct(private readonly AnonimizzaPresenzeService $presenze) {}

    public function riduci(Socio $socio): void
    {
        // Il registro delle modifiche non deve conservare i valori tolti
        activity()->withoutLogging(function () use ($socio): void {
            DB::transaction(function () use ($socio): void {
                $this->pulisciRegistro($socio);
                CandidatoSeduta::svuota(RichiestaIscrizione::query()->withoutGlobalScopes()->where('socio_id', $socio->id));
                // La domanda approvata ripete i dati della scheda
                RichiestaIscrizione::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->toBase()->update(['dati_form' => '[]', 'motivo_rifiuto' => null, 'ricorso_motivi' => null]);
                foreach (self::DA_CANCELLARE as $modello) {
                    $modello::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->toBase()->delete();
                }
                Utente::query()->where('socio_id', $socio->id)->toBase()->update(Utente::SENZA_SOCIO);
                RimborsoSpese::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->get()->each->togliConto();
                // La quota annullata resta, il perché può parlare della persona
                Quota::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->whereNotNull('motivo_annullamento')->toBase()->update(['motivo_annullamento' => null]);
                Prenotazione::togliPartecipanti(Prenotazione::query()->withoutGlobalScopes()->delBeneficiario($socio->associazione_id, $socio->id));
                RubricaContatto::query()->withoutGlobalScopes()->where(fn ($q) => $q->where('mittente_socio_id', $socio->id)->orWhere('destinatario_socio_id', $socio->id))->toBase()->delete();
                CalendarioFeedToken::query()->withoutGlobalScopes()->where('proprietario_type', $socio->getMorphClass())->where('proprietario_id', $socio->id)->toBase()->delete();
                LinkAccesso::query()->withoutGlobalScopes()->where('guard', 'socio')->where('persona_id', $socio->id)->toBase()->delete();
                Accesso::cancellaDi($socio);
                $this->presenze->anonimizzaSocio($socio);
                // Restano le righe che servono altrove (trattative, compensi, firme, consensi), senza i recapiti
                foreach (self::DA_SVUOTARE as $modello => $campi) {
                    $modello::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->toBase()->update(array_fill_keys($campi, null));
                }

                // I file caricati dopo un turno restano al turno, senza più dire di chi sono
                RelazioneTurno::fileDi($socio)->each(fn (Media $f) => $f->forgetCustomProperty('socio_id')->save());

                // La scelta sulle email resta la sua: senza indirizzo non parte niente, e vale di nuovo se rientra
                $socio->forceFill(array_fill_keys(self::CAMPI_VUOTI, null) + [
                    'privacy_consenso' => false, 'volontario_attivo' => false, 'email_errori' => 0, 'dati_ridotti_il' => now(),
                ])->saveQuietly();

                // Per ultimi i file, che un annullamento non riporterebbe indietro
                foreach (self::CON_FILE as $modello) {
                    $modello::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->get()->each->forceDelete();
                }
                $socio->clearMediaCollection(Socio::COLLEZIONE_FOTO);
            });
        });
    }

    /** Cancella tutta la scheda di chi non è mai diventato socio, anche dal registro delle modifiche. */
    public function elimina(Socio $socio): void
    {
        activity()->withoutLogging(function () use ($socio): void {
            DB::transaction(function () use ($socio): void {
                $this->pulisciRegistro($socio);
                $socio->forceDelete();
            });
        });
    }

    /** Toglie dal registro delle modifiche i valori della scheda e delle righe che si cancellano. */
    private function pulisciRegistro(Socio $socio): void
    {
        foreach ($this->righeNelRegistro($socio) as $tipo => $ids) {
            $this->pulisciRighe($tipo, $ids);
        }
    }

    /**
     * La scheda e le righe collegate che scrivono nel registro delle modifiche.
     *
     * @return array<string, list<string>> tipo di riga => id
     */
    public function righeNelRegistro(Socio $socio): array
    {
        $righe = [$socio->getMorphClass() => [$socio->id]];
        foreach ([...self::DA_CANCELLARE, ...self::CON_FILE, ...array_keys(self::DA_SVUOTARE)] as $modello) {
            if (in_array(HasDefaultActivityLog::class, class_uses_recursive($modello), true)) {
                $righe[(new $modello)->getMorphClass()] = array_values($modello::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->toBase()->pluck('id')->all());
            }
        }

        return $righe;
    }

    /**
     * @param  list<string>  $ids
     * @param  string|null  $associazioneId  da lasciare nelle righe di elementi eliminati, che non dicono più di chi sono
     */
    public function pulisciRighe(string $tipo, array $ids, ?string $associazioneId = null): void
    {
        $valori = $associazioneId === null ? null : json_encode(['old' => ['associazione_id' => $associazioneId]]);
        foreach (array_chunk($ids, 500) as $blocco) {
            DB::table('activity_log')->where('subject_type', $tipo)->whereIn('subject_id', $blocco)->update(['attribute_changes' => $valori, 'properties' => null]);
        }
    }
}
