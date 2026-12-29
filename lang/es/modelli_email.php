<?php

/** Traduzioni dei modelli predefiniti (App\Services\Email\DefaultEmailTemplates). */
return [
    'benvenuto' => [
        'oggetto' => '¡Te damos la bienvenida a {NOME_ASSOCIAZIONE}, {NOME}!',
        'corpo_html' => '<h2>¡Hola, {NOME} {COGNOME}!</h2><p>Nos alegra darte la bienvenida a <strong>{NOME_ASSOCIAZIONE}</strong>.</p><p>Tu número de socio es: <strong>{NUMERO_SOCIO}</strong></p><p>Fecha de inscripción: {DATA_ISCRIZIONE}</p><p>Para cualquier información, escríbenos a {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'scadenza_tessera' => [
        'oggetto' => 'Tu carné {NUMERO_TESSERA} está a punto de caducar',
        'corpo_html' => '<h2>Hola, {NOME}:</h2><p>Te recordamos que tu carné n.º <strong>{NUMERO_TESSERA}</strong> de {NOME_ASSOCIAZIONE} caduca el <strong>{DATA_SCADENZA}</strong>.</p><p>Te invitamos a renovarlo cuanto antes. Para más información, escríbenos a {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'scadenza_quota' => [
        'oggetto' => 'Recordatorio: cuota de socio pendiente',
        'corpo_html' => '<h2>Hola, {NOME}:</h2><p>Te recordamos que la cuota de <strong>€{IMPORTO}</strong> de {NOME_ASSOCIAZIONE} está todavía pendiente de pago.</p><p>Vencimiento: <strong>{DATA_SCADENZA}</strong></p><p>Para más información, escríbenos a {EMAIL_ASSOCIAZIONE}.</p>',
    ],
    'rinnovo_tessera' => [
        'oggetto' => 'Carné renovado — {NOME_ASSOCIAZIONE}',
        'corpo_html' => '<h2>¡Carné renovado!</h2><p>Hola, {NOME}:</p><p>Tu carné n.º <strong>{NUMERO_TESSERA}</strong> se ha renovado correctamente.</p><p>Nueva fecha de caducidad: <strong>{DATA_SCADENZA}</strong></p><p>¡Gracias por renovar!</p>',
    ],
    'invio_tessera' => [
        'oggetto' => 'El carné {ANNO_VALIDITA} de {NOME} {COGNOME} — {NOME_ASSOCIAZIONE}',
        'corpo_html' => '<h2>El carné está listo</h2><p>Hola:</p><p>aquí tienes el carné n.º <strong>{NUMERO_TESSERA}</strong> de {NOME} {COGNOME} para {NOME_ASSOCIAZIONE}. Es válido hasta el <strong>{DATA_SCADENZA}</strong>.</p><p>{PULSANTI_TESSERA}</p><p>Los enlaces valen 30 días: descarga el carné y guárdalo. Para más información, escribe a {EMAIL_ASSOCIAZIONE}.</p>',
    ],
];
