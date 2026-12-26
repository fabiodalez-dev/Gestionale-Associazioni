<?php

namespace App\Support;

use App\Models\Associazione;
use App\Services\Tessere\AnnoSociale;

/**
 * Modalità ASD/SSD accesa per associazione (issue #83), letta una volta per
 * richiesta o job: istanza scoped del container, svuotata tra un job e
 * l'altro. Serve dove si controlla la qualifica di molti soci (deleghe,
 * aventi diritto) e il modello dell'associazione non è caricato: senza,
 * ogni socio rileggerebbe associazione e impostazioni.
 *
 * Il salvataggio delle impostazioni di un'associazione dimentica il valore
 * (ImpostazioniAssociazione::save()), così accendere o spegnere la modalità
 * vale subito anche nella stessa richiesta.
 *
 * Allo stesso modo tiene l'anno sociale (issue #220), che ogni riga di un
 * elenco di tessere o quote chiede per scrivere il suo anno.
 */
final class ModalitaAsdAttiva
{
    /** @var array<string, bool> */
    private array $perAssociazione = [];

    /** @var array<string, AnnoSociale> */
    private array $anniSociali = [];

    public static function per(?string $associazioneId): bool
    {
        if (blank($associazioneId)) {
            return false;
        }

        return app(self::class)->attiva($associazioneId);
    }

    public static function annoSociale(?string $associazioneId): AnnoSociale
    {
        return blank($associazioneId)
            ? AnnoSociale::per(null)
            : app(self::class)->anniSociali[$associazioneId] ??= AnnoSociale::per(Associazione::query()->find($associazioneId));
    }

    public static function dimenticaPer(string $associazioneId): void
    {
        app(self::class)->dimentica($associazioneId);
    }

    public function attiva(string $associazioneId): bool
    {
        return $this->perAssociazione[$associazioneId]
            ??= Associazione::query()->find($associazioneId)?->asd()->attiva ?? false;
    }

    public function dimentica(string $associazioneId): void
    {
        unset($this->perAssociazione[$associazioneId], $this->anniSociali[$associazioneId]);
    }
}
