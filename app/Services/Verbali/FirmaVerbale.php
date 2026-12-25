<?php

namespace App\Services\Verbali;

use App\Http\Controllers\AllegatiController;
use App\Models\DocumentoVerificabile;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Notifications\Moduli\CodiceFirmaNotification;
use App\Notifications\Verbali\VerbaleDaFirmareNotification;
use App\Services\Moduli\FirmaConCodice;
use App\Services\Verifica\DocumentoVerificaService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Firma dei verbali con il codice di FirmaConCodice. Il firmatario legge dal
 * suo link e firma l'impronta di ciò che ha letto: testo e allegati. Ogni
 * operazione blocca prima il verbale, così testo e firme non si incrociano.
 */
class FirmaVerbale
{
    public function __construct(private readonly FirmaConCodice $codici, private readonly DocumentoVerificaService $verifiche) {}

    /**
     * Impronta SHA-256 di testo e allegati, null se un allegato non si apre.
     *
     * @return array{impronta: string|null, allegati: list<array{id: int, nome: string, impronta: string|null}>}
     */
    public function contenuto(Verbale $verbale): array
    {
        $allegati = [];
        foreach ($verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI)->sortBy('id') as $file) {
            $allegati[] = ['id' => (int) $file->id, 'nome' => AllegatiController::nomeAllegato($file), 'impronta' => $this->improntaFile($file)];
        }
        if (in_array(null, array_column($allegati, 'impronta'), true)) {
            return ['impronta' => null, 'allegati' => $allegati];
        }
        $testo = [];
        foreach (Verbale::TESTO as $campo) {
            $testo[$campo] = $campo === 'data_riunione' ? $verbale->data_riunione->toDateString() : $verbale->getAttribute($campo);
        }
        $testo['allegati'] = array_map(fn (array $a): array => [$a['nome'], $a['impronta']], $allegati);

