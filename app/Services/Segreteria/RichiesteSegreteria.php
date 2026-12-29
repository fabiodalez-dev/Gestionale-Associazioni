<?php

namespace App\Services\Segreteria;

use App\Models\Account;
use App\Models\MessaggioSegreteria;
use App\Models\RichiestaSegreteria;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Segreteria\MessaggioSegreteriaNotification;
use App\Support\Media\CaricaAllegato;
use App\Support\PerimetroSedi;
use App\Support\SocioInPagina;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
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

    /** @return bool falso se non c'è un indirizzo a cui avvisare chi ha scritto */
    public function rispondi(RichiestaSegreteria $richiesta, Utente $utente, string $testo, ?UploadedFile $file, bool $chiudi): bool
    {
        $messaggio = DB::transaction(function () use ($richiesta, $utente, $testo, $file, $chiudi): MessaggioSegreteria {
            $this->blocca($richiesta)->update([
                'stato' => $chiudi ? RichiestaSegreteria::CHIUSA : RichiestaSegreteria::IN_CORSO,
                'chiusa_il' => $chiudi ? now() : null, 'da_rispondere' => false, 'ultimo_messaggio_il' => now(),
            ]);

            return $this->scrivi($richiesta, $utente->nome_completo, $testo, $file, $utente);
        });
        $indirizzo = $this->indirizzo($richiesta);
        if ($indirizzo !== null) {
            Notification::route('mail', $indirizzo)->notify(new MessaggioSegreteriaNotification($richiesta, $messaggio->testo));
        }

        return $indirizzo !== null;
    }

    public function assegna(RichiestaSegreteria $richiesta, ?Utente $a, Utente $da): void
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

    /**
     * Chi può occuparsene: attivo, con il permesso e con la sede di quel socio.
     *
     * @return Collection<int, Utente>
     */
    public function incaricabili(RichiestaSegreteria $richiesta): Collection
    {
        $sede = Socio::query()->withoutGlobalScopes()->whereKey($richiesta->socio_id)->value('sede_id');

        return Utente::query()->withoutGlobalScopes()->where('associazione_id', $richiesta->associazione_id)->where('attivo', true)
            ->orderBy('cognome')->orderBy('nome')->get()
            ->filter(function (Utente $u) use ($sede): bool {
                $sedi = PerimetroSedi::sediDi($u);

                return $u->can('segreteria.update') && ($sedi === null || in_array($sede, $sedi, true));
            })->values()->toBase();
    }

    /** L'incaricato, o tutti quelli che possono occuparsene. */
    private function avvisaSegreteria(RichiestaSegreteria $richiesta): void
    {
        $tutti = $this->incaricabili($richiesta);
        $incaricato = $tutti->where('id', $richiesta->assegnata_a);

        Notification::send($incaricato->isNotEmpty() ? $incaricato : $tutti, new MessaggioSegreteriaNotification($richiesta));
    }

    /**
     * Chi ha scritto come tutore riceve la risposta solo finché ha la tutela;
     * il socio sul suo account, se è ancora il suo, o all'indirizzo della scheda.
     */
    private function indirizzo(RichiestaSegreteria $richiesta): ?string
    {
        $account = Account::query()->withoutGlobalScope('associazione')->find($richiesta->account_id);
        if ($account !== null && (! $account->isAttivo() || ! $account->hasVerifiedEmail())) {
            $account = null;
        }
        if ($richiesta->da_tutore) {
            return $account !== null && Tutela::attivePer($account)->where('socio_id', $richiesta->socio_id)->exists() ? $account->email : null;
        }
        if ($account !== null && $account->socio_id === $richiesta->socio_id) {
            return $account->email;
        }
        $socio = Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')->find($richiesta->socio_id);

        return $socio !== null && filled($socio->email) && ! $socio->emailNonFunziona() ? $socio->email : null;
    }

    private function scrivi(RichiestaSegreteria $richiesta, string $autore, string $testo, ?UploadedFile $file, ?Utente $utente = null): MessaggioSegreteria
    {
        $messaggio = MessaggioSegreteria::create([
            'associazione_id' => $richiesta->associazione_id,
            'richiesta_id' => $richiesta->id,
            'dalla_segreteria' => $utente !== null,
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
