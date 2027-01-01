<?php

namespace App\Services\Soci;

use App\Services\Iscrizioni\FormIscrizioneService;
use App\Support\OraItaliana;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use robertogallea\LaravelCodiceFiscale\CityCodeDecoders\CityDecoderInterface;
use robertogallea\LaravelCodiceFiscale\CodiceFiscaleConfig;
use robertogallea\LaravelCodiceFiscale\CodiceFiscaleGenerator;

/**
 * Codice fiscale dai dati anagrafici (#211), per il pannello e per il modulo
 * pubblico. Le lettere e il carattere di controllo (DM 23 dicembre 1976) sono
 * della libreria robertogallea/laravel-codicefiscale; qui si preparano i dati:
 * le lettere accentate, che la libreria butterebbe via, e il codice del luogo
 * alla data di nascita.
 *
 * È una proposta: per omocodia il codice vero può essere diverso. Non salva,
 * non registra e non guarda i soci: non può dire se una persona c'è già.
 */
class CalcoloCodiceFiscale
{
    public const MANCANO = 'mancano';

    /** Campi che servono; la provincia solo se il nome del luogo non basta. */
    private const NECESSARI = ['nome', 'cognome', 'data_nascita', 'sesso', 'luogo_nascita'];

    public function __construct(
        private readonly LuoghiNascita $luoghi,
        private readonly CodiceFiscaleDecoder $decoder,
    ) {}

    /**
     * @param  array<string, string>  $dati  NECESSARI più provincia_nascita
     * @return array{codice: ?string, motivo: ?string, messaggio: string}
     */
    public function calcola(array $dati): array
    {
        $data = self::data($dati['data_nascita'] ?? '');
        $presenti = [
            'nome' => self::lettere($dati['nome'] ?? '') !== '',
            'cognome' => self::lettere($dati['cognome'] ?? '') !== '',
            'data_nascita' => $data !== null,
            'sesso' => in_array($dati['sesso'] ?? '', ['M', 'F'], true),
            'luogo_nascita' => trim($dati['luogo_nascita'] ?? '') !== '',
        ];
        $mancanti = array_filter(self::NECESSARI, fn (string $campo) => ! $presenti[$campo]);

        if ($data === null || $mancanti !== []) {
            return self::senzaCodice(self::MANCANO, __('Per calcolarlo servono ancora: :campi.', ['campi' => self::etichette($mancanti)]));
        }

        $luogo = $this->luoghi->trova($dati['luogo_nascita'], $dati['provincia_nascita'] ?? '', $data->toDateString());

        if ($luogo['codice'] === null) {
            return self::senzaCodice($luogo['motivo'], match ($luogo['motivo']) {
                LuoghiNascita::AMBIGUO => __('Ci sono più luoghi con questo nome: scrivi anche la provincia, per esempio «Castro (BG)». Per l\'estero è EE.'),
                LuoghiNascita::ALTRA_DATA => __('Alla data di nascita questo luogo non esisteva o si chiamava in un altro modo: scrivi quello che c\'è sui documenti o, per l\'estero, lo Stato di oggi.'),
                LuoghiNascita::ALTRA_PROVINCIA => __('La provincia non corrisponde al luogo di nascita.'),
                default => __('Luogo di nascita non riconosciuto: scrivi il nome intero del comune o, per chi è nato all\'estero, lo Stato di oggi.'),
            });
        }

        return [
            'codice' => self::genera($dati['cognome'], $dati['nome'], $data, $dati['sesso'], $luogo['codice']),
            'motivo' => null,
            'messaggio' => __('Codice proposto dai dati: confrontalo con la tessera sanitaria, è quella che vale.'),
        ];
    }

    /**
     * Esito di un codice scritto a mano: valido, e coerente con i dati presenti.
     * Null se non è ancora di 16 caratteri.
     *
     * @param  array<string, string>  $dati
     * @return array{esito: 'non_valido'|'diverso'|'coerente', messaggio: string}|null
     */
    public function controlla(string $codiceFiscale, array $dati): ?array
    {
        if (mb_strlen(trim($codiceFiscale)) !== 16) {
            return null;
        }

        if ($this->decoder->decodifica($codiceFiscale) === null) {
            return ['esito' => 'non_valido', 'messaggio' => __('Il codice fiscale non è valido: ricontrollalo.')];
        }

        $diversi = $this->decoder->campiDiversi($dati, $codiceFiscale);

        return $diversi === []
            ? ['esito' => 'coerente', 'messaggio' => __('Codice fiscale valido e coerente con i dati scritti.')]
            : ['esito' => 'diverso', 'messaggio' => __('Il codice fiscale non coincide con: :campi. Se è giusto puoi continuare.', ['campi' => self::etichette($diversi)])];
    }

    /** Le tre lettere del cognome nel codice; vuote se manca il dato. */
    public static function lettereCognome(string $cognome): string
    {
        return self::lettere($cognome) === '' ? '' : substr(self::genera($cognome, 'X', Carbon::create(2000), 'M', 'H501'), 0, 3);
    }

    /** Le tre lettere del nome nel codice; vuote se manca il dato. */
    public static function lettereNome(string $nome): string
    {
        return self::lettere($nome) === '' ? '' : substr(self::genera('X', $nome, Carbon::create(2000), 'M', 'H501'), 3, 3);
    }

    private static function genera(string $cognome, string $nome, Carbon $data, string $sesso, string $codiceCatastale): string
    {
        // La libreria cerca il codice nel suo elenco, che non ha i comuni più nuovi: le si dà il nostro
        $elenco = new class implements CityDecoderInterface
        {
            /** @return array<string, array{nome: string, provincia: ?string, stato: string}> */
            public static function getList(): array
            {
                return CodiceFiscaleDecoder::catastali();
            }
        };

        $generatore = new CodiceFiscaleGenerator($elenco, new CodiceFiscaleConfig);
        $generatore->__set('cognome', self::lettere($cognome));
        $generatore->__set('nome', self::lettere($nome));
        $generatore->__set('data', $data);
        $generatore->__set('sesso', config($sesso === 'M' ? 'codicefiscale.labels.male' : 'codicefiscale.labels.female'));
        $generatore->__set('comune', $codiceCatastale);

        return $generatore->calcola();
    }

    /** Solo lettere senza accenti: D'Alì => DAli, De Rossi => DeRossi. */
    private static function lettere(string $testo): string
    {
        return (string) preg_replace('/[^A-Za-z]+/', '', Str::ascii($testo));
    }

    private static function data(string $valore): ?Carbon
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $valore, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        $data = Carbon::createStrict((int) $m[1], (int) $m[2], (int) $m[3]);

        return $data->year < 1900 || $data->gt(OraItaliana::oggi()) ? null : $data;
    }

    /** @param  array<string>  $campi */
    private static function etichette(array $campi): string
    {
        return collect($campi)
            ->map(fn (string $campo) => __(FormIscrizioneService::LABELS[$campo] ?? ucfirst($campo)))
            ->implode(', ');
    }

    /** @return array{codice: null, motivo: ?string, messaggio: string} */
    private static function senzaCodice(?string $motivo, string $messaggio): array
    {
        return ['codice' => null, 'motivo' => $motivo, 'messaggio' => $messaggio];
    }
}
