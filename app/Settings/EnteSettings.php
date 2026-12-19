<?php

namespace App\Settings;

use App\Support\ModalitaSportiva;

/**
 * Forma dell'ente (#116, parte della #83): ETS, APS, ODV o altro ente
 * (predefinita), associazione sportiva dilettantistica (ASD) o società
 * sportiva dilettantistica (SSD).
 *
 * ASD e SSD accendono i moduli sportivi (certificati medici al check-in,
 * tesseramento sportivo, carnet, istruttori); con la forma predefinita
 * restano nascosti, senza cancellare dati. Il punto unico per saperlo è
 * Associazione::isSportiva(), o ModalitaSportiva per il tenant corrente.
 */
class EnteSettings extends ImpostazioniAssociazione
{
    public const FORMA_ETS = 'ets';

    public const FORMA_ASD = 'asd';

    public const FORMA_SSD = 'ssd';

    /** @var array<string, string> */
    public const FORME = [
        self::FORMA_ETS => 'ETS, APS, ODV o altro ente',
        self::FORMA_ASD => 'ASD - associazione sportiva dilettantistica',
        self::FORMA_SSD => 'SSD - società sportiva dilettantistica',
    ];

    /** Forme che accendono i moduli sportivi. */
    public const FORME_SPORTIVE = [self::FORMA_ASD, self::FORMA_SSD];

    public string $forma;

    public static function group(): string
    {
        return 'ente';
    }

    /** Nessuna colonna corrispondente su `associazioni`. */
    public static function colonne(): array
    {
        return [];
    }

    public function sportiva(): bool
    {
        return in_array($this->forma, self::FORME_SPORTIVE, true);
    }

    public function ssd(): bool
    {
        return $this->forma === self::FORMA_SSD;
    }

    public function save(): self
    {
        parent::save();

        // La modalità del tenant corrente è letta una volta per richiesta
        ModalitaSportiva::dimentica();

        return $this;
    }

    protected static function normalizza(array $valori): array
    {
        $forma = $valori['forma'] ?? null;

        return [
            'forma' => array_key_exists((string) $forma, self::FORME) ? (string) $forma : self::FORMA_ETS,
        ];
    }
}
