<?php

namespace App\Services\Iscrizioni;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\IscrizioneDaConfermare;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Utente;
use App\Settings\ModuliSettings;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\RiduciImmagine;
use Closure;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Certificato medico e firma tracciata a schermo nel modulo di iscrizione
 * del sito /a/{slug}/iscriviti (issue #104), secondo le impostazioni
 * certificato_iscrizione e firma_iscrizione di ModuliSettings.
 *
 * - regole(): campi e validazione; con "no" nessuna regola, il modulo resta
 *   quello di prima.
 * - separa(): toglie i campi degli allegati dai dati del modulo, che non
 *   devono mai finire in dati_form (né il file né il data URL della firma).
 * - parcheggia(): firma ricodificata con GD (niente chunk estranei) e
 *   certificato con nome casuale, sul disco privato local in
 *   iscrizioni/{associazione}/{cartella casuale}. La cartella resta quella
 *   della richiesta: per gli ospiti finché non confermano l'email.
 * - registraCertificato(): all'approvazione il certificato diventa un
 *   documento del socio con tipo e scadenza; la firma resta con la richiesta.
 * - elimina(): cancella i file di una richiesta (rifiuto, cancellazione
 *   dell'account, eliminazione definitiva del socio).
 */
class AllegatiIscrizione
{
    public const DISCO = 'local';

    public const CARTELLA = 'iscrizioni';

    public const CAMPO_CERTIFICATO = 'certificato';

    public const CAMPO_CERTIFICATO_TIPO = 'certificato_tipo';

    public const CAMPO_CERTIFICATO_SCADENZA = 'certificato_scadenza';

    public const CAMPO_FIRMA = 'firma';

    /** Campi degli allegati: mai in dati_form. */
    public const CAMPI = [
        self::CAMPO_CERTIFICATO,
        self::CAMPO_CERTIFICATO_TIPO,
        self::CAMPO_CERTIFICATO_SCADENZA,
        self::CAMPO_FIRMA,
    ];

    /** Peso massimo del certificato in KB, come i documenti del socio caricati dalla segreteria. */
    public const CERTIFICATO_KB_MASSIMI = 10240;

    public const ESTENSIONI_CERTIFICATO = ['pdf', 'jpg', 'jpeg', 'png'];

    public const MIME_CERTIFICATO = ['application/pdf', 'image/jpeg', 'image/png'];

    private const PREFISSO_FIRMA = 'data:image/png;base64,';

    /** Peso massimo del PNG della firma, decodificato. */
    public const FIRMA_BYTE_MASSIMI = 200 * 1024;

    /** Dimensioni massime della firma in pixel (il canvas è al massimo il doppio della larghezza del modulo). */
    public const FIRMA_LARGHEZZA_MASSIMA = 2400;

    public const FIRMA_ALTEZZA_MASSIMA = 1200;

    /** Lunghezza massima del data URL: prefisso (22) più il base64 del peso massimo (4 * ceil(204800 / 3)). */
    public const FIRMA_LUNGHEZZA_MASSIMA = 273_090;

    /**
     * Campi da mostrare nel modulo.
     *
     * @return array{certificato: string, firma: string}
     */
    public function modalita(Associazione $associazione): array
    {
        $moduli = $associazione->moduli();

        return ['certificato' => $moduli->certificato_iscrizione, 'firma' => $moduli->firma_iscrizione];
    }

    /** Il modulo raccoglie almeno un allegato (va inviato come multipart). */
    public function attivi(Associazione $associazione): bool
    {
        return in_array(true, array_map(fn (string $m) => $m !== ModuliSettings::ALLEGATO_NO, $this->modalita($associazione)), true);
    }

    /**
     * Regole di validazione dei campi mostrati (nessuna con entrambe le opzioni su "no").
     *
     * @return array<string, list<mixed>>
     */
    public function regole(Associazione $associazione): array
    {
        $modalita = $this->modalita($associazione);
        $regole = [];

        if ($modalita['certificato'] !== ModuliSettings::ALLEGATO_NO) {
            $obbligatorio = $modalita['certificato'] === ModuliSettings::ALLEGATO_OBBLIGATORIO;
            $regole[self::CAMPO_CERTIFICATO] = [
                $obbligatorio ? 'required' : 'nullable',
                'file',
                'max:'.self::CERTIFICATO_KB_MASSIMI,
                'mimes:'.implode(',', self::ESTENSIONI_CERTIFICATO),
                'mimetypes:'.implode(',', self::MIME_CERTIFICATO),
                // Oltre questa soglia RiduciImmagine non decodifica la foto:
                // resterebbe com'è, grande e con l'EXIF (GPS compreso)
                function (string $attributo, mixed $valore, Closure $fallisci): void {
                    if (self::fotoTroppoGrande($valore)) {
                        $fallisci('La foto del certificato medico ha troppi pixel: fotografalo con una risoluzione più bassa o caricalo in PDF.');
                    }
                },
            ];
            $regole[self::CAMPO_CERTIFICATO_TIPO] = ['required_with:'.self::CAMPO_CERTIFICATO, 'nullable', Rule::in(DocumentoSocio::TIPI_CERTIFICATO_MEDICO)];
            $regole[self::CAMPO_CERTIFICATO_SCADENZA] = ['required_with:'.self::CAMPO_CERTIFICATO, 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'];
        }

        if ($modalita['firma'] !== ModuliSettings::ALLEGATO_NO) {
            $regole[self::CAMPO_FIRMA] = [
                'bail',
                'required',
                'string',
                'max:'.self::FIRMA_LUNGHEZZA_MASSIMA,
                function (string $attributo, mixed $valore, Closure $fallisci): void {
                    if (! is_string($valore) || $this->ricodificaFirma($valore) === null) {
                        $fallisci('La firma non è valida: cancellala e firma di nuovo nel riquadro.');
                    }
                },
            ];
        }

        return $regole;
    }

    /**
     * @return array<string, string>
     */
    public function attributi(): array
    {
        return [
            self::CAMPO_CERTIFICATO => 'certificato medico',
            self::CAMPO_CERTIFICATO_TIPO => 'tipo di certificato',
            self::CAMPO_CERTIFICATO_SCADENZA => 'scadenza del certificato',
            self::CAMPO_FIRMA => 'firma',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messaggi(): array
    {
        return [
            self::CAMPO_CERTIFICATO.'.required' => 'Carica il certificato medico.',
            self::CAMPO_CERTIFICATO.'.uploaded' => 'Il certificato medico non è stato caricato: riprova con un file più leggero.',
            self::CAMPO_CERTIFICATO.'.max' => 'Il certificato medico non può superare 10 MB.',
            self::CAMPO_CERTIFICATO.'.mimes' => 'Il certificato medico deve essere un PDF o una foto JPG o PNG.',
            self::CAMPO_CERTIFICATO.'.mimetypes' => 'Il certificato medico deve essere un PDF o una foto JPG o PNG.',
            self::CAMPO_CERTIFICATO_SCADENZA.'.after_or_equal' => 'Il certificato medico è già scaduto: carica quello in corso di validità.',
            self::CAMPO_FIRMA.'.required' => 'Firma il modulo nel riquadro della firma.',
            self::CAMPO_FIRMA.'.max' => 'La firma è troppo grande: cancellala e firma di nuovo.',
        ];
    }

    /**
     * Dati del modulo e campi degli allegati, separati.
     *
     * @param  array<string, mixed>  $dati
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function separa(array $dati): array
    {
        return [
            array_diff_key($dati, array_flip(self::CAMPI)),
            array_intersect_key($dati, array_flip(self::CAMPI)),
        ];
    }

    /**
     * Salva firma e certificato in una cartella nuova del disco privato e
     * ritorna i dati per la richiesta, o null se non c'è nulla. Se qualcosa
     * va storto la cartella viene svuotata.
     *
     * @param  array<string, mixed>  $campi  campi validati degli allegati (da separa())
     * @return array<string, mixed>|null
     */
    public function parcheggia(Associazione $associazione, array $campi): ?array
    {
        $firma = $campi[self::CAMPO_FIRMA] ?? null;
        $file = $campi[self::CAMPO_CERTIFICATO] ?? null;

        if (! (is_string($firma) && $firma !== '') && ! $file instanceof UploadedFile) {
            return null;
        }

        $disco = Storage::disk(self::DISCO);
        $cartella = self::CARTELLA.'/'.$associazione->id.'/'.bin2hex(random_bytes(16));
        $allegati = ['cartella' => $cartella];

        try {
            if (is_string($firma) && $firma !== '') {
                $png = $this->ricodificaFirma($firma) ?? throw new RuntimeException('Firma non valida.');
                $percorso = $cartella.'/firma.png';
                // Il disco local non lancia eccezioni (throw=false)
                if ($disco->put($percorso, $png) !== true) {
                    throw new RuntimeException('Firma non salvata.');
                }

                $allegati['firma'] = ['percorso' => $percorso, 'firmata_at' => now()->toIso8601String()];
            }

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
                    'tipo' => $campi[self::CAMPO_CERTIFICATO_TIPO] ?? DocumentoSocio::TIPI_CERTIFICATO_MEDICO[0],
                    'scadenza' => $campi[self::CAMPO_CERTIFICATO_SCADENZA] ?? null,
                ];
            }
        } catch (Throwable $e) {
            $this->pulisci($allegati);

            throw $e;
        }

        return $allegati;
    }

    /**
     * Colonne della richiesta per gli allegati parcheggiati.
     *
     * @param  array<string, mixed>|null  $allegati  da parcheggia()
     * @return array<string, mixed>
     */
    public function attributiRichiesta(?array $allegati): array
    {
        $certificato = is_array($allegati['certificato'] ?? null) ? $allegati['certificato'] : null;
        $firma = is_array($allegati['firma'] ?? null) ? $allegati['firma'] : null;

        return array_filter([
            'certificato_percorso' => $certificato['percorso'] ?? null,
            'certificato_nome_file' => $certificato['nome_file'] ?? null,
            'certificato_tipo' => $certificato['tipo'] ?? null,
            'certificato_scadenza' => $certificato['scadenza'] ?? null,
            'firma_percorso' => $firma['percorso'] ?? null,
            'firmata_at' => isset($firma['firmata_at']) ? Carbon::parse((string) $firma['firmata_at']) : null,
        ], fn ($valore) => $valore !== null);
    }

    /** Svuota la cartella di parcheggio (nessun errore se non esiste). */
    public function pulisci(?array $allegati): void
    {
        $cartella = $allegati['cartella'] ?? null;

        if (is_string($cartella) && self::nellaCartella($cartella)) {
            Storage::disk(self::DISCO)->deleteDirectory($cartella);
        }
    }

    /**
     * File di un'iscrizione di un ospite mai confermata (scaduta o sostituita).
     */
    public function pulisciDaConfermare(IscrizioneDaConfermare $pendente): void
    {
        $this->pulisci(is_array($pendente->allegati) ? $pendente->allegati : null);
    }

    /**
     * Il certificato di una richiesta approvata diventa un documento del
     * socio con tipo e scadenza indicati da chi si è iscritto. Va chiamato
     * dentro la transazione: con il rollback il file copiato viene
     * cancellato, con il commit sparisce quello della richiesta.
     *
     * Null se la richiesta non ha un certificato. Se il file manca o la
     * copia non riesce lancia IscrizioneException: il chiamante annulla la
     * transazione e il certificato della richiesta resta dov'è.
     *
     * @throws IscrizioneException
     */
    public function registraCertificato(RichiestaIscrizione $richiesta, Socio $socio, ?Utente $utente): ?DocumentoSocio
    {
        $percorso = $richiesta->certificato_percorso;
        $disco = Storage::disk(self::DISCO);

        if (blank($percorso)) {
            return null;
        }

        if (! $disco->exists($percorso)) {
            throw IscrizioneException::certificatoMancante();
        }

        $documento = DocumentoSocio::create([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'nome_file' => $richiesta->certificato_nome_file ?: basename($percorso),
            'percorso_file' => '',
            'descrizione' => 'Caricato con la richiesta di iscrizione del '.$richiesta->created_at?->format('d/m/Y')
                .($utente !== null ? ', controllato da '.trim($utente->nome.' '.$utente->cognome) : '').'.',
            'tipo_documento' => in_array($richiesta->certificato_tipo, DocumentoSocio::TIPI_CERTIFICATO_MEDICO, true)
                ? $richiesta->certificato_tipo
                : DocumentoSocio::TIPI_CERTIFICATO_MEDICO[0],
            'data_scadenza' => $richiesta->certificato_scadenza,
            'caricato_da' => $utente?->id,
        ]);

        $media = $documento->addMediaFromDisk($percorso, self::DISCO)
            ->preservingOriginal()
            ->usingFileName(basename($percorso))
            ->toMediaCollection(DocumentoSocio::COLLEZIONE_FILE);

        $percorsoMedia = $media->getPathRelativeToRoot();
        // Con il rollback la riga sparisce ma il file copiato resterebbe su disco
        DB::afterRollBack(fn () => Storage::disk(self::DISCO)->deleteDirectory(dirname($percorsoMedia)));

        // Il disco local non lancia eccezioni (throw=false) e medialibrary,
        // copiando sullo stesso disco, ignora l'esito: l'originale si
        // cancella solo se la copia c'è ed è intera
        if (! $disco->exists($percorsoMedia) || $disco->size($percorsoMedia) !== $disco->size($percorso)) {
            throw IscrizioneException::certificatoNonCopiato();
        }

        DB::afterCommit(fn () => Storage::disk(self::DISCO)->delete($percorso));

        $documento->forceFill(['percorso_file' => $percorsoMedia])->save();

        $richiesta->forceFill([
            'certificato_percorso' => null,
            'certificato_documento_id' => $documento->id,
        ])->save();

        return $documento;
    }

    /**
     * Cancella certificato e firma di una richiesta (i file dopo il commit)
     * e ne azzera i riferimenti. Il certificato già registrato tra i
     * documenti del socio non si tocca: segue il socio.
     */
    public function elimina(RichiestaIscrizione $richiesta): void
    {
        $percorsi = array_values(array_filter(
            [$richiesta->certificato_percorso, $richiesta->firma_percorso],
            fn ($p) => is_string($p) && $p !== '',
        ));

        if ($percorsi === []) {
            return;
        }

        $richiesta->forceFill([
            'certificato_percorso' => null,
            'certificato_nome_file' => null,
            'certificato_tipo' => null,
            'certificato_scadenza' => null,
            'firma_percorso' => null,
            'firmata_at' => null,
        ]);

        if ($richiesta->exists) {
            $richiesta->save();
        }

        // Fuori da una transazione parte subito
        DB::afterCommit(function () use ($percorsi): void {
            $disco = Storage::disk(self::DISCO);
            foreach ($percorsi as $percorso) {
                if (! self::nellaCartella($percorso)) {
                    continue;
                }
                $disco->delete($percorso);
                $cartella = dirname($percorso);
                if (self::nellaCartella($cartella) && $disco->files($cartella) === [] && $disco->directories($cartella) === []) {
                    $disco->deleteDirectory($cartella);
                }
            }
        });
    }

    /**
     * PNG della firma ricodificato da GD (niente chunk o dati estranei), o
     * null se il data URL non è un PNG valido entro i limiti o è vuoto.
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
     * La firma contiene almeno un pixel visibile e non bianco? Un canvas
     * mai toccato dà un PNG valido ma trasparente. Si campiona un pixel su
     * due: i tratti del canvas sono larghi almeno 2 pixel.
     */
    private static function haTratti(GdImage $immagine): bool
    {
        $larghezza = imagesx($immagine);
        $altezza = imagesy($immagine);
        $truecolor = imageistruecolor($immagine);

        for ($y = 0; $y < $altezza; $y += 2) {
            for ($x = 0; $x < $larghezza; $x += 2) {
                $indice = imagecolorat($immagine, $x, $y);
                $colore = $truecolor
                    ? ['alpha' => ($indice >> 24) & 0x7F, 'red' => ($indice >> 16) & 0xFF, 'green' => ($indice >> 8) & 0xFF, 'blue' => $indice & 0xFF]
                    : imagecolorsforindex($immagine, $indice);

                // alpha 127 = trasparente; bianco quasi puro = sfondo
                if ($colore['alpha'] < 100 && min($colore['red'], $colore['green'], $colore['blue']) < 200) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Foto oltre i pixel che RiduciImmagine decodifica (i PDF non contano). */
    private static function fotoTroppoGrande(mixed $file): bool
    {
        $percorso = $file instanceof UploadedFile ? $file->getRealPath() : false;
        $info = is_string($percorso) ? @getimagesize($percorso) : false;

        return $info !== false && $info[0] * $info[1] > RiduciImmagine::PIXEL_MASSIMI;
    }

    /** Il percorso sta sotto iscrizioni/ (mai cancellare fuori da lì). */
    private static function nellaCartella(string $percorso): bool
    {
        return str_starts_with($percorso, self::CARTELLA.'/') && ! str_contains($percorso, '..');
    }
}
