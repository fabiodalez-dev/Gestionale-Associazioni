<?php

namespace App\Services\Pagamenti;

use App\Models\Associazione;
use App\Models\PagamentoCumulativo;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Rules\Iban;
use App\Settings\BonificoSettings;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Closure;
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
        if ($quota->isPagata()) {
            return null;
        }
        $socio = $quota->socio()->withoutGlobalScopes()->first();

        return $this->verso($quota->associazione_id, (float) $quota->importo, fn (): string => trim($quota->codicePagamento().' '.($quota->isAssociativa() ? 'Quota '.$quota->annoScritto() : $quota->tipo).' '.$socio?->cognome.' '.$socio?->nome));
    }

    /**
     * Un solo bonifico per tutte le quote di un pagamento unico.
     *
     * @return Coordinate|null
     */
    public function coordinateCumulativo(PagamentoCumulativo $pagamento): ?array
    {
        if ($pagamento->incassato_il !== null) {
            return null;
        }
        $chi = $pagamento->account ?? $pagamento->socio;

        return $this->verso($pagamento->associazione_id, (float) $pagamento->importo, fn (): string => trim("{$pagamento->codice} {$pagamento->righe->count()} quote {$chi?->cognome} {$chi?->nome}"));
    }

    /**
     * @param  Closure(): string  $causale  con il codice per primo: le banche possono troncarla
     * @return Coordinate|null
     */
    private function verso(string $associazioneId, float $importo, Closure $causale): ?array
    {
        $associazione = Associazione::query()->find($associazioneId);
        if ($associazione === null) {
            return null;
        }
        $bonifico = $associazione->impostazioni(BonificoSettings::class);
        if (! $bonifico->attivo || ! Iban::valido($bonifico->iban) || $importo <= 0
            || strtoupper((string) (PaymentGatewaySetting::forTenant($associazione->id)->valuta ?? 'EUR')) !== 'EUR') {
            return null;
        }

        return [
            'iban' => $bonifico->iban,
            'intestatario' => mb_substr($bonifico->intestatario !== '' ? $bonifico->intestatario : (string) $associazione->nome, 0, 70),
            'importo' => $importo,
            'causale' => Str::limit($causale(), 135, ''),
        ];
    }

    /** Una riga di testo per email e lettere, vuota se il bonifico non è disponibile. */
    public function testo(Quota $quota): string
    {
        $c = $this->coordinate($quota);

        return $c === null ? '' : __('Bonifico a :intestatario, IBAN :iban, causale: :causale', ['intestatario' => $c['intestatario'], 'iban' => self::leggibile($c['iban']), 'causale' => $c['causale']]);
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
