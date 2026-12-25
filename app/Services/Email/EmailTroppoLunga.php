<?php

namespace App\Services\Email;

use Illuminate\Http\RedirectResponse;
use RuntimeException;

/** L'email finita, con layout e segnaposto, non sta in email_queue.body_html: il database potrebbe tagliarla senza dirlo. */
class EmailTroppoLunga extends RuntimeException
{
    /** Byte di una colonna TEXT: una lettera accentata ne occupa due. */
    private const MASSIMO = 65535;

    /** Per il testo scritto da una persona: il resto serve a layout, link e segnaposto. */
    public const MASSIMO_TESTO = 55000;

    public static function controlla(string $html): void
    {
        if (strlen($html) > self::MASSIMO) {
            throw new self('Il testo è troppo lungo per un\'email: accorcialo o scegli meno annunci.');
        }
    }

    /** È un limite spiegato a chi scrive, non un guasto da registrare. */
    public function report(): void {}

    public function render(): RedirectResponse
    {
        return back()->withInput()->with('danger', $this->getMessage());
    }
}
