<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\FirmaModulo;
use App\Models\Socio;
use App\Services\Iscrizioni\IscrizioneException;
use App\Settings\AsdSettings;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\RiduciImmagine;
use App\Support\OraItaliana;
use Closure;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
 *
 * Fase 8: chi non può usare il riquadro (solo tastiera, lettori di
 * schermo) firma scrivendo il nome e spuntando la conferma: l'immagine
 * della firma la compone il server dal nome (modalità "digitata"). Nel
 * modulo di iscrizione dal sito ogni familiare (FormIscrizioneService) può
 * avere il suo certificato: i campi stanno in familiari.N.* e i file in
 * una sottocartella del parcheggio.
 */
class AllegatiIscrizione
{
    public const CAMPO_FIRMA = 'firma_png';

    public const CAMPO_FIRMATARIO = 'firma_nome';

    /** Firma da tastiera: nome scritto in CAMPO_FIRMATARIO e conferma spuntata (fase 8). */
    public const CAMPO_DIGITATA = 'firma_digitata';

    public const CAMPO_QUALITA = 'firma_in_qualita_di';

    public const CAMPO_CERTIFICATO = 'certificato_file';

    public const CAMPO_SOTTOTIPO = 'certificato_sottotipo';

    public const CAMPO_RILASCIO = 'certificato_rilascio';

    public const CAMPO_SCADENZA = 'certificato_scadenza';

    /** Campi del certificato, gli unici che un familiare compila (fase 8). */
    public const CAMPI_CERTIFICATO = [
        self::CAMPO_CERTIFICATO,
        self::CAMPO_SOTTOTIPO,
        self::CAMPO_RILASCIO,
        self::CAMPO_SCADENZA,
    ];

