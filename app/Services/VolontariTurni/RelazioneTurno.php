<?php

namespace App\Services\VolontariTurni;

use App\Models\Socio;
use App\Models\Turno;
use App\Support\Media\CaricaAllegato;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\RiduciImmagine;
use App\Support\Media\TracciaGpx;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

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

    private const MASSIMO_CONTRIBUTI = 5;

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
        DB::transaction(function () use ($turno, $testo, $file): void {
            $turno = $this->bloccato($turno, count($file));
            $turno->update(['esito_sopralluogo' => $testo === '' ? null : $testo]);
            $this->allega($turno, $file);
        });
    }

    /**
     * Un volontario aggiunge la sua parte, in una riga sua. I file prendono un
     * nome neutro: quello originale può dire di chi sono.
     *
     * @param  list<UploadedFile>  $file
     */
    public function aggiungi(Turno $turno, Socio $socio, string $nota, array $file): void
    {
        DB::transaction(function () use ($turno, $socio, $nota, $file): void {
            $turno = $this->bloccato($turno, count($file));
            if ($nota !== '') {
                if ($turno->contributi()->where('socio_id', $socio->id)->count() >= self::MASSIMO_CONTRIBUTI) {
                    throw ValidationException::withMessages(['nota' => 'Hai già scritto '.self::MASSIMO_CONTRIBUTI.' volte per questo turno: per altro scrivi alla segreteria.']);
                }
                $turno->contributi()->create(['associazione_id' => $turno->associazione_id, 'socio_id' => $socio->id, 'testo' => $nota]);
            }
            $this->allega($turno, $file, 'file di un volontario', $socio);
        });
    }

    /** Con la riga bloccata: due volontari insieme non superano il numero di file. */
    private function bloccato(Turno $turno, int $nuovi): Turno
    {
        $turno = Turno::query()->whereKey($turno->id)->lockForUpdate()->firstOrFail();
        $presenti = $turno->relazione()->count();
        if ($presenti + $nuovi > self::MASSIMO_FILE) {
            throw ValidationException::withMessages(['file' => 'Un turno può avere al massimo '.self::MASSIMO_FILE.' file, e ce ne sono già '.$presenti.'.']);
        }

        return $turno;
    }

    /** @param  list<UploadedFile>  $file */
    private function allega(Turno $turno, array $file, ?string $nome = null, ?Socio $di = null): void
    {
        foreach ($file as $f) {
            $salvato = NomeFileSicuro::per($f, 'relazione-', self::ESTENSIONI, $this->eTraccia($f) ? 'gpx' : 'bin');
            $etichetta = $nome === null ? CaricaAllegato::etichetta($f->getClientOriginalName()) : $nome.'.'.pathinfo($salvato, PATHINFO_EXTENSION);
            $turno->addMedia($f)
                ->usingName(pathinfo($etichetta, PATHINFO_FILENAME))
                ->usingFileName($salvato)
                ->withCustomProperties(['nome_originale' => $etichetta] + ($di === null ? [] : ['socio_id' => $di->id]))
                ->toMediaCollection(Turno::COLLEZIONE_ALLEGATI);
        }
    }

    /**
     * I file caricati da un volontario. Il nome non dice di chi sono, ma una
     * traccia dice dov'era: servono nei suoi dati e se ne chiede la cancellazione.
     *
     * @return Collection<int, Media>
     */
    public static function fileDi(Socio $socio): Collection
    {
        return Media::query()->where('model_type', (new Turno)->getMorphClass())->where('collection_name', Turno::COLLEZIONE_ALLEGATI)
            ->where('custom_properties->socio_id', $socio->id)->orderBy('id')->get();
    }

    private function eTraccia(UploadedFile $file): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'gpx';
    }
}
