<?php

namespace App\Services\VolontariTurni;

use App\Models\Socio;
use App\Models\Turno;
use App\Support\Media\CaricaAllegato;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\RiduciImmagine;
use App\Support\Media\TracciaGpx;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Com'è andato un turno sul territorio (#422): una nota e pochi file, scritti
 * dall'organizzazione o, nei giorni subito dopo, da chi c'era. Le foto perdono
 * i metadati, posizione compresa, prima di essere salvate.
 */
class RelazioneTurno
{
    public const MASSIMO_FILE = 3;

    /** Giorni dopo il turno in cui i volontari possono ancora aggiungere qualcosa. */
    public const GIORNI = 7;

    private const MASSIMO_TESTO = 5000;

    private const ESTENSIONI = ['pdf', ...NomeFileSicuro::IMMAGINI];

    /** @return array{nota: string, file: list<UploadedFile>} */
    public function valida(Request $request): array
    {
        $dati = $request->validate([
            'nota' => ['nullable', 'string', 'max:'.self::MASSIMO_TESTO],
            'file' => ['nullable', 'array', 'max:'.self::MASSIMO_FILE],
            'file.*' => ['bail', 'file', 'max:10240', function (string $campo, mixed $file, Closure $errore): void {
                if (! $file instanceof UploadedFile) {
                    return;
                }
                if ($this->eTraccia($file)) {
                    if (! TracciaGpx::valida((string) $file->getRealPath())) {
                        $errore('La traccia non è un file GPX valido.');
                    }
                } elseif (! in_array($file->guessExtension(), self::ESTENSIONI, true)) {
                    $errore('Si possono caricare foto, PDF e tracce GPX.');
                } elseif ($file->guessExtension() !== 'pdf' && ! RiduciImmagine::ripulisci($file)) {
                    $errore('Da una foto non riusciamo a togliere il luogo e gli altri dati nascosti: salvala di nuovo dal telefono, più piccola, e riprova.');
                }
            }],
        ], ['file.max' => 'Al massimo '.self::MASSIMO_FILE.' file per turno.', 'file.*.max' => 'Ogni file può essere al massimo di 10 MB.'], ['nota' => 'relazione', 'file.*' => 'file']);

        return ['nota' => trim((string) ($dati['nota'] ?? '')), 'file' => array_values($dati['file'] ?? [])];
    }

    /**
     * L'organizzazione riscrive il testo.
     *
     * @param  list<UploadedFile>  $file
     */
    public function scrivi(Turno $turno, string $testo, array $file): void
    {
        $this->salva($turno, fn (Turno $t): string => $testo, $file);
    }

    /**
     * Un volontario aggiunge la sua parte: non cancella quella degli altri.
     *
     * @param  list<UploadedFile>  $file
     */
    public function aggiungi(Turno $turno, Socio $socio, string $nota, array $file): void
    {
        $this->salva($turno, fn (Turno $t): string => trim($t->esito_sopralluogo."\n\n".($nota === '' ? '' : $socio->nome_completo.': '.$nota)), $file);
    }

    /**
     * @param  Closure(Turno): string  $testo
     * @param  list<UploadedFile>  $file
     */
    private function salva(Turno $turno, Closure $testo, array $file): void
    {
        DB::transaction(function () use ($turno, $testo, $file): void {
            // Due volontari insieme non superano il numero di file
            $turno = Turno::query()->whereKey($turno->id)->lockForUpdate()->firstOrFail();
            $presenti = $turno->relazione()->count();
            if ($presenti + count($file) > self::MASSIMO_FILE) {
                throw ValidationException::withMessages(['file' => 'Un turno può avere al massimo '.self::MASSIMO_FILE.' file, e ce ne sono già '.$presenti.'.']);
            }
            $scritto = $testo($turno);
            if (mb_strlen($scritto) > self::MASSIMO_TESTO) {
                throw ValidationException::withMessages(['nota' => 'La relazione è troppo lunga: al massimo '.self::MASSIMO_TESTO.' caratteri, compreso quello che hanno già scritto gli altri.']);
            }
            $turno->update(['esito_sopralluogo' => $scritto === '' ? null : $scritto]);
            foreach ($file as $f) {
                $turno->addMedia($f)
                    ->usingName(pathinfo($f->getClientOriginalName(), PATHINFO_FILENAME))
                    ->usingFileName(NomeFileSicuro::per($f, 'relazione-', self::ESTENSIONI, $this->eTraccia($f) ? 'gpx' : 'bin'))
                    ->withCustomProperties(['nome_originale' => CaricaAllegato::etichetta($f->getClientOriginalName())])
                    ->toMediaCollection(Turno::COLLEZIONE_ALLEGATI);
            }
        });
    }

    private function eTraccia(UploadedFile $file): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'gpx';
    }
}
