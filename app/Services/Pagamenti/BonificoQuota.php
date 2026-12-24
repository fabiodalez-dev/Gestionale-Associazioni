<?php

namespace App\Services\Pagamenti;

use App\Models\Associazione;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Rules\Iban;
use App\Settings\BonificoSettings;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Str;

/**
 * Come pagare una quota con bonifico: coordinate, causale con il codice
 * della quota (AbbinamentoBanca lo riconosce) e QR nello standard europeo
 * dei bonifici (EPC069-12), che le app bancarie abilitate sanno leggere.
 *
 * @phpstan-type Coordinate array{iban: string, intestatario: string, importo: float, causale: string}
 */
class BonificoQuota
{
    /**
     * Null se il bonifico non è attivo, l'IBAN non è valido, la quota è
     * pagata o a zero o gli importi non sono in euro.
     *
     * @return Coordinate|null
     */
    public function coordinate(Quota $quota): ?array
    {
        $associazione = Associazione::query()->find($quota->associazione_id);
        if ($associazione === null) {
            return null;
        }
        $bonifico = $associazione->impostazioni(BonificoSettings::class);
        if (! $bonifico->attivo || ! Iban::valido($bonifico->iban)
            || $quota->isPagata() || (float) $quota->importo <= 0
            || strtoupper((string) (PaymentGatewaySetting::forTenant($associazione->id)->valuta ?? 'EUR')) !== 'EUR') {
            return null;
        }
        $socio = $quota->socio()->withoutGlobalScopes()->first();

        return [
            'iban' => $bonifico->iban,
            'intestatario' => mb_substr($bonifico->intestatario !== '' ? $bonifico->intestatario : (string) $associazione->nome, 0, 70),
            'importo' => (float) $quota->importo,
            // Il codice per primo: le banche possono troncare la causale
            'causale' => Str::limit(trim($quota->codicePagamento().' '.($quota->isAssociativa() ? 'Quota '.$quota->anno : $quota->tipo).' '.$socio?->cognome.' '.$socio?->nome), 135, ''),
        ];
    }

    /** Una riga di testo per email e lettere, vuota se il bonifico non è disponibile. */
    public function testo(Quota $quota): string
    {
        $c = $this->coordinate($quota);

        return $c === null ? '' : "Bonifico a {$c['intestatario']}, IBAN ".self::leggibile($c['iban']).", causale: {$c['causale']}";
    }

    public static function leggibile(string $iban): string
    {
        return trim(chunk_split($iban, 4, ' '));
    }

    /** @param Coordinate $coordinate */
    public function contenutoQr(array $coordinate): string
    {
        $riga = fn (string $testo): string => trim((string) preg_replace('/\s+/u', ' ', $testo));

        // Versione 002: il BIC non serve. Righe vuote: BIC, scopo, causale strutturata
        return implode("\n", ['BCD', '002', '1', 'SCT', '', $riga($coordinate['intestatario']), $coordinate['iban'],
            'EUR'.number_format($coordinate['importo'], 2, '.', ''), '', '', $riga($coordinate['causale'])]);
    }

    /** @param Coordinate $coordinate */
    public function qr(array $coordinate): string
    {
        return (new QRCode(new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'eccLevel' => EccLevel::M,
            'outputBase64' => true,
            'addQuietzone' => true,
            'svgUseFillAttributes' => true,
        ])))->render($this->contenutoQr($coordinate));
    }
}
