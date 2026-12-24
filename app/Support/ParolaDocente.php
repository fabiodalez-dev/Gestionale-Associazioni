<?php

namespace App\Support;

use App\Models\Socio;

/** Chi tiene i corsi: «istruttore» per le associazioni sportive, «docente» per le altre. */
final class ParolaDocente
{
    private const SOSTITUZIONI = [
        'dell\'istruttore' => 'del docente', 'all\'istruttore' => 'al docente', 'L\'istruttore' => 'Il docente', 'l\'istruttore' => 'il docente',
        'degli istruttori' => 'dei docenti', 'gli istruttori' => 'i docenti', 'Istruttori e allenatori' => 'Docenti',
        'Istruttori' => 'Docenti', 'istruttori' => 'docenti', 'Istruttore' => 'Docente', 'istruttore' => 'docente',
    ];

    public static function in(string $testo): string
    {
        return ModalitaAsdAttiva::per(Socio::currentAssociazioneId()) ? $testo : strtr($testo, self::SOSTITUZIONI);
    }
}
