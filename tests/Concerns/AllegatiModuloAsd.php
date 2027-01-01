<?php

namespace Tests\Concerns;

use App\Support\OraItaliana;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Firma e certificato medico dei moduli pubblici nei test (modalità
 * ASD/SSD, fase 5): PNG della firma generati con GD, certificati finti e
 * controllo dei file rimasti sul disco privato (sempre Storage::fake).
 */
trait AllegatiModuloAsd
{
    /** Data URL di un PNG con un tratto, come lo produce firma-canvas.js. */
    protected function firmaPng(int $larghezza = 600, int $altezza = 180): string
    {
        return 'data:image/png;base64,'.base64_encode($this->pngGrezzo($larghezza, $altezza));
    }

    protected function pngGrezzo(int $larghezza = 600, int $altezza = 180): string
    {
        $immagine = imagecreatetruecolor($larghezza, $altezza);
        imagefill($immagine, 0, 0, (int) imagecolorallocate($immagine, 255, 255, 255));
        imageline($immagine, 10, 10, $larghezza - 10, $altezza - 10, (int) imagecolorallocate($immagine, 0, 0, 0));
        ob_start();
        imagepng($immagine);
        $png = (string) ob_get_clean();
        imagedestroy($immagine);

        return $png;
    }

    protected function certificatoPdf(string $nome = 'certificato.pdf'): UploadedFile
    {
        return $this->fileReale($nome, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    }

    /**
     * File caricato vero (in sys_get_temp_dir): a differenza di
     * UploadedFile::fake() il tipo MIME si ricava dal contenuto, come in
     * produzione.
     */
    protected function fileReale(string $nome, string $contenuto): UploadedFile
    {
        $percorso = tempnam(sys_get_temp_dir(), 'asd-modulo-');
        file_put_contents($percorso, $contenuto);
        $this->beforeApplicationDestroyed(fn () => @unlink($percorso));

        return new UploadedFile($percorso, $nome, null, null, true);
    }

    /**
     * Campi del certificato per il modulo.
     *
     * @return array<string, mixed>
     */
    protected function campiCertificato(?UploadedFile $file = null): array
    {
        return [
            'certificato_file' => $file ?? $this->certificatoPdf(),
            'certificato_sottotipo' => 'non_agonistico',
            'certificato_rilascio' => OraItaliana::giorno()->subMonth()->toDateString(),
            'certificato_scadenza' => OraItaliana::giorno()->addYear()->toDateString(),
        ];
    }

    /**
     * Campi della firma per il modulo.
     *
     * @return array<string, mixed>
     */
    protected function campiFirma(string $nome = 'Giulia Neri', string $qualita = 'interessato'): array
    {
        return [
            'firma_png' => $this->firmaPng(),
            'firma_nome' => $nome,
            'firma_in_qualita_di' => $qualita,
        ];
    }

    /**
     * File sul disco privato sotto una cartella (vuoto se non esiste).
     *
     * @return list<string>
     */
    protected function fileIn(string $cartella): array
    {
        return array_values(Storage::disk('local')->allFiles($cartella));
    }
}
