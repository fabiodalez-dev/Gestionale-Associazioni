<?php

/** Traduzioni dei modelli predefiniti (App\Services\Email\DefaultEmailTemplates). */
return [
    'benvenuto' => [
        'oggetto' => 'Welcome to {NOME_ASSOCIAZIONE}, {NOME}!',
        'corpo_html' => '<h2>Welcome, {NOME} {COGNOME}!</h2><p>We are happy to welcome you as a new member of <strong>{NOME_ASSOCIAZIONE}</strong>.</p><p>Your member number is: <strong>{NUMERO_SOCIO}</strong></p><p>Member since: {DATA_ISCRIZIONE}</p><p>For any information, write to us at {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'scadenza_tessera' => [
        'oggetto' => 'Your membership card {NUMERO_TESSERA} is about to expire',
        'corpo_html' => '<h2>Hello {NOME},</h2><p>This is a reminder that your membership card no. <strong>{NUMERO_TESSERA}</strong> with {NOME_ASSOCIAZIONE} expires on <strong>{DATA_SCADENZA}</strong>.</p><p>Please renew it as soon as possible. For information, write to us at {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'scadenza_quota' => [
        'oggetto' => 'Reminder: membership fee to pay',
        'corpo_html' => '<h2>Hello {NOME},</h2><p>This is a reminder that the membership fee of <strong>€{IMPORTO}</strong> for {NOME_ASSOCIAZIONE} has not been paid yet.</p><p>Due date: <strong>{DATA_SCADENZA}</strong></p><p>For information, write to us at {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'rinnovo_tessera' => [
        'oggetto' => 'Membership card renewed — {NOME_ASSOCIAZIONE}',
        'corpo_html' => '<h2>Membership card renewed!</h2><p>Hello {NOME},</p><p>Your membership card no. <strong>{NUMERO_TESSERA}</strong> has been renewed.</p><p>New expiry date: <strong>{DATA_SCADENZA}</strong></p><p>Thank you for renewing!</p>',
    ],
    'invio_tessera' => [
        'oggetto' => 'Membership card {ANNO_VALIDITA} of {NOME} {COGNOME} — {NOME_ASSOCIAZIONE}',
        'corpo_html' => '<h2>The membership card is ready</h2><p>Hello,</p><p>here is membership card no. <strong>{NUMERO_TESSERA}</strong> of {NOME} {COGNOME} for {NOME_ASSOCIAZIONE}. It is valid until <strong>{DATA_SCADENZA}</strong>.</p><p>{PULSANTI_TESSERA}</p><p>The links work for 30 days: download the card and keep it. For information, write to {EMAIL_ASSOCIAZIONE}.</p>',
    ],
];
