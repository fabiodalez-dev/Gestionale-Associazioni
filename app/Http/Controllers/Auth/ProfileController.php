<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSuperAdmin2fa;
use App\Models\Associazione;
use App\Models\PreferenzaRiepilogo;
use App\Models\Utente;
use App\Services\Accesso\AccessoGoogle;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Pagina profilo: cambio password e gestione 2FA (TOTP).
     */
    public function show(Request $request, AccessoGoogle $google): View
    {
        /** @var Utente $utente */
        $utente = $request->user();

        $twoFactorPending = $utente->two_factor_secret !== null && $utente->two_factor_confirmed_at === null;
        $twoFactorEnabled = $utente->two_factor_secret !== null && $utente->two_factor_confirmed_at !== null;

        // Vista globale del super admin: prima si sceglie un'associazione
        $associazioneId = PreferenzaRiepilogo::currentAssociazioneId();

        return view('profile.show', [
            'riepilogoAssociazione' => $associazioneId === null ? null : Associazione::query()->find($associazioneId),
            'riepilogoGiorno' => $associazioneId === null ? null : PreferenzaRiepilogo::query()->where('utente_id', $utente->id)->value('giorno'),
            'utente' => $utente,
            'twoFactorPending' => $twoFactorPending,
            'twoFactorEnabled' => $twoFactorEnabled,
            'twoFactorQrCodeSvg' => $twoFactorPending ? $utente->twoFactorQrCodeSvg() : null,
            'twoFactorSetupKey' => $twoFactorPending ? decrypt($utente->two_factor_secret) : null,
            'recoveryCodes' => $twoFactorEnabled ? $utente->recoveryCodes() : [],
            'googleAttivo' => $google->attivo(),
            'twoFactorObbligatoria' => EnsureSuperAdmin2fa::richiesta($utente),
        ]);
    }
}
