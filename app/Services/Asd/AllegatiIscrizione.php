<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\FirmaModulo;
use App\Models\Socio;
use App\Settings\AsdSettings;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\RiduciImmagine;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Firma e certificato medico nei moduli pubblici (modalità ASD/SSD, issue
 * #83, fase 5): pre-iscrizione /preiscrizione/{uuid} e iscrizione dal sito
 * /a/{slug}/iscriviti.
 *
 * - modalita() / regole(): campi e validazione secondo le impostazioni
 *   firma_modulo e certificato_modulo; con la modalità ASD spenta, o con
 *   "no", nessun campo e nessuna regola: i moduli restano quelli di prima.
 * - separa(): toglie i campi degli allegati dai dati del modulo, che non
 *   devono mai finire in dati_form.
 * - parcheggia(): la firma (data URL PNG) viene decodificata e ricodificata
 *   con GD entro limiti di peso e dimensioni; il certificato (PDF o foto,
 *   foto ridotte e senza EXIF con RiduciImmagine) prende un nome casuale con
 *   NomeFileSicuro. Entrambi vanno sul disco privato local, in una cartella
 *   di parcheggio: per gli ospiti resta lì fino alla conferma dell'email.
 * - registra(): dentro la transazione che crea o aggiorna il socio crea i
 *   documenti del socio (certificato "da verificare", firma) e la
 *   FirmaModulo. Se la transazione fallisce i file già copiati vengono
 *   cancellati; se va a buon fine la cartella di parcheggio si svuota.
 *
 * La firma è una firma elettronica semplice: oltre all'immagine si
 * registrano firmatario, veste (interessato o tutore), IP, user agent,
 * impronta SHA-256 del testo sottoscritto (dichiarazione più dati del
 * modulo) e ora della firma.
 */
class AllegatiIscrizione
{
    public const CAMPO_FIRMA = 'firma_png';

    public const CAMPO_FIRMATARIO = 'firma_nome';

    public const CAMPO_QUALITA = 'firma_in_qualita_di';

    public const CAMPO_CERTIFICATO = 'certificato_file';

    public const CAMPO_SOTTOTIPO = 'certificato_sottotipo';

    public const CAMPO_RILASCIO = 'certificato_rilascio';

    public const CAMPO_SCADENZA = 'certificato_scadenza';

    /** Campi degli allegati: mai in dati_form. */
    public const CAMPI = [
        self::CAMPO_FIRMA,
        self::CAMPO_FIRMATARIO,
        self::CAMPO_QUALITA,
        self::CAMPO_CERTIFICATO,
        self::CAMPO_SOTTOTIPO,
        self::CAMPO_RILASCIO,
        self::CAMPO_SCADENZA,
    ];

    private const PREFISSO_FIRMA = 'data:image/png;base64,';

    /** Peso massimo del PNG della firma, decodificato. */
    public const FIRMA_BYTE_MASSIMI = 512 * 1024;

    /** Dimensioni massime della firma in pixel (il canvas è al massimo 2x la larghezza del modulo). */
    public const FIRMA_LARGHEZZA_MASSIMA = 2400;

    public const FIRMA_ALTEZZA_MASSIMA = 1200;

    /** Lunghezza massima del data URL: prefisso (22) più base64 del peso massimo (4/3, arrotondato). */
    public const FIRMA_LUNGHEZZA_MASSIMA = 699_100;

    /** Peso massimo del certificato in KB (come i documenti caricati dalla segreteria). */
    public const CERTIFICATO_KB_MASSIMI = 10240;

    public const ESTENSIONI_CERTIFICATO = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    public const MIME_CERTIFICATO = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    /** @var array<string, string> */
    public const ORIGINI = [
        'preiscrizione' => 'modulo di pre-iscrizione',
        'rinnovo_dati' => 'modulo di rinnovo dei dati',
        'iscrizione_online' => 'modulo di iscrizione del sito',
    ];

    /**
     * Campi da mostrare: 'no', 'facoltativa' o 'obbligatoria' per firma e
     * certificato. Sempre 'no' con la modalità ASD spenta.
     *
     * @return array{firma: string, certificato: string}
     */
    public function modalita(Associazione $associazione): array
    {
        $asd = $associazione->asd();

        if (! $asd->attiva) {
            return ['firma' => AsdSettings::MODULO_NO, 'certificato' => AsdSettings::MODULO_NO];
        }

        return ['firma' => $asd->firma_modulo, 'certificato' => $asd->certificato_modulo];
    }

    /** Il modulo ha almeno uno dei due campi (e quindi va inviato come multipart). */
    public function attivi(Associazione $associazione): bool
    {
        return $this->modalita($associazione) !== ['firma' => AsdSettings::MODULO_NO, 'certificato' => AsdSettings::MODULO_NO];
    }

    /**
     * Regole di validazione dei campi mostrati (nessuna se non ce ne sono).
     *
     * @return array<string, list<mixed>>
     */
    public function regole(Associazione $associazione): array
    {
        $modalita = $this->modalita($associazione);
        $regole = [];

        if ($modalita['firma'] !== AsdSettings::MODULO_NO) {
            $regole[self::CAMPO_FIRMA] = [
                'bail',
                $modalita['firma'] === AsdSettings::MODULO_OBBLIGATORIA ? 'required' : 'nullable',
                'string',
                'max:'.self::FIRMA_LUNGHEZZA_MASSIMA,
                function (string $attributo, mixed $valore, Closure $fallisci): void {
                    if (! is_string($valore) || $this->ricodificaFirma($valore) === null) {
                        $fallisci('La firma non è valida: cancellala e firma di nuovo.');
                    }
                },
            ];
            $regole[self::CAMPO_FIRMATARIO] = ['required_with:'.self::CAMPO_FIRMA, 'nullable', 'string', 'max:150'];
            $regole[self::CAMPO_QUALITA] = ['required_with:'.self::CAMPO_FIRMA, 'nullable', Rule::in(array_keys(FirmaModulo::IN_QUALITA_DI))];
        }

        if ($modalita['certificato'] !== AsdSettings::MODULO_NO) {
            $regole[self::CAMPO_CERTIFICATO] = [
                $modalita['certificato'] === AsdSettings::MODULO_OBBLIGATORIA ? 'required' : 'nullable',
                'file',
                'max:'.self::CERTIFICATO_KB_MASSIMI,
                'mimes:'.implode(',', self::ESTENSIONI_CERTIFICATO),
                'mimetypes:'.implode(',', self::MIME_CERTIFICATO),
            ];
            $regole[self::CAMPO_SOTTOTIPO] = ['required_with:'.self::CAMPO_CERTIFICATO, 'nullable', Rule::in(array_keys(DocumentoSocio::SOTTOTIPI_CERTIFICATO))];
            $regole[self::CAMPO_RILASCIO] = ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'];
            $regole[self::CAMPO_SCADENZA] = ['required_with:'.self::CAMPO_CERTIFICATO, 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'];
        }

        return $regole;
    }

    /**
     * @return array<string, string>
     */
    public function attributi(): array
    {
        return [
            self::CAMPO_FIRMA => 'firma',
            self::CAMPO_FIRMATARIO => 'nome di chi firma',
            self::CAMPO_QUALITA => 'firmo come',
            self::CAMPO_CERTIFICATO => 'certificato medico',
            self::CAMPO_SOTTOTIPO => 'tipo di certificato',
            self::CAMPO_RILASCIO => 'data di rilascio del certificato',
            self::CAMPO_SCADENZA => 'scadenza del certificato',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messaggi(): array
    {
        return [
            self::CAMPO_FIRMA.'.required' => 'Firma il modulo nel riquadro della firma.',
            self::CAMPO_FIRMA.'.max' => 'La firma è troppo grande: cancellala e firma di nuovo.',
            self::CAMPO_CERTIFICATO.'.required' => 'Carica il certificato medico.',
            self::CAMPO_CERTIFICATO.'.max' => 'Il certificato medico non può superare 10 MB.',
            self::CAMPO_CERTIFICATO.'.mimes' => 'Il certificato medico deve essere un PDF o una foto (JPG, PNG o WebP).',
            self::CAMPO_CERTIFICATO.'.mimetypes' => 'Il certificato medico deve essere un PDF o una foto (JPG, PNG o WebP).',
            self::CAMPO_SCADENZA.'.after_or_equal' => 'Il certificato medico è già scaduto: carica quello in corso di validità.',
            self::CAMPO_RILASCIO.'.before_or_equal' => 'La data di rilascio del certificato non può essere nel futuro.',
        ];
    }

    /**
     * Dichiarazione mostrata sopra la firma: con i dati del modulo è il
     * testo di cui si registra l'impronta.
     */
    public function testoFirma(Associazione $associazione): string
    {
        return 'Con la firma confermo che i dati inseriti in questo modulo sono veritieri e chiedo l\'iscrizione a '
            .$associazione->nome.'. Ho letto l\'informativa sulla privacy dell\'associazione.';
    }

    /**
     * Dati del modulo e campi degli allegati, separati.
     *
     * @param  array<string, mixed>  $dati
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function separa(array $dati): array
    {
        $allegati = array_intersect_key($dati, array_flip(self::CAMPI));

        // Solo i campi compilati: senza firma né file non c'è nulla da salvare
        if (blank($allegati[self::CAMPO_FIRMA] ?? null) && ! (($allegati[self::CAMPO_CERTIFICATO] ?? null) instanceof UploadedFile)) {
            $allegati = [];
        }

        return [array_diff_key($dati, array_flip(self::CAMPI)), $allegati];
    }

    /**
     * Cartella di parcheggio per un invio che non passa da
     * IscrizioneDaConfermare (pre-iscrizione, iscrizione con account).
     */
    public function cartellaTemporanea(Associazione $associazione): string
    {
        return 'iscrizioni-in-sospeso/'.$associazione->id.'/'.bin2hex(random_bytes(16));
    }

    /**
     * Ricodifica firma e certificato nella cartella (disco local) e ritorna
     * i dati per registra(), o null se non c'è nulla. Se qualcosa va storto
     * la cartella viene svuotata.
     *
     * @param  array<string, mixed>  $campi  campi validati degli allegati (da separa())
     * @param  array<string, mixed>  $datiModulo  dati del modulo, per l'impronta del testo firmato
     * @return array<string, mixed>|null
     */
    public function parcheggia(Associazione $associazione, string $cartella, array $campi, array $datiModulo, ?string $ip, ?string $userAgent): ?array
    {
        $disco = Storage::disk('local');
        $allegati = ['cartella' => $cartella];

        try {
            $firma = $campi[self::CAMPO_FIRMA] ?? null;
            if (is_string($firma) && $firma !== '') {
                $png = $this->ricodificaFirma($firma) ?? throw new RuntimeException('Firma non valida.');
                $percorso = $cartella.'/firma.png';
                // Il disco local non lancia eccezioni (throw=false): senza
                // questo controllo l'iscrizione finirebbe senza firma
                if ($disco->put($percorso, $png) !== true) {
                    throw new RuntimeException('Firma non salvata.');
                }

                $allegati['firma'] = [
                    'percorso' => $percorso,
                    'firmatario_nome' => mb_substr(trim((string) ($campi[self::CAMPO_FIRMATARIO] ?? '')), 0, 150),
                    'in_qualita_di' => (string) ($campi[self::CAMPO_QUALITA] ?? FirmaModulo::IN_QUALITA_INTERESSATO),
                    'ip' => $ip !== null ? mb_substr($ip, 0, 45) : null,
                    'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
                    'testo_hash' => $this->impronta($associazione, $datiModulo),
                    'firmata_at' => now()->toIso8601String(),
                ];
            }

            $file = $campi[self::CAMPO_CERTIFICATO] ?? null;
            if ($file instanceof UploadedFile) {
                // Foto dal telefono: ridotta e senza EXIF (i PDF restano intatti)
                RiduciImmagine::applica($file);
                $nome = NomeFileSicuro::per($file, 'certificato-', self::ESTENSIONI_CERTIFICATO, 'pdf');
                $percorso = $disco->putFileAs($cartella, $file, $nome);
                if ($percorso === false) {
                    throw new RuntimeException('Certificato non salvato.');
                }

                $allegati['certificato'] = [
                    'percorso' => $percorso,
                    'nome_file' => mb_substr($file->getClientOriginalName(), 0, 255) ?: $nome,
                    'sottotipo' => $campi[self::CAMPO_SOTTOTIPO] ?? null,
                    'data_rilascio' => $campi[self::CAMPO_RILASCIO] ?? null,
                    'data_scadenza' => $campi[self::CAMPO_SCADENZA] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $this->pulisci($cartella);

            throw $e;
        }

        return isset($allegati['firma']) || isset($allegati['certificato']) ? $allegati : null;
    }

    /**
     * Documenti e firma del socio dai file parcheggiati. Va chiamato dentro
     * la transazione che crea o aggiorna il socio: con il rollback i file
     * copiati vengono cancellati, con il commit si svuota il parcheggio.
     *
     * @param  array<string, mixed>  $allegati  da parcheggia()
     */
    public function registra(Socio $socio, array $allegati, string $origine): void
    {
        $disco = Storage::disk('local');
        $descrizione = 'Caricato dal '.(self::ORIGINI[$origine] ?? 'modulo pubblico').'.';

        $certificato = $allegati['certificato'] ?? null;
        if (is_array($certificato) && $disco->exists((string) $certificato['percorso'])) {
            $documento = $this->documento($socio, [
                'nome_file' => $certificato['nome_file'],
                'descrizione' => $descrizione,
                'tipo_documento' => DocumentoSocio::TIPO_CERTIFICATO_MEDICO,
                'sottotipo' => $certificato['sottotipo'],
                'data_rilascio' => $certificato['data_rilascio'],
                'data_scadenza' => $certificato['data_scadenza'],
            ], (string) $certificato['percorso']);
        }

        $firma = $allegati['firma'] ?? null;
        if (is_array($firma) && $disco->exists((string) $firma['percorso'])) {
            $documento = $this->documento($socio, [
                'nome_file' => 'firma-modulo.png',
                'descrizione' => $descrizione,
                'tipo_documento' => DocumentoSocio::TIPO_FIRMA_MODULO,
            ], (string) $firma['percorso']);

            FirmaModulo::create([
                'associazione_id' => $socio->associazione_id,
                'socio_id' => $socio->id,
                'documento_socio_id' => $documento->id,
                'firmatario_nome' => $firma['firmatario_nome'] !== '' ? $firma['firmatario_nome'] : $socio->nome.' '.$socio->cognome,
                'in_qualita_di' => $firma['in_qualita_di'],
                'origine' => $origine,
                'ip' => $firma['ip'],
                'user_agent' => $firma['user_agent'],
                'testo_hash' => $firma['testo_hash'],
                'firmata_at' => Carbon::parse((string) $firma['firmata_at']),
            ]);
        }

        $cartella = $allegati['cartella'] ?? null;
        if (is_string($cartella) && $cartella !== '') {
            // Fuori da una transazione parte subito
            DB::afterCommit(fn () => $this->pulisci($cartella));
        }
    }

    /** Svuota una cartella di parcheggio (nessun errore se non esiste). */
    public function pulisci(string $cartella): void
    {
        Storage::disk('local')->deleteDirectory($cartella);
    }

    /**
     * PNG della firma ricodificato da GD (niente chunk o dati estranei), o
     * null se il data URL non è un PNG valido entro i limiti.
     */
    public function ricodificaFirma(string $dataUrl): ?string
    {
        if (! str_starts_with($dataUrl, self::PREFISSO_FIRMA) || strlen($dataUrl) > self::FIRMA_LUNGHEZZA_MASSIMA) {
            return null;
        }

        $byte = base64_decode(substr($dataUrl, strlen(self::PREFISSO_FIRMA)), true);
        if ($byte === false || $byte === '' || strlen($byte) > self::FIRMA_BYTE_MASSIMI) {
            return null;
        }

        // Dimensioni lette dall'intestazione prima di decodificare: GD
        // allocherebbe 4 byte per pixel anche per un PNG minuscolo
        $info = @getimagesizefromstring($byte);
        if ($info === false || $info[2] !== IMAGETYPE_PNG
            || $info[0] < 1 || $info[1] < 1
            || $info[0] > self::FIRMA_LARGHEZZA_MASSIMA || $info[1] > self::FIRMA_ALTEZZA_MASSIMA
            || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        $immagine = @imagecreatefromstring($byte);
        if ($immagine === false) {
            return null;
        }

        try {
            imagealphablending($immagine, false);
            imagesavealpha($immagine, true);
            ob_start();
            $scritto = imagepng($immagine, null, 9);
            $png = (string) ob_get_clean();
        } finally {
            imagedestroy($immagine);
        }

        return $scritto && $png !== '' ? $png : null;
    }

    /**
     * Impronta SHA-256 del testo sottoscritto: la dichiarazione mostrata
     * sopra la firma e i dati del modulo (senza allegati né token).
     *
     * @param  array<string, mixed>  $datiModulo
     */
    public function impronta(Associazione $associazione, array $datiModulo): string
    {
        unset($datiModulo['renewal_token'], $datiModulo['_token']);
        $datiModulo = array_diff_key($datiModulo, array_flip(self::CAMPI));
        self::ordina($datiModulo);

        // JSON_THROW_ON_ERROR: con un valore non serializzabile (es. byte non
        // UTF-8) json_encode darebbe false e l'impronta coprirebbe la sola
        // dichiarazione, senza i dati firmati. Meglio rifiutare la firma
        return hash('sha256', $this->testoFirma($associazione)."\n".json_encode($datiModulo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $dati
     */
    private static function ordina(array &$dati): void
    {
        ksort($dati);
        foreach ($dati as &$valore) {
            if (is_array($valore)) {
                self::ordina($valore);
            }
        }
    }

    /**
     * Documento del socio "da verificare" con il file preso dal parcheggio
     * (copiato: il parcheggio resta fino al commit).
     *
     * @param  array<string, mixed>  $attributi
     */
    private function documento(Socio $socio, array $attributi, string $percorso): DocumentoSocio
    {
        $documento = DocumentoSocio::create($attributi + [
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'percorso_file' => '',
            'caricato_da' => null,
            // Esplicito: caricato da fuori, nessuno lo ha ancora verificato
            'verificato_at' => null,
            'verificato_da' => null,
        ]);

        $media = $documento->addMediaFromDisk($percorso, 'local')
            ->preservingOriginal()
            ->usingFileName(basename($percorso))
            ->toMediaCollection(DocumentoSocio::COLLEZIONE_FILE);

        $percorsoMedia = $media->getPathRelativeToRoot();
        // Con il rollback la riga sparisce ma il file resterebbe su disco
        DB::afterRollBack(fn () => Storage::disk('local')->deleteDirectory(dirname($percorsoMedia)));

        $documento->forceFill(['percorso_file' => $percorsoMedia])->save();

        return $documento;
    }
}
