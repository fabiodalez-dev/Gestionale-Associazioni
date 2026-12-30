<?php

namespace App\Observers;

use App\Services\ApiV1\WebhookInUscita;
use Illuminate\Database\Eloquent\Model;

/**
 * Manda ai webhook le modifiche ai dati che interessano.
 */
class WebhookObserver
{
    public function __construct(private readonly WebhookInUscita $webhook) {}

    public function created(Model $modello): void
    {
        $this->webhook->modificato($modello, true);
    }

    public function updated(Model $modello): void
    {
        $this->webhook->modificato($modello, false);
    }

    public function deleted(Model $modello): void
    {
        $this->webhook->eliminato($modello);
    }
}