    /** Campi degli allegati: mai in dati_form. */
    public const CAMPI = [
        self::CAMPO_FIRMA,
        self::CAMPO_FIRMATARIO,
        self::CAMPO_DIGITATA,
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
                // Obbligatoria: disegnata nel riquadro oppure scritta da tastiera
                // Il modulo invia sempre firma_png, vuoto (null) se si firma da
                // tastiera: nullable dopo required_without lo lascia passare
                ...($modalita['firma'] === AsdSettings::MODULO_OBBLIGATORIA ? ['required_without:'.self::CAMPO_DIGITATA] : []),
                'nullable',
                'string',
                'max:'.self::FIRMA_LUNGHEZZA_MASSIMA,
                function (string $attributo, mixed $valore, Closure $fallisci): void {
                    if (! is_string($valore) || $this->ricodificaFirma($valore) === null) {
                        $fallisci(__('La firma è vuota o non è valida: cancellala e firma di nuovo nel riquadro.'));
                    }
                },
            ];
            $regole[self::CAMPO_DIGITATA] = ['nullable', 'in:1'];
            $regole[self::CAMPO_FIRMATARIO] = ['required_with:'.self::CAMPO_FIRMA.','.self::CAMPO_DIGITATA, 'nullable', 'string', 'max:150'];
            $regole[self::CAMPO_QUALITA] = ['required_with:'.self::CAMPO_FIRMA.','.self::CAMPO_DIGITATA, 'nullable', Rule::in(array_keys(FirmaModulo::IN_QUALITA_DI))];
        }

        if ($modalita['certificato'] !== AsdSettings::MODULO_NO) {
            $regole[self::CAMPO_CERTIFICATO] = [
                $modalita['certificato'] === AsdSettings::MODULO_OBBLIGATORIA ? 'required' : 'nullable',
                'file',
                'max:'.self::CERTIFICATO_KB_MASSIMI,
                'mimes:'.implode(',', self::ESTENSIONI_CERTIFICATO),
                'mimetypes:'.implode(',', self::MIME_CERTIFICATO),
                // Un'immagine oltre il limite non si ricodifica e resterebbe con
                // l'EXIF: si chiede una foto più piccola (i PDF non c'entrano)
                function (string $attributo, mixed $valore, Closure $fallisci): void {
                    if ($valore instanceof UploadedFile && RiduciImmagine::oltreIlLimite($valore)) {
                        $fallisci(__('La foto del certificato è troppo grande: scattala con una risoluzione più bassa o caricala in PDF.'));
                    }
                },
            ];
            $regole[self::CAMPO_SOTTOTIPO] = ['required_with:'.self::CAMPO_CERTIFICATO, 'nullable', Rule::in(array_keys(DocumentoSocio::SOTTOTIPI_CERTIFICATO))];
            $regole[self::CAMPO_RILASCIO] = ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()];
            $regole[self::CAMPO_SCADENZA] = ['required_with:'.self::CAMPO_CERTIFICATO, 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.OraItaliana::oggi()->toDateString()];
        }

        return $regole;
    }

    /**
     * Regole del certificato di ogni familiare (familiari.*.certificato_file
     * e gli altri campi del certificato), come quelle di chi compila.
     *
     * @return array<string, list<mixed>>
     */
    public function regoleFamiliari(Associazione $associazione): array
    {
        $regole = [];
        foreach ($this->regole($associazione) as $campo => $regola) {
            if (in_array($campo, self::CAMPI_CERTIFICATO, true)) {
                $regole['familiari.*.'.$campo] = array_map(
                    fn (mixed $r): mixed => is_string($r) && str_starts_with($r, 'required_with:') ? 'required_with:familiari.*.'.substr($r, 14) : $r,
                    $regola
                );
            }
        }

        return $regole;
    }

    /**
     * @return array<string, string>
     */
    public function attributi(): array
    {
        return [
            self::CAMPO_FIRMA => __('firma'),
            self::CAMPO_FIRMATARIO => __('nome di chi firma'),
            self::CAMPO_DIGITATA => __('firma da tastiera'),
            self::CAMPO_QUALITA => __('firmo come'),
            self::CAMPO_CERTIFICATO => __('certificato medico'),
            self::CAMPO_SOTTOTIPO => __('tipo di certificato'),
            self::CAMPO_RILASCIO => __('data di rilascio del certificato'),
            self::CAMPO_SCADENZA => __('scadenza del certificato'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messaggi(): array
    {
        return [
            self::CAMPO_FIRMA.'.required' => __('Firma il modulo nel riquadro della firma.'),
            self::CAMPO_FIRMA.'.required_without' => __('Firma il modulo nel riquadro, oppure scrivi il tuo nome e spunta "Firmo scrivendo il mio nome".'),
            self::CAMPO_FIRMATARIO.'.required_with' => __('Scrivi nome e cognome di chi firma.'),
            'familiari.*.'.self::CAMPO_CERTIFICATO.'.required' => __('Carica il certificato medico di ogni familiare.'),
            'familiari.*.'.self::CAMPO_CERTIFICATO.'.max' => __('Il certificato medico non può superare 10 MB.'),
            'familiari.*.'.self::CAMPO_CERTIFICATO.'.mimes' => __('Il certificato medico deve essere un PDF o una foto (JPG, PNG o WebP).'),
            'familiari.*.'.self::CAMPO_CERTIFICATO.'.mimetypes' => __('Il certificato medico deve essere un PDF o una foto (JPG, PNG o WebP).'),
            'familiari.*.'.self::CAMPO_SCADENZA.'.after_or_equal' => __('Il certificato medico di un familiare è già scaduto: carica quello in corso di validità.'),
            self::CAMPO_FIRMA.'.max' => __('La firma è troppo grande: cancellala e firma di nuovo.'),
            self::CAMPO_CERTIFICATO.'.required' => __('Carica il certificato medico.'),
            self::CAMPO_CERTIFICATO.'.max' => __('Il certificato medico non può superare 10 MB.'),
            self::CAMPO_CERTIFICATO.'.mimes' => __('Il certificato medico deve essere un PDF o una foto (JPG, PNG o WebP).'),
            self::CAMPO_CERTIFICATO.'.mimetypes' => __('Il certificato medico deve essere un PDF o una foto (JPG, PNG o WebP).'),
            self::CAMPO_SCADENZA.'.after_or_equal' => __('Il certificato medico è già scaduto: carica quello in corso di validità.'),
            self::CAMPO_RILASCIO.'.before_or_equal' => __('La data di rilascio del certificato non può essere nel futuro.'),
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
        if (blank($allegati[self::CAMPO_FIRMA] ?? null) && blank($allegati[self::CAMPO_DIGITATA] ?? null)
            && ! (($allegati[self::CAMPO_CERTIFICATO] ?? null) instanceof UploadedFile)) {
            $allegati = [];
        }

        $dati = array_diff_key($dati, array_flip(self::CAMPI));

        // Certificati dei familiari (fase 8): fuori dai dati, per indice
        if (isset($dati['familiari']) && is_array($dati['familiari'])) {
            foreach ($dati['familiari'] as $indice => $familiare) {
                if (! is_array($familiare)) {
                    continue;
                }
                $certificato = array_intersect_key($familiare, array_flip(self::CAMPI_CERTIFICATO));
                if (($certificato[self::CAMPO_CERTIFICATO] ?? null) instanceof UploadedFile) {
                    $allegati['familiari'][$indice] = $certificato;
                }
                $dati['familiari'][$indice] = array_diff_key($familiare, array_flip(self::CAMPI));
            }
        }

        return [$dati, $allegati];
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
            $firmatario = trim((string) ($campi[self::CAMPO_FIRMATARIO] ?? ''));
            $disegnata = is_string($firma) && $firma !== '';
            // Firma da tastiera: solo senza disegno, con il nome scritto
            $digitata = ! $disegnata && filled($campi[self::CAMPO_DIGITATA] ?? null) && $firmatario !== '';
            if ($disegnata || $digitata) {
                $png = $disegnata
                    ? ($this->ricodificaFirma($firma) ?? throw new RuntimeException('Firma non valida.'))
                    : $this->firmaDigitata($firmatario);
                $percorso = $cartella.'/firma.png';
                // Il disco local non lancia eccezioni (throw=false): senza
                // questo controllo l'iscrizione finirebbe senza firma
                if ($disco->put($percorso, $png) !== true) {
                    throw new RuntimeException('Firma non salvata.');
                }

                $allegati['firma'] = [
                    'percorso' => $percorso,
                    'firmatario_nome' => mb_substr($firmatario, 0, 150),
                    'in_qualita_di' => (string) ($campi[self::CAMPO_QUALITA] ?? FirmaModulo::IN_QUALITA_INTERESSATO),
                    'modalita' => $disegnata ? FirmaModulo::MODALITA_DISEGNATA : FirmaModulo::MODALITA_DIGITATA,
                    'ip' => $ip !== null ? mb_substr($ip, 0, 45) : null,
                    'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
                    'testo_hash' => $this->impronta($associazione, $datiModulo),
                    'firmata_at' => now()->toIso8601String(),
                ];
            }

            $certificato = $this->parcheggiaCertificato($cartella, $campi);
            if ($certificato !== null) {
                $allegati['certificato'] = $certificato;
            }

            // Certificati dei familiari (fase 8), ognuno nella sua sottocartella
            foreach ((array) ($campi['familiari'] ?? []) as $indice => $campiFamiliare) {
                if (is_array($campiFamiliare)) {
                    $certificatoFamiliare = $this->parcheggiaCertificato($cartella.'/familiare-'.((int) $indice), $campiFamiliare);
                    if ($certificatoFamiliare !== null) {
                        $allegati['familiari'][(int) $indice]['certificato'] = $certificatoFamiliare;
                    }
                }
            }
        } catch (Throwable $e) {
            $this->pulisci($cartella);

            throw $e;
        }

        return isset($allegati['firma']) || isset($allegati['certificato']) || isset($allegati['familiari']) ? $allegati : null;
    }

    /**
     * Certificato dal form nella cartella, o null se non c'è il file.
     *
     * @param  array<string, mixed>  $campi
     * @return array<string, mixed>|null
     */
    private function parcheggiaCertificato(string $cartella, array $campi): ?array
    {
        $file = $campi[self::CAMPO_CERTIFICATO] ?? null;
        if (! $file instanceof UploadedFile) {
            return null;
        }

        // Foto dal telefono: ridotta e senza EXIF (i PDF restano intatti)
        RiduciImmagine::applica($file);
        $nome = NomeFileSicuro::per($file, 'certificato-', self::ESTENSIONI_CERTIFICATO, 'pdf');
        $percorso = Storage::disk('local')->putFileAs($cartella, $file, $nome);
        if ($percorso === false) {
            throw new RuntimeException('Certificato non salvato.');
        }

        return [
            'percorso' => $percorso,
            'nome_file' => mb_substr($file->getClientOriginalName(), 0, 255) ?: $nome,
            'sottotipo' => $campi[self::CAMPO_SOTTOTIPO] ?? null,
            'data_rilascio' => $campi[self::CAMPO_RILASCIO] ?? null,
            'data_scadenza' => $campi[self::CAMPO_SCADENZA] ?? null,
        ];
    }

    /**
     * Immagine della firma scritta da tastiera: il nome in corsivo su fondo
     * trasparente, come una firma disegnata (PNG composto dal server,
     * nessun dato del browser).
     */
    public function firmaDigitata(string $nome): string
    {
        $nome = mb_substr(trim($nome), 0, 150);
        $larghezza = 900;
        $altezza = 200;
        $immagine = imagecreatetruecolor($larghezza, $altezza);
        if ($immagine === false) {
            throw new RuntimeException('Firma non composta.');
        }

        try {
            imagealphablending($immagine, false);
            imagesavealpha($immagine, true);
            $trasparente = (int) imagecolorallocatealpha($immagine, 255, 255, 255, 127);
            imagefilledrectangle($immagine, 0, 0, $larghezza, $altezza, $trasparente);
            imagealphablending($immagine, true);
            $inchiostro = (int) imagecolorallocate($immagine, 17, 17, 17);

            $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSerif-Italic.ttf');
            if (function_exists('imagettftext') && is_file($font)) {
                // Tutto il nome sopra la linea, su più righe se serve
                [$corpo, $righe, $interlinea] = $this->impaginaFirma($nome, $font, $larghezza - 60, (int) ($altezza * 0.78) - 20);
                $base = (int) ($altezza * 0.78) - 12 - (count($righe) - 1) * $interlinea;
                foreach ($righe as $i => $riga) {
                    imagettftext($immagine, $corpo, 0, 30, $base + $i * $interlinea, $inchiostro, $font, $riga);
                }
            } else {
                imagestring($immagine, 5, 30, (int) ($altezza / 2) - 8, $nome, $inchiostro);
            }
            imageline($immagine, 20, (int) ($altezza * 0.78), $larghezza - 20, (int) ($altezza * 0.78), $inchiostro);

            imagealphablending($immagine, false);
            ob_start();
            $scritto = imagepng($immagine, null, 9);
            $png = (string) ob_get_clean();
        } finally {
            imagedestroy($immagine);
        }

        if (! $scritto || $png === '') {
            throw new RuntimeException('Firma non composta.');
        }

        return $png;
    }

    /**
     * Corpo e righe della firma digitata: il corpo più grande con cui tutto
     * il nome sta in $larghezzaUtile x $altezzaUtile pixel, andando a capo
     * tra le parole (dentro una parola solo se da sola non ci sta).
     *
     * @return array{0: int, 1: list<string>, 2: int} corpo, righe, interlinea in pixel
     */
    public function impaginaFirma(string $nome, string $font, int $larghezzaUtile, int $altezzaUtile): array
    {
        $misura = function (int $corpo, string $testo) use ($font): int {
            $riquadro = imagettfbbox($corpo, 0, $font, $testo);

            return $riquadro !== false ? $riquadro[2] - $riquadro[0] : 0;
        };

        $parole = preg_split('/\s+/u', trim($nome), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $risultato = [10, [], 14];
        for ($corpo = 54; $corpo >= 10; $corpo -= 2) {
            $righe = [];
            $corrente = '';
            foreach ($parole as $parola) {
                $prova = $corrente === '' ? $parola : $corrente.' '.$parola;
                if ($misura($corpo, $prova) <= $larghezzaUtile) {
                    $corrente = $prova;

                    continue;
                }
                if ($corrente !== '') {
                    $righe[] = $corrente;
                }
                $corrente = '';
                if ($misura($corpo, $parola) <= $larghezzaUtile) {
                    $corrente = $parola;

                    continue;
                }
                // Parola più lunga della riga: si spezza
                foreach (mb_str_split($parola) as $lettera) {
                    if ($corrente !== '' && $misura($corpo, $corrente.$lettera) > $larghezzaUtile) {
                        $righe[] = $corrente;
                        $corrente = '';
                    }
                    $corrente .= $lettera;
                }
            }
            if ($corrente !== '') {
                $righe[] = $corrente;
            }

            $interlinea = (int) ceil($corpo * 1.6);
            $risultato = [$corpo, $righe, $interlinea];
            if (count($righe) * $interlinea <= $altezzaUtile) {
                break;
            }
        }

        return $risultato;
    }

    /**
     * Documenti e firma del socio dai file parcheggiati. Va chiamato dentro
     * la transazione che crea o aggiorna il socio: con il rollback i file
     * copiati vengono cancellati, con il commit si svuota il parcheggio.
     *
     * @param  array<string, mixed>  $allegati  da parcheggia()
     * @param  ?string  $inQualitaDi  veste di chi firma per questo socio, se
     *                                diversa da quella del modulo (familiari)
     *
     * @throws IscrizioneException se un file parcheggiato manca o non si copia per intero
     */
    public function registra(Socio $socio, array $allegati, string $origine, ?string $inQualitaDi = null): void
    {
        $disco = Storage::disk('local');
        $descrizione = 'Caricato dal '.(self::ORIGINI[$origine] ?? 'modulo pubblico').'.';

        $certificato = $allegati['certificato'] ?? null;
        $firma = $allegati['firma'] ?? null;

        // Un file parcheggiato che manca (cartella pulita, disco cambiato)
        // ferma la registrazione: il socio non nasce senza la firma o il
        // certificato che ha inviato, e chi compila lo sa
        foreach (['certificato' => $certificato, 'firma' => $firma] as $tipo => $allegato) {
            if (is_array($allegato) && ! $disco->exists((string) ($allegato['percorso'] ?? ''))) {
                Log::error('Modulo pubblico: '.$tipo.' parcheggiato non trovato', ['associazione_id' => $socio->associazione_id, 'origine' => $origine]);

                throw IscrizioneException::allegatoNonDisponibile();
            }
        }

        if (is_array($certificato)) {
            $documento = $this->documento($socio, [
                'nome_file' => $certificato['nome_file'],
                'descrizione' => $descrizione,
                'tipo_documento' => DocumentoSocio::TIPO_CERTIFICATO_MEDICO,
                'sottotipo' => $certificato['sottotipo'],
                'data_rilascio' => $certificato['data_rilascio'],
                'data_scadenza' => $certificato['data_scadenza'],
            ], (string) $certificato['percorso']);
        }

        if (is_array($firma)) {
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
                'in_qualita_di' => $inQualitaDi ?? $firma['in_qualita_di'],
                'modalita' => $firma['modalita'] ?? FirmaModulo::MODALITA_DISEGNATA,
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
     * null se il data URL non è un PNG valido entro i limiti o se il
     * riquadro è vuoto (nessun tratto: trasparente o bianco).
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
            // Riquadro vuoto (PNG trasparente o tutto bianco): non è una firma
            if (! self::haTratti($immagine)) {
                return null;
            }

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
     * L'immagine ha almeno un pixel d'inchiostro: abbastanza opaco e non
     * quasi bianco. Si fermano al primo trovato, quindi l'immagine intera si
     * scorre solo per un riquadro vuoto (al massimo 2400x1200 px).
     */
    private static function haTratti(GdImage $immagine): bool
    {
        $larghezza = imagesx($immagine);
        $altezza = imagesy($immagine);
        $truecolor = imageistruecolor($immagine);

        for ($y = 0; $y < $altezza; $y++) {
            for ($x = 0; $x < $larghezza; $x++) {
                $indice = imagecolorat($immagine, $x, $y);
                if ($indice === false) {
                    continue;
                }
                if ($truecolor) {
                    $alpha = ($indice >> 24) & 0x7F;
                    $chiaro = min(($indice >> 16) & 0xFF, ($indice >> 8) & 0xFF, $indice & 0xFF);
                } else {
                    $colore = imagecolorsforindex($immagine, $indice);
                    $alpha = $colore['alpha'];
                    $chiaro = min($colore['red'], $colore['green'], $colore['blue']);
                }

                // Alpha GD: 0 opaco, 127 trasparente
                if ($alpha < 100 && $chiaro < 200) {
                    return true;
                }
            }
        }

        return false;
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

        // Il disco local non lancia eccezioni (throw=false) e medialibrary,
        // copiando sullo stesso disco, non controlla l'esito: senza la copia
        // intera il documento resterebbe senza file
        $disco = Storage::disk('local');
        if (! $disco->exists($percorsoMedia) || $disco->size($percorsoMedia) !== $disco->size($percorso)) {
            Log::error('Modulo pubblico: allegato non copiato tra i documenti del socio', ['associazione_id' => $socio->associazione_id]);

            throw IscrizioneException::allegatoNonDisponibile();
        }

        $documento->forceFill(['percorso_file' => $percorsoMedia])->save();

        return $documento;
    }
}
