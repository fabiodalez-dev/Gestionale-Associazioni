<?php

namespace App\Services\Segreteria;

use App\Models\MessaggioSegreteria;
use App\Models\RichiestaSegreteria;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Segreteria\MessaggioSegreteriaNotification;
use App\Support\Media\CaricaAllegato;
use App\Support\SocioInPagina;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Le due parti di una richiesta alla segreteria: chi scrive, chi risponde e chi va avvisato. */
class RichiesteSegreteria
{
    /** Richieste aperte insieme dalla stessa persona. */
    public const APERTE = 5;

    /**
     * Quelle scritte da chi guarda la pagina: il socio non vede quelle di chi
     * ne ha la tutela, e ogni tutore vede solo le sue.
     *
     * @return Builder<RichiestaSegreteria>
     */
    public function di(SocioInPagina $pagina): Builder
    {
        return RichiestaSegreteria::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $pagina->socio->associazione_id)->where('socio_id', $pagina->socio->id)
            ->where('da_tutore', $pagina->tutela !== null)
            ->when($pagina->tutela !== null, fn (Builder $q) => $q->where('account_id', $pagina->account?->id));
    }

    /**
     * @param  array{argomento: string, oggetto: string, testo: string}  $dati
     * @return RichiestaSegreteria|null null se ce ne sono già troppe aperte
     */
    public function apri(SocioInPagina $pagina, array $dati, ?UploadedFile $file): ?RichiestaSegreteria
    {
        $messaggio = DB::transaction(function () use ($pagina, $dati, $file): ?MessaggioSegreteria {
            // Il blocco sul socio mette in fila i doppi clic
            Socio::query()->withoutGlobalScope('sede')->lockForUpdate()->findOrFail($pagina->socio->id);
            if ($this->di($pagina)->where('stato', '!=', RichiestaSegreteria::CHIUSA)->count() >= self::APERTE) {
                return null;
            }
            $richiesta = RichiestaSegreteria::create([
                'associazione_id' => $pagina->socio->associazione_id,
                'socio_id' => $pagina->socio->id,
                'account_id' => $pagina->account?->id,
                'da_tutore' => $pagina->tutela !== null,
                'richiedente' => mb_substr($pagina->nome(), 0, 200),
                'argomento' => $dati['argomento'],
                'oggetto' => $dati['oggetto'],
                'ultimo_messaggio_il' => now(),
            ]);

            return $this->scrivi($richiesta, $richiesta->richiedente, $dati['testo'], $file);
        });
        if ($messaggio === null) {
            return null;
        }
        $this->avvisaSegreteria($messaggio->richiesta);

        return $messaggio->richiesta;
    }

    /** Un nuovo messaggio di chi ha scritto: se la richiesta era chiusa, si riapre. */
    public function aggiungi(RichiestaSegreteria $richiesta, string $autore, string $testo, ?UploadedFile $file): void
    {
        DB::transaction(function () use ($richiesta, $autore, $testo, $file): void {
            $this->blocca($richiesta)->update([
                'stato' => $richiesta->stato === RichiestaSegreteria::CHIUSA ? RichiestaSegreteria::IN_CORSO : $richiesta->stato,
                'chiusa_il' => null, 'da_rispondere' => true, 'ultimo_messaggio_il' => now(),
            ]);
            $this->scrivi($richiesta, mb_substr($autore, 0, 200), $testo, $file);
        });
        $this->avvisaSegreteria($richiesta);
    }

    /**
     * @param  Utente|null  $utente  null se risponde una chiave API, che non è di nessuno in particolare
     * @return bool falso se non c'è un indirizzo a cui avvisare chi ha scritto
     */
    public function rispondi(RichiestaSegreteria $richiesta, ?Utente $utente, string $testo, ?UploadedFile $file, bool $chiudi): bool
    {
        $messaggio = DB::transaction(function () use ($richiesta, $utente, $testo, $file, $chiudi): MessaggioSegreteria {
            $this->blocca($richiesta)->update([
                'stato' => $chiudi ? RichiestaSegreteria::CHIUSA : RichiestaSegreteria::IN_CORSO,
                'chiusa_il' => $chiudi ? now() : null, 'da_rispondere' => false, 'ultimo_messaggio_il' => now(),
            ]);

            return $this->scrivi($richiesta, $utente === null ? 'Segreteria' : $utente->nome_completo, $testo, $file, $utente, true);
        });
        $indirizzo = $richiesta->indirizzoRisposta();
        if ($indirizzo !== null) {
            Notification::route('mail', $indirizzo)->notify((new MessaggioSegreteriaNotification($richiesta, $messaggio->testo))->afterCommit());
        }

        return $indirizzo !== null;
    }

    /**
     * La stessa risposta mandata due volte di fila è un nuovo tentativo di chi
     * non ha saputo com'era andata: il socio non deve ricevere due email. Se nel
     * frattempo ha scritto lui, invece, la risposta è nuova.
     *
     * @return array{0: MessaggioSegreteria, 1: bool, 2: bool|null} il messaggio, se è nuovo, se l'avviso è partito (null: il messaggio c'era già)
     */
    public function rispondiUnaVolta(RichiestaSegreteria $richiesta, ?Utente $utente, string $testo, bool $chiudi): array
    {
        $ultimo = fn (): MessaggioSegreteria => MessaggioSegreteria::allTenants()->where('richiesta_id', $richiesta->id)->latest()->orderByDesc('id')->firstOrFail();

        return DB::transaction(function () use ($richiesta, $utente, $testo, $chiudi, $ultimo): array {
            $this->blocca($richiesta);
            $gia = $ultimo();
            if ($gia->dalla_segreteria && $gia->testo === $testo) {
                if ($chiudi && $richiesta->stato !== RichiestaSegreteria::CHIUSA) {
                    $this->chiudi($richiesta, true);
                }

                return [$gia, false, null];
            }
            $avvisato = $this->rispondi($richiesta, $utente, $testo, null, $chiudi);

            return [$ultimo(), true, $avvisato];
        });
    }

    /** @param  Utente|null  $da  chi la affida, che non serve avvisare; null dall'API con una chiave */
    public function assegna(RichiestaSegreteria $richiesta, ?Utente $a, ?Utente $da): void
    {
        $prima = $richiesta->assegnata_a;
        $richiesta->update(['assegnata_a' => $a?->id] + ($a !== null && $richiesta->stato === RichiestaSegreteria::NUOVA ? ['stato' => RichiestaSegreteria::IN_CORSO] : []));
        if ($a !== null && $a->id !== $prima && ! $a->is($da)) {
            $a->notify(new MessaggioSegreteriaNotification($richiesta));
        }
    }

    public function chiudi(RichiestaSegreteria $richiesta, bool $chiusa): void
    {
        $richiesta->update($chiusa
            ? ['stato' => RichiestaSegreteria::CHIUSA, 'chiusa_il' => now(), 'da_rispondere' => false]
            : ['stato' => RichiestaSegreteria::IN_CORSO, 'chiusa_il' => null]);
    }

    /** L'incaricato, o tutti quelli che possono occuparsene. */
    private function avvisaSegreteria(RichiestaSegreteria $richiesta): void
    {
        $tutti = $richiesta->incaricabili('segreteria.update');
        $incaricato = $tutti->where('id', $richiesta->assegnata_a);

        Notification::send($incaricato->isNotEmpty() ? $incaricato : $tutti, new MessaggioSegreteriaNotification($richiesta));
    }

    private function scrivi(RichiestaSegreteria $richiesta, string $autore, string $testo, ?UploadedFile $file, ?Utente $utente = null, bool $segreteria = false): MessaggioSegreteria
    {
        $messaggio = MessaggioSegreteria::create([
            'associazione_id' => $richiesta->associazione_id,
            'richiesta_id' => $richiesta->id,
            'dalla_segreteria' => $segreteria,
            'utente_id' => $utente?->id,
            'autore' => $autore,
            'testo' => $testo,
        ]);
        if ($file !== null) {
            CaricaAllegato::su($messaggio, $file, $utente?->id);
        }

        return $messaggio->setRelation('richiesta', $richiesta);
    }

    /** Rilegge la riga bloccandola: due risposte insieme non si perdono lo stato. */
    private function blocca(RichiestaSegreteria $richiesta): RichiestaSegreteria
    {
        RichiestaSegreteria::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($richiesta->id);

        return $richiesta->refresh();
    }
}
