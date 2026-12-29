<?php

namespace App\Services\FrontendPubblico;

use App\Models\Associazione;
use App\Settings\ModuliSettings;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

/**
 * Lingua del sito pubblico: italiano, più quelle scelte dall'associazione.
 * Si cambia con `?lang=xx` e resta per la sessione. I testi scritti
 * dall'associazione restano come sono.
 */
class LinguaSito
{
    public const LINGUE = ['en' => 'English', 'de' => 'Deutsch', 'fr' => 'Français', 'es' => 'Español'];

    /**
     * Lingue offerte, italiano compreso. Vuoto se c'è solo l'italiano.
     *
     * @return array<string, string>
     */
    public static function offerte(Associazione $associazione): array
    {
        $scelte = $associazione->impostazioni(ModuliSettings::class)->lingue ?? [];
        $lingue = array_intersect_key(self::LINGUE, array_flip($scelte));

        return $lingue === [] ? [] : ['it' => 'Italiano'] + $lingue;
    }

    /** Lingua delle email a una persona: la sua, finché l'associazione la offre; altrimenti l'italiano. */
    public static function perEmail(?Associazione $associazione, ?string $lingua): string
    {
        return $associazione !== null && $lingua !== null && isset(self::offerte($associazione)[$lingua]) ? $lingua : 'it';
    }

    /** Lingua in cui si sta compilando un modulo del sito; null se c'è solo l'italiano. */
    public static function delModulo(Associazione $associazione): ?string
    {
        return isset(self::offerte($associazione)[app()->getLocale()]) ? app()->getLocale() : null;
    }

    public function applica(Request $request, Associazione $associazione): void
    {
        $offerte = self::offerte($associazione);
        $chiesta = $request->query('lang');
        if (is_string($chiesta) && isset($offerte[$chiesta]) && $request->hasSession()) {
            $request->session()->put('lingua_sito', $chiesta);
        }
        $lingua = $request->hasSession() ? $request->session()->get('lingua_sito') : null;
        $lingua = is_string($lingua) && isset($offerte[$lingua]) ? $lingua : 'it';
        app()->setLocale($lingua);

        if ($lingua !== 'it' && $request->hasSession()) {
            $this->traduciMessaggi($request);
        }
    }

    /**
     * I messaggi dei servizi nascono in italiano: si traducono quando si mostrano.
     */
    private function traduciMessaggi(Request $request): void
    {
        $sessione = $request->session();
        foreach (['success', 'error', 'warning', 'info', 'status', 'checkout_error'] as $chiave) {
            if (is_string($sessione->get($chiave))) {
                $sessione->put($chiave, self::traduci($sessione->get($chiave)));
            }
        }

        $errori = $sessione->get('errors');
        if ($errori instanceof ViewErrorBag) {
            foreach ($errori->getBags() as $nome => $messaggi) {
                $errori->put($nome, new MessageBag(array_map(fn (array $m) => array_map(self::traduci(...), $m), $messaggi->getMessages())));
            }
        }
    }

    private static function traduci(string $testo): string
    {
        $tradotto = __($testo);

        return is_string($tradotto) ? $tradotto : $testo;
    }
}
