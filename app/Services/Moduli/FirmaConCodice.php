<?php

namespace App\Services\Moduli;

use App\Models\FirmaDocumento;
use App\Models\RichiestaFirma;
use App\Models\Socio;
use App\Models\VerbaleFirmatario;
use App\Notifications\Moduli\CodiceFirmaNotification;
use App\Notifications\Moduli\DocumentoDaFirmareNotification;
use App\Notifications\Moduli\DocumentoFirmatoNotification;
use App\Services\Comunicazione\InvioSms;
use App\Settings\SmsSettings;
use App\Support\OraItaliana;
use App\Support\Telefono;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Firma elettronica semplice con codice monouso. Il codice vale 10 minuti e 5
 * tentativi; se ne mandano al massimo 5 al giorno.
 */
class FirmaConCodice
{
    private const MINUTI = 10;

    private const TENTATIVI = 5;

    private const CODICI_AL_GIORNO = 5;

    public function __construct(private readonly InvioSms $sms) {}

    /**
     * Crea le firme mancanti e manda il link a chi ha un'email.
     *
     * @param  Collection<int, Socio>  $soci
     * @return int quanti hanno ricevuto il link
     */
    public function invita(RichiestaFirma $richiesta, Collection $soci): int
    {
        $nuove = DB::transaction(fn () => $soci->filter(fn (Socio $s) => filled($s->email))
            ->map(fn (Socio $s) => $richiesta->firme()->firstOrCreate(['socio_id' => $s->id], ['associazione_id' => $richiesta->associazione_id]))
            ->filter(fn (FirmaDocumento $f) => $f->wasRecentlyCreated)->values());
        foreach ($nuove as $firma) {
            $firma->socio?->notify(new DocumentoDaFirmareNotification($firma));
        }

        return $nuove->count();
    }

    /** Numero a cui mandare gli SMS, null se manca o il servizio è spento. */
    public function telefono(FirmaDocumento $firma): ?string
    {
        $numero = Telefono::normalizza($firma->socio?->telefono);
        // Solo cellulari italiani
        if ($numero === null || ! preg_match('/^3\d{8,9}$/', $numero) || ! $firma->associazione?->impostazioni(SmsSettings::class)->configurata()) {
            return null;
        }

        return '+39'.$numero;
    }

    /**
     * @throws ValidationException
     */
    public function mandaCodice(FirmaDocumento $firma, string $canale): void
    {
        $numero = $canale === 'sms' ? $this->telefono($firma) : null;
        $email = $firma->socio?->email;
        if ($canale === 'sms' ? $numero === null : blank($email)) {
            throw ValidationException::withMessages(['canale' => 'Questo canale non è disponibile.']);
        }

        $codice = DB::transaction(function () use ($firma, $canale): string {
            $bloccata = FirmaDocumento::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($firma->id);
            $bloccata->fill(['canale' => $canale]);

            return $this->nuovoCodice($bloccata);
        });

        if ($numero !== null && $firma->associazione !== null) {
            $this->sms->invia($firma->associazione, $numero, "Codice $codice per firmare «{$firma->richiesta?->titolo}». Vale ".self::MINUTI.' minuti.');
        } else {
            // Non al socio come destinatario: il codice finirebbe anche nelle notifiche push
            Notification::route('mail', (string) $email)->notify(new CodiceFirmaNotification($firma, $codice));
        }
    }

    /**
     * Salva l'hash di un codice nuovo e lo restituisce in chiaro. La riga
     * dev'essere già bloccata nella transazione.
     *
     * @throws ValidationException
     */
    public function nuovoCodice(FirmaDocumento|VerbaleFirmatario $bloccata): string
    {
        $oggi = $bloccata->codici_il?->isSameDay(OraItaliana::oggi()) ? $bloccata->codici_oggi : 0;
        if ($oggi >= self::CODICI_AL_GIORNO) {
            throw ValidationException::withMessages(['canale' => 'Hai già chiesto '.self::CODICI_AL_GIORNO.' codici oggi. Riprova domani.']);
        }
        $codice = sprintf('%06d', random_int(0, 999999));
        $bloccata->update([
            'codice' => Hash::make($codice),
            'codice_scade_il' => now()->addMinutes(self::MINUTI),
            'tentativi' => 0,
            'codici_oggi' => $oggi + 1,
            'codici_il' => OraItaliana::giorno(),
        ]);

        return $codice;
    }

    /** Null se il codice è giusto; un codice sbagliato conta come tentativo. Riga già bloccata. */
    public function erroreCodice(FirmaDocumento|VerbaleFirmatario $bloccata, string $codice): ?string
    {
        if ($bloccata->codice === null || $bloccata->codice_scade_il?->isPast() || $bloccata->tentativi >= self::TENTATIVI) {
            return 'Codice scaduto: chiedine un altro.';
        }
        if (! Hash::check($codice, $bloccata->codice)) {
            $bloccata->increment('tentativi');

            return 'Codice sbagliato.';
        }

        return null;
    }

    /**
     * @param  array{codice: string, firmatario: string, in_qualita_di: string}  $dati
     *
     * @throws ValidationException
     */
    public function firma(FirmaDocumento $firma, array $dati, Request $request): void
    {
        if ($firma->richiesta?->contenuto() === null) {
            throw ValidationException::withMessages(['codice' => 'Il documento non è più quello inviato: avvisa l\'associazione.']);
        }

        // L'errore si lancia fuori dalla transazione, o il tentativo non resterebbe contato
        $errore = DB::transaction(function () use ($firma, $dati, $request): ?string {
            $bloccata = FirmaDocumento::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($firma->id);
            // Già letta senza filtro: chi firma può essere collegato a un'altra associazione
            $bloccata->setRelation('richiesta', $firma->richiesta);
            if (! $bloccata->aperta()) {
                return 'Il documento non è più da firmare.';
            }
            $errore = $this->erroreCodice($bloccata, $dati['codice']);
            if ($errore !== null) {
                return $errore;
            }
            $bloccata->update([
                'codice' => null,
                'firmatario' => $dati['firmatario'],
                'in_qualita_di' => $dati['in_qualita_di'],
                'firmato_il' => now(),
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);
            // Non refresh(): rileggerebbe le relazioni con il filtro
            $firma->setRawAttributes($bloccata->getAttributes(), true);

            return null;
        });
        if ($errore !== null) {
            throw ValidationException::withMessages(['codice' => $errore]);
        }

        $firma->socio?->notify(new DocumentoFirmatoNotification($firma));
    }
}
