<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureStaff2fa;
use App\Http\Middleware\EnsureSuperAdmin2fa;
use App\Models\Associazione;
use App\Models\PreferenzaRiepilogo;
use App\Models\Utente;
use App\Services\Accesso\AccessiEsterni;
use App\Services\Accesso\AccessoEsterno;
use App\Services\Accesso\ObbligoDoppioFattore;
use App\Services\Accesso\PonteAreaSoci;
use App\Services\Accesso\SenzaPassword;
use App\Services\Accesso\SessioniStaff;
use App\Services\Privacy\DatiPersonali;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Pagina profilo: cambio password, gestione 2FA (TOTP) e dispositivi connessi.
     */
    public function show(Request $request, AccessiEsterni $accessi, SenzaPassword $senzaPassword, SessioniStaff $sessioni, ObbligoDoppioFattore $obbligo, PonteAreaSoci $ponte): View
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
            'codiciNascosti' => $twoFactorEnabled && ! $senzaPassword->vedeCodiciDiRecupero($request, $utente),
            'recoveryCodes' => $twoFactorEnabled && $senzaPassword->vedeCodiciDiRecupero($request, $utente) ? $utente->recoveryCodes() : [],
            'accessiEsterni' => $accessi->tutti(),
            'senzaPassword' => $senzaPassword->riguarda($utente),
            // Servizi senza i quali la persona non entrerebbe più
            'indispensabili' => array_map(fn (AccessoEsterno $a): string => $a->sigla(), array_filter($accessi->tutti(), fn (AccessoEsterno $a): bool => $senzaPassword->resterebbeFuori($utente, $a))),
            'primaDiCollegare' => $senzaPassword->primaDiCollegare($request, $utente),
            'daRiconfermare' => $senzaPassword->daRiconfermare($request, $utente),
            'twoFactorObbligatoria' => EnsureSuperAdmin2fa::richiesta($utente),
            // Tempo finito: la pagina serve solo ad attivare il doppio fattore
            'staffBloccato' => $request->attributes->getBoolean(EnsureStaff2fa::BLOCCATO),
            'messaggioBlocco' => EnsureStaff2fa::MESSAGGIO,
            'twoFactorChiesta' => $obbligo->riguarda($utente),
            'socioCollegato' => $ponte->socio($utente),
            'socioDaCollegare' => $ponte->daCollegare($request, $utente),
            'dispositivi' => $sessioni->elenco($request, $utente),
            'sessioneCorrente' => $sessioni->corrente($request, $utente),
        ]);
    }

    /** I dati che il gestionale tiene sulla persona come utente dello staff (artt. 15 e 20 GDPR). */
    public function dati(Request $request, DatiPersonali $dati): JsonResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return response()->json($dati->utente($utente), 200, [
            'Content-Disposition' => 'attachment; filename="i-miei-dati.json"',
            'Cache-Control' => 'no-store',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
