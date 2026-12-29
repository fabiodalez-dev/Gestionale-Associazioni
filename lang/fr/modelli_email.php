<?php

/** Traduzioni dei modelli predefiniti (App\Services\Email\DefaultEmailTemplates). */
return [
    'benvenuto' => [
        'oggetto' => 'Bienvenue chez {NOME_ASSOCIAZIONE}, {NOME} !',
        'corpo_html' => '<h2>Bienvenue, {NOME} {COGNOME} !</h2><p>Nous sommes heureux de t\'accueillir parmi les membres de <strong>{NOME_ASSOCIAZIONE}</strong>.</p><p>Ton numéro de membre est : <strong>{NUMERO_SOCIO}</strong></p><p>Date d\'adhésion : {DATA_ISCRIZIONE}</p><p>Pour toute information, écris-nous à {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'scadenza_tessera' => [
        'oggetto' => 'Ta carte de membre {NUMERO_TESSERA} expire bientôt',
        'corpo_html' => '<h2>Bonjour {NOME},</h2><p>Nous te rappelons que ta carte de membre n° <strong>{NUMERO_TESSERA}</strong> de {NOME_ASSOCIAZIONE} expire le <strong>{DATA_SCADENZA}</strong>.</p><p>Nous t\'invitons à la renouveler au plus vite. Pour toute information, écris-nous à {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'scadenza_quota' => [
        'oggetto' => 'Rappel : cotisation à payer',
        'corpo_html' => '<h2>Bonjour {NOME},</h2><p>Nous te rappelons que la cotisation de <strong>€{IMPORTO}</strong> pour {NOME_ASSOCIAZIONE} n\'est pas encore payée.</p><p>Échéance : <strong>{DATA_SCADENZA}</strong></p><p>Pour toute information, écris-nous à {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'rinnovo_tessera' => [
        'oggetto' => 'Carte de membre renouvelée — {NOME_ASSOCIAZIONE}',
        'corpo_html' => '<h2>Carte de membre renouvelée !</h2><p>Bonjour {NOME},</p><p>Ta carte de membre n° <strong>{NUMERO_TESSERA}</strong> a bien été renouvelée.</p><p>Nouvelle date d\'expiration : <strong>{DATA_SCADENZA}</strong></p><p>Merci pour ton renouvellement !</p>',
    ],
    'invio_tessera' => [
        'oggetto' => 'La carte {ANNO_VALIDITA} de {NOME} {COGNOME} — {NOME_ASSOCIAZIONE}',
        'corpo_html' => '<h2>La carte de membre est prête</h2><p>Bonjour,</p><p>voici la carte de membre n° <strong>{NUMERO_TESSERA}</strong> de {NOME} {COGNOME} pour {NOME_ASSOCIAZIONE}. Elle est valable jusqu\'au <strong>{DATA_SCADENZA}</strong>.</p><p>{PULSANTI_TESSERA}</p><p>Les liens sont valables 30 jours : télécharge la carte et garde-la. Pour toute information, écris à {EMAIL_ASSOCIAZIONE}.</p>',
    ],
];
