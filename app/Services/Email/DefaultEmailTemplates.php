<?php

namespace App\Services\Email;

use App\Models\EmailTemplate;

/**
 * Gli 8 template di default del legacy (getDefaultTemplates), replicati 1:1,
 * più quelli aggiunti dopo (invio_tessera).
 * Il seeding è idempotente e non sovrascrive le personalizzazioni del tenant.
 *
 * Aggiornamento dei predefiniti: ogni riga ricorda in default_hash l'hash
 * (sha256 di nome|oggetto|corpo_html) del predefinito da cui è nata.
 * sincronizza() sostituisce con il predefinito attuale solo i template
 * rimasti intatti (hash del contenuto uguale a default_hash o a un
 * predefinito di una versione precedente, elencato in STORICO, e nessun
 * corpo_json dell'editor visuale); quelli personalizzati restano com'erano e
 * la pagina dei template propone il nuovo predefinito.
 */
class DefaultEmailTemplates
{
    /**
     * Hash dei predefiniti delle versioni precedenti, per codice. Quando si
     * cambia un testo in all(), l'hash della versione vecchia va aggiunto
     * qui: i template ancora uguali a quella versione vengono aggiornati da
     * sincronizza() anche se non hanno default_hash (installazioni
     * precedenti alla colonna).
     *
     * @var array<string, list<string>>
     */
    public const STORICO = [
        'benvenuto' => [],
        'scadenza_tessera' => [],
        'scadenza_quota' => [],
        'assemblea' => [],
        'comunicazione' => [],
        'rinnovo_tessera' => [],
        'invio_tessera' => [],
        'pagamento_quota' => [],
        'nuova_preiscrizione' => [],
    ];

    /**
     * Ordine esplicito e completo dei template nella UI
     * (il legacy usava MySQL FIELD() con i codici fuori lista in testa).
     *
     * @var list<string>
     */
    public const ORDER = [
        'benvenuto',
        'scadenza_tessera',
        'scadenza_quota',
        'assemblea',
        'comunicazione',
        'rinnovo_tessera',
        'invio_tessera',
        'pagamento_quota',
        'nuova_preiscrizione',
    ];

