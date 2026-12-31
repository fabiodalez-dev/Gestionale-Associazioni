<?php

namespace Tests\Feature\Comunicazione;

use App\Support\Media\ImmagineLocale;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ImmagineLocaleTest extends TestCase
{
    public function test_riconosce_i_file_pubblici_del_gestionale(): void
    {
        foreach ([Storage::disk('public')->url('media/1/a b.png'), asset('assets/icons/icon-192.png'), '/storage/media/1/sala%20grande.png?v=2', ' /assets/x.png '] as $indirizzo) {
            $this->assertTrue(ImmagineLocale::e($indirizzo), $indirizzo);
        }
    }

    /** @return array<string, array{string}> */
    public static function estranei(): array
    {
        return [
            'altro sito' => ['https://spia.example/storage/a.png'],
            'senza schema' => ['//spia.example/storage/a.png'],
            'barre codificate prima della chiocciola' => ['%SITO%%2Fstorage%2F@spia.example/a.png'],
            'nome del sito come utente' => ['%SITO%@spia.example/storage/a.png'],
            'percorso codificato' => ['%2Fstorage%2Fa.png'],
            'risale le cartelle' => ['/storage/%2e%2e/logout'],
            'barra rovescia' => ['/storage/%5C%5Cspia.example/a.png'],
            'a capo codificato' => ['/storage/%0Aa.png'],
            'pagina del gestionale' => ['/logout'],
            'solo la cartella' => ['/storage/'],
            'vuoto' => [''],
        ];
    }

    #[DataProvider('estranei')]
    public function test_scarta_tutto_il_resto(string $indirizzo): void
    {
        $this->assertFalse(ImmagineLocale::e(str_replace('%SITO%', rtrim((string) config('app.url'), '/'), $indirizzo)));
    }
}
