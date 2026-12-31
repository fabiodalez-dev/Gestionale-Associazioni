<?php

namespace App\Mail;

use App\Models\Socio;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Avviso di sicurezza: da adesso questo operatore apre l'area soci del socio senza la sua password. */
class SchedaCollegataMail extends Mailable
{
    use Queueable;

    public function __construct(public Socio $socio, public string $operatore) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('La tua scheda socio è collegata a un accesso del gestionale — :nome', ['nome' => (string) $this->socio->associazione?->nome]));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.scheda-collegata', with: ['quando' => now()->timezone('Europe/Rome')->format('d/m/Y H:i')]);
    }
}
