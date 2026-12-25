<?php

namespace App\Services\Pagamenti;

use Illuminate\Support\Carbon;

/** Che cosa ha risposto il gateway a un rimborso. */
final readonly class EsitoRimborso
{
    /** Il denaro è stato restituito. */
    public const FATTO = 'fatto';

    /** Il gateway lo ha accettato ma non è ancora concluso. */
    public const IN_CORSO = 'in_corso';

    /** Non è partito niente, o il gateway lo ha annullato. */
    public const RIFIUTATO = 'rifiutato';

    /** Nessuna risposta certa: può essere partito oppure no. */
    public const INCERTO = 'incerto';

    private function __construct(
        public string $stato,
        public ?string $id = null,
        public ?string $messaggio = null,
        public ?string $data = null,
    ) {}

    /** @param int|string|null $quando istante del rimborso secondo il gateway */
    public static function fatto(?string $id, int|string|null $quando = null): self
    {
        return new self(self::FATTO, $id, null, blank($quando) ? null : Carbon::parse($quando)->setTimezone('Europe/Rome')->toDateString());
    }

    public static function inCorso(string $id, ?string $messaggio = null): self
    {
        return new self(self::IN_CORSO, $id, $messaggio);
    }

    public static function rifiutato(string $messaggio, ?string $id = null): self
    {
        return new self(self::RIFIUTATO, $id, $messaggio);
    }

    public static function incerto(string $messaggio): self
    {
        return new self(self::INCERTO, null, $messaggio);
    }
}
