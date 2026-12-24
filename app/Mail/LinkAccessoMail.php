<?php

namespace App\Mail;

use App\Models\Account;
use App\Models\Socio;
use App\Services\Accesso\AccessoConLink;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Link per entrare senza password (AccessoConLink). Mai in coda: contiene il token. */
class LinkAccessoMail extends Mailable
{
    use Queueable;

    public function __construct(public Socio|Account $persona, public string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Il tuo link per entrare — :nome', ['nome' => (string) $this->persona->associazione?->nome]));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.link-accesso', with: ['minuti' => AccessoConLink::MINUTI]);
    }
}
