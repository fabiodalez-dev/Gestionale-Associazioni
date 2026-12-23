<?php

namespace App\Jobs;

use App\Models\IscrizionePush;
use App\Services\Comunicazione\NotifichePush;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class InviaNotificaPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public string $iscrizioneId, public string $titolo, public string $testo) {}

    public function handle(NotifichePush $push): void
    {
        $iscrizione = IscrizionePush::allTenants()->find($this->iscrizioneId);
        if ($iscrizione !== null) {
            $push->invia($iscrizione, $this->titolo, $this->testo);
        }
    }
}
