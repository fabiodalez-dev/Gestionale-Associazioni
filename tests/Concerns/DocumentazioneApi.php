<?php

namespace Tests\Concerns;

use Dedoc\Scramble\Generator;

/** /docs/api deve descrivere le risposte com'è vero che arrivano. */
trait DocumentazioneApi
{
    /** @var array<string, mixed>|null */
    private ?array $percorsiDocumentati = null;

    /**
     * @param  string  $voce  la chiave della risposta che contiene il dato o l'elenco
     * @param  array<array-key, mixed>  $risposta  il JSON ricevuto davvero
     * @param  list<string>  $filtri  parametri che la documentazione deve nominare
     */
    private function assertDocumentata(string $indirizzo, string $voce, array $risposta, array $filtri = []): void
    {
        $this->percorsiDocumentati ??= app(Generator::class)()['paths'];
        $documento = $this->percorsiDocumentati[$indirizzo]['get'] ?? null;
        $this->assertNotNull($documento, $indirizzo.' non è tra '.implode(', ', array_keys($this->percorsiDocumentati)));
        $schema = $documento['responses'][200]['content']['application/json']['schema']['properties'][$voce];
        $dati = $risposta[$voce];

        $this->assertEqualsCanonicalizing(array_keys($dati[0] ?? $dati), array_keys(($schema['items'] ?? $schema)['properties'] ?? []), $indirizzo);
        $this->assertSame([], array_values(array_diff($filtri, array_column($documento['parameters'] ?? [], 'name'))), $indirizzo);
    }
}