        return ['impronta' => hash('sha256', json_encode($testo, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)), 'allegati' => $allegati];
    }

    /**
     * Dati per il PDF: codice di verifica e controllo che il testo sia ancora quello firmato.
     *
     * @return array{verifica: DocumentoVerificabile|null, cambiato: bool, allegati: list<string>}
     */
    public function perPdf(Verbale $verbale): array
    {
        $firmate = $verbale->firmatari->where('metodo', VerbaleFirmatario::CON_CODICE)->pluck('impronta')->unique();
        $contenuto = $firmate->isEmpty() ? null : $this->contenuto($verbale);

        return [
            'verifica' => $contenuto === null ? null : $this->verifiche->diVerbale($verbale),
            'cambiato' => $contenuto !== null && $firmate->values()->all() !== [$contenuto['impronta']],
            'allegati' => $contenuto === null
                ? array_values($verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI)->sortBy('id')->map(fn (Media $m): string => AllegatiController::nomeAllegato($m))->all())
                : array_column($contenuto['allegati'], 'nome'),
        ];
    }

    /** @throws ValidationException */
    public function invita(VerbaleFirmatario $firmatario): void
    {
        $email = $this->bloccato($firmatario, function (Verbale $verbale, VerbaleFirmatario $riga): ?string {
            $email = $this->daFirmare($riga)->indirizzo();
            if ($email === null) {
                throw ValidationException::withMessages(['verbale' => 'Questa persona non riceve email: la firma si raccoglie su carta.']);
            }
            // Doppio clic: il link è appena partito
            if ($riga->invitato_il?->gt(now()->subMinute())) {
                return null;
            }
            $riga->update(['invitato_il' => now()]);

            return $email;
        });
        if ($email !== null) {
            Notification::route('mail', $email)->notify(new VerbaleDaFirmareNotification($firmatario->refresh()));
        }
    }

    /** @throws ValidationException */
    public function mandaCodice(VerbaleFirmatario $firmatario): void
    {
        [$email, $codice] = $this->bloccato($firmatario, function (Verbale $verbale, VerbaleFirmatario $riga): array {
            $email = $this->daFirmare($riga)->indirizzo();
            if ($email === null) {
                throw ValidationException::withMessages(['codice' => 'Non abbiamo più un indirizzo email a cui mandarti il codice: avvisa l\'associazione.']);
            }

            return [$email, $this->codici->nuovoCodice($riga)];
        });
        Notification::route('mail', $email)->notify(new CodiceFirmaNotification($firmatario, $codice));
    }

    /**
     * @param  string  $letta  impronta di ciò che la pagina mostrava a chi firma
     *
     * @throws ValidationException
     */
    public function firma(VerbaleFirmatario $firmatario, string $codice, string $letta, Request $request): void
    {
        // L'errore si lancia fuori dalla transazione, o il tentativo non resterebbe contato
        $errore = $this->bloccato($firmatario, function (Verbale $verbale, VerbaleFirmatario $riga) use ($codice, $letta, $request): ?string {
            if ($riga->firmato_at !== null) {
                return null;
            }
            $impronta = $this->contenuto($verbale)['impronta'];
            if ($impronta === null || ! hash_equals($impronta, $letta)) {
                return 'Il verbale è cambiato da quando hai aperto la pagina: rileggilo, poi firma.';
            }
            if ($verbale->firmatari()->withoutGlobalScopes()->where('metodo', VerbaleFirmatario::CON_CODICE)->where('impronta', '!=', $impronta)->exists()) {
                return 'Il testo non è più quello già firmato dagli altri: avvisa l\'associazione.';
            }
            $errore = $this->codici->erroreCodice($riga, $codice);
            if ($errore !== null) {
                return $errore;
            }
            $riga->update([
                'nome' => mb_substr($riga->nominativo, 0, 255),
                'firmato_at' => now(),
                'metodo' => VerbaleFirmatario::CON_CODICE,
                'impronta' => $impronta,
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'codice' => null,
            ]);
            $this->verifiche->perVerbale($verbale, $impronta);

            return null;
        });
        if ($errore !== null) {
            throw ValidationException::withMessages(['codice' => $errore]);
        }
    }

    /** La segreteria segna una firma raccolta su carta: resta scritto che è su carta, e chi l'ha segnata. */
    public function segnaSuCarta(VerbaleFirmatario $firmatario): void
    {
        $this->bloccato($firmatario, function (Verbale $verbale, VerbaleFirmatario $riga): void {
            if ($riga->firmato_at === null) {
                $riga->update(['firmato_at' => now(), 'metodo' => VerbaleFirmatario::SU_CARTA, 'codice' => null]);
            }
        });
    }

    /** Annulla tutte le firme e il codice di verifica, così il testo si può correggere. */
    public function riapri(Verbale $verbale): void
    {
        DB::transaction(function () use ($verbale): void {
            $verbale = Verbale::query()->lockForUpdate()->findOrFail($verbale->id);
            $firme = $verbale->firmatari()->with(['socio', 'utente'])->whereNotNull('firmato_at')->get();
            if ($firme->isEmpty()) {
                return;
            }
            activity()->performedOn($verbale)->causedBy(auth()->user())->event('riaperto')
                ->withProperties(['firme_annullate' => $firme->map(fn (VerbaleFirmatario $f): array => ['firmatario' => $f->nominativo, 'firma' => $f->descrizioneFirma(), 'impronta' => $f->impronta])->all()])
                ->log('Verbale riaperto: firme annullate');
            // Senza invito cadono anche i link già mandati: il testo può cambiare
            $verbale->firmatari()->update([
                'firmato_at' => null, 'metodo' => null, 'impronta' => null, 'ip' => null, 'user_agent' => null, 'invitato_il' => null, 'codice' => null, 'codice_scade_il' => null,
            ]);
            $verbale->azzeraApprovazione();
            $verbale->save();
            $this->verifiche->annullaPerOrigine($verbale);
        });
    }

    /**
     * Verbale e riga riletti sotto blocco, senza il filtro dell'associazione:
     * chi firma arriva dal link, non da una sessione.
     *
     * @template T
     *
     * @param  Closure(Verbale, VerbaleFirmatario): T  $azione
     * @return T
     */
    private function bloccato(VerbaleFirmatario $firmatario, Closure $azione): mixed
    {
        return DB::transaction(function () use ($firmatario, $azione): mixed {
            $verbale = Verbale::allTenants()->lockForUpdate()->findOrFail($firmatario->verbale_id);
            $riga = VerbaleFirmatario::allTenants()->with(['socio' => fn ($q) => $q->withoutGlobalScopes(), 'utente' => fn ($q) => $q->withoutGlobalScopes()])
                ->where('verbale_id', $verbale->id)->lockForUpdate()->findOrFail($firmatario->id);

            return $azione($verbale, $riga);
        });
    }

    private function daFirmare(VerbaleFirmatario $riga): VerbaleFirmatario
    {
        if ($riga->firmato_at !== null) {
            throw ValidationException::withMessages(['verbale' => 'Questa persona ha già firmato.']);
        }

        return $riga;
    }

    private function improntaFile(Media $file): ?string
    {
        try {
            $stream = $file->stream();
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            fclose($stream);

            return hash_final($hash);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
