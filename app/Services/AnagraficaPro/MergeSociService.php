<?php

namespace App\Services\AnagraficaPro;

use App\Models\Account;
use App\Models\Carnet;
use App\Models\CarnetIngresso;
use App\Models\DocumentoSocio;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\PagamentoDaVerificare;
use App\Models\PresenzaSede;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Services\Economia\EstrattoContoService;
use App\Services\Soci\SocioActivityLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Merge assistito dei soci duplicati (f.24 PIANO-VITA-SOCIALE):
 * sposta sul socio principale tessere, quote, prenotazioni (via account
 * collegato e partecipazioni eventi), documenti, storico, presenze in sede,
 * carnet di ingressi (con il loro registro), iscrizioni ai corsi e pagamenti da verificare
 * (con le righe di credito dell'estratto conto) del duplicato, completa i
 * campi anagrafici mancanti e soft-elimina il duplicato.
 */
class MergeSociService
{
    /** Campi anagrafici copiati dal duplicato se vuoti sul principale. */
    private const CAMPI_COMPLETABILI = [
        'email', 'telefono', 'codice_fiscale', 'data_nascita',
        'indirizzo', 'citta', 'provincia', 'cap',
    ];

    /**
     * Campi con unique per tenant su soci: vanno prima liberati sul
     * duplicato (anche da soft-deleted la riga resta nel vincolo unique).
     */
    private const CAMPI_UNIQUE = ['email', 'codice_fiscale'];

    public function __construct(
        private readonly SocioActivityLogger $activityLogger,
        private readonly EstrattoContoService $estrattoConto,
    ) {}

    /**
     * @return array{tessere: int, quote: int, documenti: int, storico: int, partecipazioni: int, presenze: int, carnet: int, pagamenti: int, account_spostato: bool, avvisi: list<string>}
     */
    public function merge(Socio $principale, Socio $duplicato, ?Utente $autore = null): array
    {
        if ($principale->id === $duplicato->id) {
            throw new InvalidArgumentException('Il socio principale e il duplicato coincidono.');
        }

        if ($principale->associazione_id !== $duplicato->associazione_id) {
            throw new InvalidArgumentException('I soci appartengono ad associazioni diverse.');
        }

        return DB::transaction(function () use ($principale, $duplicato): array {
            $associazioneId = $principale->associazione_id;
            $avvisi = [];

            // Tessere: unique (socio_id, anno_non_annullata), issue #21. Una
            // tessera non annullata del duplicato per un anno in cui il
            // principale ne ha già una si sposta come annullata (fuori dal
            // vincolo) con un avviso: lasciarla sul duplicato la esporrebbe
            // alla cancellazione definitiva quando il cestino viene svuotato
            $anniPrincipale = Tessera::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $principale->id)
                ->where('stato', '<>', Tessera::STATO_ANNULLATA)
                ->pluck('anno_validita');

            $tessere = Tessera::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->where(fn ($q) => $q
                    ->where('stato', Tessera::STATO_ANNULLATA)
                    ->orWhereNotIn('anno_validita', $anniPrincipale))
                ->update(['socio_id' => $principale->id]);

            $conflittiTessere = Tessera::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update([
                    'socio_id' => $principale->id,
                    'stato' => Tessera::STATO_ANNULLATA,
                    'anno_non_annullata' => null,
                ]);
            $tessere += $conflittiTessere;

            if ($conflittiTessere > 0) {
                $avvisi[] = "{$conflittiTessere} tessere spostate come annullate (il principale aveva già una tessera valida per lo stesso anno).";
            }

            $idQuote = Quota::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->pluck('id');

            $quote = Quota::allTenants()
                ->whereIn('id', $idQuote)
                ->update(['socio_id' => $principale->id]);

            // L'update in blocco salta QuotaObserver: l'estratto conto delle
            // quote spostate si riallinea qui (storno sul duplicato, addebito
            // e pagamento sul principale)
            Quota::allTenants()->whereIn('id', $idQuote)->get()
                ->each(fn (Quota $quota) => $this->estrattoConto->sincronizzaQuota($quota));

            // Pagamenti da verificare (#62) del duplicato o delle sue quote
            // (già spostate): passano al principale, e il credito tenuto
            // sull'estratto conto si riallinea (storno sul duplicato, credito
            // sul principale). Un pagamento lasciato al duplicato perderebbe
            // il socio_id alla cancellazione definitiva (nullOnDelete)
            $idPagamenti = PagamentoDaVerificare::query()->withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where(fn ($q) => $q
                    ->where('socio_id', $duplicato->id)
                    ->orWhereIn('quota_id', $idQuote))
                ->pluck('id');

            $pagamenti = PagamentoDaVerificare::query()->withoutGlobalScopes()
                ->whereIn('id', $idPagamenti)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            PagamentoDaVerificare::query()->withoutGlobalScopes()->whereIn('id', $idPagamenti)->get()
                ->each(fn (PagamentoDaVerificare $pagamento) => $this->estrattoConto->sincronizzaCredito($pagamento));

            // Presenze in sede (#49): vanno spostate prima del delete, perché
            // l'hook deleted di Socio anonimizza quelle rimaste al duplicato
            $presenze = PresenzaSede::withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Carnet di ingressi (#102): restano validi per il principale, che
            // altrimenti al check-in non troverebbe gli ingressi pagati sul
            // duplicato. Il registro degli ingressi li segue, salvo gli
            // ingressi per un evento in cui il principale ne ha già uno
            // (unique evento + socio): restano al duplicato con un avviso,
            // mentre il contatore del carnet li tiene comunque scalati
            $carnet = Carnet::withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            $eventiConIngresso = CarnetIngresso::withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $principale->id)
                ->whereNotNull('evento_id')
                ->pluck('evento_id');

            CarnetIngresso::withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->where(fn ($q) => $q->whereNull('evento_id')->orWhereNotIn('evento_id', $eventiConIngresso))
                ->update(['socio_id' => $principale->id]);

            $conflittiIngressi = CarnetIngresso::withoutGlobalScopes()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->count();

            if ($conflittiIngressi > 0) {
                $avvisi[] = "{$conflittiIngressi} ingressi da carnet non spostati nel registro (il principale aveva già un ingresso per lo stesso evento).";
            }

            // Documenti del fascicolo (inclusi quelli nel cestino soft delete)
            $documenti = DocumentoSocio::allTenants()
                ->withTrashed()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Tesseramenti sportivi (#100)
            $tesseramentiSportivi = TesseramentoSportivo::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Iscrizioni ai corsi (#111): seguono il socio come le loro quote
            $corsi = IscrizioneCorso::allTenants()
                ->withoutGlobalScope('sede')
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            $storico = StoricoAttivitaSocio::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Partecipazioni eventi: unique (evento_id, socio_id) — si spostano
            // solo quelle senza conflitto col principale
            $eventiPrincipale = EventoPartecipante::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $principale->id)
                ->pluck('evento_id');

            $partecipazioni = EventoPartecipante::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->whereNotIn('evento_id', $eventiPrincipale)
                ->update(['socio_id' => $principale->id]);

            $conflittiPartecipazioni = EventoPartecipante::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->count();

            if ($conflittiPartecipazioni > 0) {
                $avvisi[] = "{$conflittiPartecipazioni} partecipazioni a eventi non spostate (il principale risultava già partecipante).";
            }

            // Prenotazioni: viaggiano con l'account pubblico collegato al socio
            // (accounts.socio_id unique) — si re-collega l'account del duplicato
            // se il principale non ne ha già uno.
            $accountSpostato = $this->spostaAccount($associazioneId, $principale, $duplicato, $avvisi);

            // Ricevute delle prenotazioni intestate al duplicato: passano al
            // principale, l'area soci le serve solo al socio intestatario
            Ricevuta::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('socio_id', $duplicato->id)
                ->update(['socio_id' => $principale->id]);

            // Completa i campi anagrafici vuoti del principale con quelli del duplicato
            $this->completaCampiMancanti($principale, $duplicato);

            // Traccia l'unione nello storico del principale
            $this->activityLogger->log(
                $principale,
                'Unione duplicati',
                "Unito il duplicato {$duplicato->nome_completo} (n. {$duplicato->numero_socio}) in questo socio.",
                [
                    'duplicato_id' => $duplicato->id,
                    'duplicato_numero_socio' => $duplicato->numero_socio,
                    'tessere' => $tessere,
                    'quote' => $quote,
                    'documenti' => $documenti,
                    'storico' => $storico,
                    'partecipazioni' => $partecipazioni,
                    'presenze' => $presenze,
                    'carnet' => $carnet,
                    'pagamenti' => $pagamenti,
                    'tesseramenti_sportivi' => $tesseramentiSportivi,
                    'corsi' => $corsi,
                ]
            );

            // Soft delete del duplicato (recuperabile dal cestino soci)
            $duplicato->delete();

            return [
                'tessere' => $tessere,
                'quote' => $quote,
                'documenti' => $documenti,
                'storico' => $storico,
                'partecipazioni' => $partecipazioni,
                'presenze' => $presenze,
                'carnet' => $carnet,
                'pagamenti' => $pagamenti,
                'account_spostato' => $accountSpostato,
                'avvisi' => $avvisi,
            ];
        });
    }

    /**
     * @param  list<string>  $avvisi
     */
    private function spostaAccount(string $associazioneId, Socio $principale, Socio $duplicato, array &$avvisi): bool
    {
        $accountDuplicato = Account::allTenants()
            ->where('associazione_id', $associazioneId)
            ->where('socio_id', $duplicato->id)
            ->first();

        if ($accountDuplicato === null) {
            return false;
        }

        $principaleHaAccount = Account::allTenants()
            ->where('associazione_id', $associazioneId)
            ->where('socio_id', $principale->id)
            ->exists();

        if ($principaleHaAccount) {
            // Entrambi collegati: il duplicato viene scollegato (le sue
            // prenotazioni restano sull'account, ora non più legato a un socio)
            $accountDuplicato->update(['socio_id' => null]);
            $avvisi[] = "L'account pubblico del duplicato ({$accountDuplicato->email}) è stato scollegato: il principale ha già un account.";

            return false;
        }

        $accountDuplicato->update(['socio_id' => $principale->id]);

        return true;
    }

    private function completaCampiMancanti(Socio $principale, Socio $duplicato): void
    {
        $modificato = false;
        $duplicatoModificato = false;

        foreach (self::CAMPI_COMPLETABILI as $campo) {
            if (blank($principale->{$campo}) && filled($duplicato->{$campo})) {
                $principale->{$campo} = $duplicato->{$campo};
                $modificato = true;

                // Il valore unique va liberato sul duplicato prima del save
                // del principale: il vincolo unique vale anche per le righe
                // soft-deleted. La colonna email è NOT NULL a schema, quindi
                // si usa un placeholder univoco (basato sull'id del duplicato);
                // il CF nullable viene normalizzato a NULL.
                if (in_array($campo, self::CAMPI_UNIQUE, true)) {
                    $duplicato->{$campo} = $campo === 'email'
                        ? 'merged-'.$duplicato->id.'@example.invalid'
                        : null;
                    $duplicatoModificato = true;
                }
            }
        }

        if ($duplicatoModificato) {
            $duplicato->saveQuietly();
        }

        if ($modificato) {
            $principale->save();
        }
    }
}
