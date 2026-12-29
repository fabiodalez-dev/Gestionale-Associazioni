<?php

namespace App\Support\Media;

use LibXMLError;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;
use XMLReader;

/**
 * Tracce GPS (.gpx) tra i documenti di un evento. Sono XML scritti da altri:
 * si controllano prima di salvarli e si scaricano, non si aprono nel browser.
 */
final class TracciaGpx
{
    private const NAMESPACE = ['http://www.topografix.com/GPX/1/0', 'http://www.topografix.com/GPX/1/1'];

    /** Tipi che il sistema riconosce guardando dentro un .gpx. */
    public const MIME = ['application/gpx+xml', 'application/xml', 'text/xml', 'text/plain'];

    /** XML ben formato, senza DOCTYPE, con la radice <gpx>. Un pezzo alla volta: può essere di 10 MB. */
    public static function valida(string $percorso): bool
    {
        if (! in_array(mime_content_type($percorso), self::MIME, true)) {
            return false;
        }
        $prima = libxml_use_internal_errors(true);
        try {
            $xml = XMLReader::open($percorso, null, LIBXML_NONET | LIBXML_COMPACT);
            if (! $xml instanceof XMLReader) {
                return false;
            }
            $radice = false;
            while ($xml->read()) {
                // Un DOCTYPE può dichiarare entità, anche senza passare dalla rete
                if ($xml->nodeType === XMLReader::DOC_TYPE || $xml->nodeType === XMLReader::ENTITY_REF) {
                    return false;
                }
                if (! $radice && $xml->nodeType === XMLReader::ELEMENT) {
                    if ($xml->localName !== 'gpx' || ! in_array($xml->namespaceURI, self::NAMESPACE, true)) {
                        return false;
                    }
                    $radice = true;
                }
            }

            return $radice && array_filter(libxml_get_errors(), fn (LibXMLError $e): bool => $e->level > LIBXML_ERR_WARNING) === [];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prima);
        }
    }

    /** L'estensione l'abbiamo scelta noi dopo il controllo: il tipo del file direbbe solo «testo». */
    public static function e(Media $documento): bool
    {
        return $documento->extension === 'gpx';
    }

    public static function scarica(Media $documento, string $nome): StreamedResponse
    {
        return response()->streamDownload(function () use ($documento): void {
            $flusso = $documento->stream();
            fpassthru($flusso);
            fclose($flusso);
        }, $nome, [
            'Content-Type' => 'application/gpx+xml',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
