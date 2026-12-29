<?php

/** Traduzioni dei modelli predefiniti (App\Services\Email\DefaultEmailTemplates). */
return [
    'benvenuto' => [
        'oggetto' => 'Willkommen bei {NOME_ASSOCIAZIONE}, {NOME}!',
        'corpo_html' => '<h2>Willkommen, {NOME} {COGNOME}!</h2><p>Wir freuen uns, dich als neues Mitglied von <strong>{NOME_ASSOCIAZIONE}</strong> zu begrüßen.</p><p>Deine Mitgliedsnummer lautet: <strong>{NUMERO_SOCIO}</strong></p><p>Mitglied seit: {DATA_ISCRIZIONE}</p><p>Bei Fragen schreib uns an {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'scadenza_tessera' => [
        'oggetto' => 'Dein Mitgliedsausweis {NUMERO_TESSERA} läuft bald ab',
        'corpo_html' => '<h2>Hallo {NOME},</h2><p>wir erinnern dich daran, dass dein Mitgliedsausweis Nr. <strong>{NUMERO_TESSERA}</strong> bei {NOME_ASSOCIAZIONE} am <strong>{DATA_SCADENZA}</strong> abläuft.</p><p>Bitte verlängere ihn so bald wie möglich. Bei Fragen schreib uns an {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'scadenza_quota' => [
        'oggetto' => 'Erinnerung: Mitgliedsbeitrag zu zahlen',
        'corpo_html' => '<h2>Hallo {NOME},</h2><p>wir erinnern dich daran, dass der Mitgliedsbeitrag von <strong>€{IMPORTO}</strong> für {NOME_ASSOCIAZIONE} noch offen ist.</p><p>Fällig am: <strong>{DATA_SCADENZA}</strong></p><p>Bei Fragen schreib uns an {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'rinnovo_tessera' => [
        'oggetto' => 'Mitgliedsausweis verlängert — {NOME_ASSOCIAZIONE}',
        'corpo_html' => '<h2>Mitgliedsausweis verlängert!</h2><p>Hallo {NOME},</p><p>dein Mitgliedsausweis Nr. <strong>{NUMERO_TESSERA}</strong> wurde verlängert.</p><p>Neues Ablaufdatum: <strong>{DATA_SCADENZA}</strong></p><p>Vielen Dank für die Verlängerung!</p>',
    ],
    'invio_tessera' => [
        'oggetto' => 'Mitgliedsausweis {ANNO_VALIDITA} von {NOME} {COGNOME} — {NOME_ASSOCIAZIONE}',
        'corpo_html' => '<h2>Der Mitgliedsausweis ist fertig</h2><p>Hallo,</p><p>hier ist der Mitgliedsausweis Nr. <strong>{NUMERO_TESSERA}</strong> von {NOME} {COGNOME} für {NOME_ASSOCIAZIONE}. Er ist bis zum <strong>{DATA_SCADENZA}</strong> gültig.</p><p>{PULSANTI_TESSERA}</p><p>Die Links gelten 30 Tage: Lade den Ausweis herunter und bewahre ihn auf. Bei Fragen schreib an {EMAIL_ASSOCIAZIONE}.</p>',
    ],
];