    /**
     * @return array<string, array{nome: string, oggetto: string, corpo_html: string}>
     */
    public static function all(): array
    {
        return [
            'benvenuto' => [
                'nome' => 'Benvenuto nuovo socio',
                'oggetto' => 'Benvenuto in {NOME_ASSOCIAZIONE}, {NOME}!',
                'corpo_html' => '<h2>Benvenuto, {NOME} {COGNOME}!</h2><p>Siamo lieti di accoglierti come nuovo socio di <strong>{NOME_ASSOCIAZIONE}</strong>.</p><p>Il tuo numero socio è: <strong>{NUMERO_SOCIO}</strong></p><p>Data iscrizione: {DATA_ISCRIZIONE}</p><p>Per qualsiasi informazione, contattaci a {EMAIL_ASSOCIAZIONE}.</p>',
            ],
            'scadenza_tessera' => [
                'nome' => 'Promemoria scadenza tessera',
                'oggetto' => 'La tua tessera {NUMERO_TESSERA} sta per scadere',
                'corpo_html' => '<h2>Ciao {NOME},</h2><p>Ti ricordiamo che la tua tessera n. <strong>{NUMERO_TESSERA}</strong> presso {NOME_ASSOCIAZIONE} scadrà il <strong>{DATA_SCADENZA}</strong>.</p><p>Ti invitiamo a rinnovarla al più presto. Per informazioni contattaci a {EMAIL_ASSOCIAZIONE}.</p>',
            ],
            'scadenza_quota' => [
                'nome' => 'Promemoria quota da pagare',
                'oggetto' => 'Promemoria: quota associativa da pagare',
                'corpo_html' => '<h2>Ciao {NOME},</h2><p>Ti ricordiamo che la quota associativa di <strong>€{IMPORTO}</strong> per {NOME_ASSOCIAZIONE} risulta ancora da pagare.</p><p>Scadenza: <strong>{DATA_SCADENZA}</strong></p><p>Per informazioni contattaci a {EMAIL_ASSOCIAZIONE}.</p>',
            ],
            'assemblea' => [
                'nome' => 'Convocazione assemblea',
                'oggetto' => 'Convocazione: {TITOLO_EVENTO}',
                'corpo_html' => '<h2>Convocazione Assemblea</h2><p>Caro/a {NOME} {COGNOME},</p><p>Sei convocato/a all\'assemblea <strong>{TITOLO_EVENTO}</strong>.</p><p>Data: <strong>{DATA_EVENTO}</strong><br>Luogo: <strong>{LUOGO_EVENTO}</strong></p><p>La tua partecipazione è importante. Per informazioni contattaci a {EMAIL_ASSOCIAZIONE}.</p>',
            ],
            'comunicazione' => [
                'nome' => 'Comunicazione generica',
                'oggetto' => '{NOME_ASSOCIAZIONE} — Comunicazione',
                'corpo_html' => '<p>Caro/a {NOME} {COGNOME},</p><p>Questa è una comunicazione da parte di {NOME_ASSOCIAZIONE}.</p>',
            ],
            'rinnovo_tessera' => [
                'nome' => 'Conferma rinnovo tessera',
                'oggetto' => 'Tessera rinnovata — {NOME_ASSOCIAZIONE}',
                'corpo_html' => '<h2>Tessera rinnovata!</h2><p>Ciao {NOME},</p><p>La tua tessera n. <strong>{NUMERO_TESSERA}</strong> è stata rinnovata con successo.</p><p>Nuova scadenza: <strong>{DATA_SCADENZA}</strong></p><p>Grazie per il rinnovo!</p>',
            ],
            'invio_tessera' => [
                'nome' => 'Invio della tessera',
                'oggetto' => 'La tessera {ANNO_VALIDITA} di {NOME} {COGNOME} — {NOME_ASSOCIAZIONE}',
                'corpo_html' => '<h2>La tessera è pronta</h2><p>Ciao,</p><p>qui trovi la tessera n. <strong>{NUMERO_TESSERA}</strong> di {NOME} {COGNOME} per {NOME_ASSOCIAZIONE}. È valida fino al <strong>{DATA_SCADENZA}</strong>.</p><p>{PULSANTI_TESSERA}</p><p>I link valgono 30 giorni: scarica la tessera e conservala. Per informazioni scrivi a {EMAIL_ASSOCIAZIONE}.</p>',
            ],
            'pagamento_quota' => [
                'nome' => 'Conferma pagamento quota',
                'oggetto' => 'Pagamento registrato — {NOME_ASSOCIAZIONE}',
                'corpo_html' => '<h2>Pagamento ricevuto!</h2><p>Ciao {NOME},</p><p>Confermiamo la ricezione del pagamento di <strong>€{IMPORTO}</strong> in data {DATA_PAGAMENTO}.</p><p>Grazie per il tuo contributo a {NOME_ASSOCIAZIONE}!</p>',
            ],
            'nuova_preiscrizione' => [
                'nome' => 'Notifica nuova pre-iscrizione',
                'oggetto' => 'Nuova pre-iscrizione: {NOME} {COGNOME}',
                'corpo_html' => '<h2>Nuova richiesta di pre-iscrizione</h2><p>Un nuovo utente ha richiesto l\'iscrizione a <strong>{NOME_ASSOCIAZIONE}</strong>:</p><table style="border-collapse:collapse;width:100%;"><tr><td style="padding:6px 12px;border:1px solid #ddd;font-weight:bold;">Nome</td><td style="padding:6px 12px;border:1px solid #ddd;">{NOME} {COGNOME}</td></tr><tr><td style="padding:6px 12px;border:1px solid #ddd;font-weight:bold;">Email</td><td style="padding:6px 12px;border:1px solid #ddd;">{EMAIL}</td></tr><tr><td style="padding:6px 12px;border:1px solid #ddd;font-weight:bold;">Telefono</td><td style="padding:6px 12px;border:1px solid #ddd;">{TELEFONO}</td></tr><tr><td style="padding:6px 12px;border:1px solid #ddd;font-weight:bold;">Codice Fiscale</td><td style="padding:6px 12px;border:1px solid #ddd;">{CODICE_FISCALE}</td></tr></table><p style="margin-top:16px;">Accedi al pannello di gestione per approvare o rifiutare la richiesta.</p>',
            ],
        ];
    }

    /** Modelli che partono da soli verso i soci: gli unici che hanno una lingua. */
    public const TRADUCIBILI = ['benvenuto', 'scadenza_tessera', 'scadenza_quota', 'rinnovo_tessera', 'invio_tessera'];

