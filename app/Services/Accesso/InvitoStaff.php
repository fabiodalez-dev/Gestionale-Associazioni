<?php

namespace App\Services\Accesso;

use App\Mail\Struttura\InvitoAmministratoreMail;
use App\Models\Utente;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/** Invito a entrare nel gestionale: link firmato via email, monouso, valido 7 giorni. */
class InvitoStaff
{
    /** Un problema di invio non annulla ciò che si stava facendo: restituisce false. */
    public function invia(Utente $utente): bool
    {
        try {
            // Nonce monouso: in tabella resta solo l'hash dell'ULTIMO invito,
            // quindi un reinvio invalida i link precedenti
            $nonce = Str::random(40);
            $scadenza = now()->addDays(7);

            $utente->forceFill([
                'invito_token' => hash('sha256', $nonce),
                'invito_scade_at' => $scadenza,
            ])->save();

            $urlInvito = URL::temporarySignedRoute('invito.show', $scadenza, ['utente' => $utente->id, 'nonce' => $nonce]);

            Mail::to($utente->email)->queue(new InvitoAmministratoreMail($utente, $urlInvito));

            return true;
        } catch (Throwable $e) {
            Log::error('Invio invito amministratore fallito: '.$e->getMessage());

            return false;
        }
    }
}
