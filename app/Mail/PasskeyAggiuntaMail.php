<?php

namespace App\Mail;

use App\Models\Socio;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Avviso di sicurezza: da adesso si entra nell'area soci anche con questa passkey. */
class PasskeyAggiuntaMail extends Mailable
{
    use Queueable;

    public function __construct(public Socio $socio, public string $dispositivo) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Nuova passkey per la tua area soci — :nome', ['nome' => (string) $this->socio->associazione?->nome]));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.passkey-aggiunta', with: ['quando' => now()->timezone('Europe/Rome')->format('d/m/Y H:i')]);
    }
}