    /**
     * Traduzione del predefinito (lang/xx/modelli_email.php), null se non c'è.
     *
     * @return array{oggetto: string, corpo_html: string}|null
     */
    public static function tradotto(string $codice, string $lingua): ?array
    {
        // Senza ripiego: per una lingua che non c'è vale l'italiano, non l'inglese
        $testo = $lingua === 'it' ? null : app('translator')->get('modelli_email.'.$codice, [], $lingua, false);

        return is_array($testo) ? $testo : null;
    }

    /**
     * Impronta di un template: sha256 di nome|oggetto|corpo_html.
     *
     * @param  array{nome: string, oggetto: string, corpo_html: string}|EmailTemplate  $tpl
     */
    public static function hash(array|EmailTemplate $tpl): string
    {
        return hash('sha256', $tpl['nome'].'|'.$tpl['oggetto'].'|'.$tpl['corpo_html']);
    }

    /** Hash del predefinito attuale per il codice, null se il codice non è un predefinito. */
    public static function hashPredefinito(string $codice): ?string
    {
        $tpl = self::all()[$codice] ?? null;

        return $tpl === null ? null : self::hash($tpl);
    }

    /**
     * Il template è ancora un predefinito non toccato (attuale o di una
     * versione precedente)?
     */
    public static function intatto(EmailTemplate $template): bool
    {
        if ($template->corpo_json !== null || ! isset(self::all()[$template->codice])) {
            return false;
        }

        $attuale = self::hash($template);

        return $attuale === $template->default_hash
            || $attuale === self::hashPredefinito($template->codice)
            || in_array($attuale, self::storico($template->codice), true);
    }

    /**
     * Hash dei predefiniti precedenti per il codice (vuoto finché un testo
     * non cambia).
     *
     * @return list<string>
     */
    public static function storico(string $codice): array
    {
        return self::STORICO[$codice] ?? [];
    }

    /**
     * Porta al predefinito attuale i template intatti di tutte le
     * associazioni. Quelli personalizzati (contenuto diverso, oppure
     * corpo_json valorizzato dall'editor visuale) non si toccano; quelli
     * cancellati non vengono ricreati. Idempotente.
     *
     * @return array{aggiornati: int, saltati: int}
     */
    public static function sincronizza(): array
    {
        $aggiornati = 0;
        $saltati = 0;

        EmailTemplate::allTenants()
            ->whereIn('codice', array_keys(self::all()))
            ->orderBy('id')
            ->each(function (EmailTemplate $template) use (&$aggiornati, &$saltati): void {
                $predefinito = self::all()[$template->codice];
                $hashNuovo = self::hash($predefinito);

                if (! self::intatto($template)) {
                    $saltati++;

                    return;
                }

                if (self::hash($template) === $hashNuovo) {
                    // Già uguale al predefinito attuale: si annota solo da dove viene
                    if ($template->default_hash !== $hashNuovo) {
                        $template->forceFill(['default_hash' => $hashNuovo])->saveQuietly();
                    }

                    return;
                }

                $template->forceFill([
                    'nome' => $predefinito['nome'],
                    'oggetto' => $predefinito['oggetto'],
                    'corpo_html' => $predefinito['corpo_html'],
                    'default_hash' => $hashNuovo,
                ])->save();
                $aggiornati++;
            }, 200);

        return ['aggiornati' => $aggiornati, 'saltati' => $saltati];
    }

    /**
     * Seed idempotente dei template di default per il tenant (non sovrascrive gli esistenti).
     *
     * @param  list<string>|null  $codici  solo questi codici; null = tutti
     */
    public static function seedFor(string $associazioneId, ?array $codici = null): void
    {
        $esistenti = EmailTemplate::forAssociazione($associazioneId)
            ->pluck('codice')
            ->all();

        foreach (self::all() as $codice => $tpl) {
            if (in_array($codice, $esistenti, true) || ($codici !== null && ! in_array($codice, $codici, true))) {
                continue;
            }

            EmailTemplate::create([
                'associazione_id' => $associazioneId,
                'codice' => $codice,
                'nome' => $tpl['nome'],
                'oggetto' => $tpl['oggetto'],
                'corpo_html' => $tpl['corpo_html'],
                'corpo_json' => null,
                'default_hash' => self::hash($tpl),
                'attivo' => true,
            ]);
        }
    }
}
