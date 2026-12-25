<?php

namespace Tests\Feature\Calendario;

use App\Services\Calendario\CalendarioEsterno;
use App\Settings\GoogleCalendarSettings;
use RuntimeException;

/** Finto client: registra le chiamate al posto di Google. */
class CalendarioFinto implements CalendarioEsterno
{
    /** @var array<string, array<string, mixed>> */
    public array $eventi = [];

    /** @var list<string> */
    public array $chiamate = [];

    public ?string $errore = null;

    private int $contatore = 0;

    public function salva(GoogleCalendarSettings $impostazioni, array $dati, ?string $idEsterno): string
    {
        if ($this->errore !== null) {
            throw new RuntimeException($this->errore);
        }
        $id = $idEsterno ?? 'g'.(++$this->contatore);
        $this->chiamate[] = ($idEsterno === null ? 'crea:' : 'aggiorna:').$id.'@'.$impostazioni->calendar_id;
        $this->eventi[$id] = $dati;

        return $id;
    }

    public function elimina(GoogleCalendarSettings $impostazioni, string $idEsterno): void
    {
        $this->chiamate[] = 'elimina:'.$idEsterno;
        unset($this->eventi[$idEsterno]);
    }

    public function verifica(GoogleCalendarSettings $impostazioni): string
    {
        return 'Calendario di prova';
    }
}
