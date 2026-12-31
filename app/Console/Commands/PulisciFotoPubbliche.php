<?php

namespace App\Console\Commands;

use App\Models\Associazione;
use App\Models\Documento;
use App\Models\Evento;
use App\Services\Struttura\LogoAssociazione;
use App\Support\Media\PulisciFoto;
use App\Support\Media\RiduciImmagine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Le foto che erano già sul sito prima della 0.24.1 (loghi, gallerie pubbliche,
 * documenti mostrati a tutti o ai soci) potevano avere ancora il luogo dello
 * scatto (#465). Le foto già a posto non si toccano, quindi si può rilanciare.
 */
class PulisciFotoPubbliche extends Command
{
    protected $signature = 'app:pulisci-foto';

    protected $description = 'Toglie il luogo dello scatto e gli altri dati nascosti dalle foto già pubblicate';

    private int $pulite = 0;

    private int $errori = 0;

    public function handle(LogoAssociazione $logo): int
    {
        $this->pulite = $this->errori = 0;

        Associazione::query()->withoutGlobalScopes()->lazyById()->each(function (Associazione $a) use ($logo): void {
            $media = $a->getFirstMedia(LogoAssociazione::COLLEZIONE);
            $this->esamina($logo->percorso($a), fn (): bool => $media === null ? PulisciFoto::percorso($logo->percorso($a)) : PulisciFoto::media($media), 'Logo dell\'associazione '.$a->id);
        });

        Evento::query()->withoutGlobalScopes()->where('galleria_pubblica', true)->with('media')->lazyById()->each(function (Evento $evento): void {
            foreach ($evento->getMedia(Evento::COLLEZIONE_GALLERIA) as $foto) {
                $this->esamina($foto->getPath(), fn (): bool => PulisciFoto::media($foto), "Foto {$foto->id} della galleria dell'evento {$evento->id}");
            }
        });

        Documento::query()->withoutGlobalScopes()->where(fn ($q) => $q->where('pubblico', true)->orWhere('visibile_ai_soci', true))->with('media')->lazyById()
            ->each(fn (Documento $d) => $this->esamina($d->getFirstMedia(Documento::COLLEZIONE_FILE)?->getPath() ?? ($d->percorso_file !== '' ? Storage::disk('local')->path($d->percorso_file) : null), fn (): bool => PulisciFoto::documento($d), 'Documento '.$d->id));

        $this->info("Foto pubblicate ripulite: {$this->pulite}, da ricaricare a mano: {$this->errori}");

        return $this->errori > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * C'è ma chi lancia il comando non lo può leggere. Le cartelle dei file
     * privati sono solo di chi serve il sito: da fuori il file sembra mancare.
     */
    private static function chiuso(string $percorso): bool
    {
        while (! file_exists($percorso) && dirname($percorso) !== $percorso) {
            $percorso = dirname($percorso);
        }

        return ! is_readable($percorso);
    }

    /** @param  callable(): bool  $pulisci */
    private function esamina(?string $percorso, callable $pulisci, string $quale): void
    {
        if ($percorso !== null && self::chiuso($percorso)) {
            $this->errori++;
            $this->warn($quale.': il file non si può leggere. Lancia il comando con l\'utente che serve il sito.');

            return;
        }
        if ($percorso === null || ! RiduciImmagine::conMetadati($percorso)) {
            return;
        }
        if ($pulisci()) {
            $this->pulite++;

            return;
        }
        $this->errori++;
        $this->warn($quale.': i dati nascosti non si riescono a togliere, va ricaricata più piccola.');
    }
}
