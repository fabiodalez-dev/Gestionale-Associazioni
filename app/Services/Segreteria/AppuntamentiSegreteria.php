<?php

namespace App\Services\Segreteria;

use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\FasciaAppuntamento;
use App\Models\Sede;
use App\Models\Socio;
use App\Notifications\Segreteria\AppuntamentoNotification;
use App\Services\Calendario\CalendarioAperture;
use App\Services\EventiVita\IcsService;
use App\Services\EventiVita\VoceCalendario;
use App\Settings\AppuntamentiSettings;
use App\Support\OraItaliana;
use App\Support\SocioInPagina;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/** Appuntamenti con la segreteria: posti liberi, prenotazione, disdetta e promemoria. */
class AppuntamentiSegreteria
{
    public function __construct(private readonly CalendarioAperture $calendario, private readonly IcsService $ics) {}

    /**
     * Posti che questo socio può prendere, in ordine: quelli di tutti e quelli
     * della sua sede, senza i giorni chiusi e senza quelli già presi.
     *
     * @return list<array{fascia: FasciaAppuntamento, inizio: CarbonImmutable, fine: CarbonImmutable}>
     */
    public function liberi(Socio $socio, Associazione $associazione): array
    {
        $impostazioni = $associazione->impostazioni(AppuntamentiSettings::class);
        if (! $impostazioni->attivi) {
            return [];
        }
        $da = OraItaliana::adesso()->addHours($impostazioni->preavviso);
        $a = OraItaliana::adesso()->addDays($impostazioni->avanti)->endOfDay();
        $fasce = FasciaAppuntamento::allTenants()->with(['sede' => fn ($q) => $q->withoutGlobalScopes()])->where('associazione_id', $associazione->id)
            ->where(fn (Builder $q) => $q->whereNull('sede_id')->when($socio->sede_id !== null, fn (Builder $s) => $s->orWhere('sede_id', $socio->sede_id)))->get();
        $presi = Appuntamento::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $associazione->id)->whereNull('disdetto_il')
            ->where('fine', '>', $da->toDateTimeString())->where('inizio', '<=', $a->toDateTimeString())->get(['id', 'sede_id', 'inizio', 'fine']);
        $chiusi = [];
        $posti = [];
        foreach ($fasce as $fascia) {
            $chiusi[(string) $fascia->sede_id] ??= $this->calendario->giorniChiusi($da, $a, $fascia->sede_id, $associazione->id);
            for ($giorno = $da->startOfDay(); $giorno->lte($a); $giorno = $giorno->addDay()) {
                if ($giorno->dayOfWeekIso !== $fascia->giorno || isset($chiusi[(string) $fascia->sede_id][$giorno->toDateString()])) {
                    continue;
                }
                $chiude = $giorno->setTimeFromTimeString($fascia->alle);
                for ($inizio = $giorno->setTimeFromTimeString($fascia->dalle); ($fine = $inizio->addMinutes($fascia->durata))->lte($chiude); $inizio = $fine) {
                    if ($inizio->gte($da) && ! $presi->contains(fn (Appuntamento $p): bool => $p->sede_id === $fascia->sede_id && $p->inizio->lt($fine) && $p->fine->gt($inizio))) {
                        $posti[] = ['fascia' => $fascia, 'inizio' => $inizio, 'fine' => $fine];
                    }
                }
            }
        }
        usort($posti, fn (array $x, array $y): int => [$x['inizio'], $x['fascia']->id] <=> [$y['inizio'], $y['fascia']->id]);

        return $posti;
    }

    /** @throws ValidationException se il posto non c'è più o ne ha già troppi */
    public function prenota(SocioInPagina $pagina, string $fasciaId, string $inizio, ?string $motivo): Appuntamento
    {
        $associazione = $pagina->associazione();
        $appuntamento = DB::transaction(function () use ($pagina, $associazione, $fasciaId, $inizio, $motivo): Appuntamento {
            // Prima il socio, poi la fascia: due persone sullo stesso posto si mettono in fila
            $socio = Socio::query()->withoutGlobalScope('sede')->lockForUpdate()->findOrFail($pagina->socio->id);
            FasciaAppuntamento::allTenants()->where('associazione_id', $associazione->id)->lockForUpdate()->find($fasciaId);
            $massimo = $associazione->impostazioni(AppuntamentiSettings::class)->massimo;
            if ($this->delSocio($socio)->futuri()->count() >= $massimo) {
                throw ValidationException::withMessages(['appuntamento' => __('Hai già un appuntamento: disdicilo per prenderne un altro.')]);
            }
            $posto = collect($this->liberi($socio, $associazione))->first(fn (array $p): bool => $p['fascia']->id === $fasciaId && $p['inizio']->format('Y-m-d H:i') === $inizio);
            if ($posto === null) {
                throw ValidationException::withMessages(['appuntamento' => __('Questo orario non è più libero: scegline un altro.')]);
            }

            return Appuntamento::create([
                'associazione_id' => $associazione->id,
                'sede_id' => $posto['fascia']->sede_id,
                'socio_id' => $socio->id,
                'account_id' => $pagina->account?->id,
                'da_tutore' => $pagina->tutela !== null,
                'inizio' => $posto['inizio'],
                'fine' => $posto['fine'],
                'motivo' => $motivo,
            ]);
        });
        Notification::send($appuntamento->incaricabili('segreteria.update'), new AppuntamentoNotification($appuntamento, AppuntamentoNotification::PRESO));
        $this->scriviAlSocio($appuntamento, AppuntamentoNotification::PRESO);

        return $appuntamento;
    }

    /** Il socio non viene: il posto torna libero e la segreteria lo sa. */
    public function disdici(Appuntamento $appuntamento): void
    {
        $this->segnaDisdetto($appuntamento, null);
        Notification::send($appuntamento->incaricabili('segreteria.update'), new AppuntamentoNotification($appuntamento, AppuntamentoNotification::DISDETTO));
    }

    /** La segreteria non può: il socio riceve un'email. Falso se non c'è un indirizzo a cui scrivere. */
    public function annulla(Appuntamento $appuntamento, ?string $messaggio): bool
    {
        $this->segnaDisdetto($appuntamento, $messaggio);

        return $this->scriviAlSocio($appuntamento, AppuntamentoNotification::DISDETTO);
    }

    /** Promemoria per gli appuntamenti di domani, una volta sola. Restituisce quanti sono partiti. */
    public function ricordaDomani(): int
    {
        $domani = OraItaliana::adesso()->addDay();
        $inviati = 0;
        Appuntamento::allTenants()->withoutGlobalScope('sede')->whereNull('disdetto_il')->whereNull('promemoria_il')
            ->whereBetween('inizio', [$domani->startOfDay()->toDateTimeString(), $domani->endOfDay()->toDateTimeString()])
            ->whereIn('associazione_id', Associazione::query()->where('attiva', true)->select('id'))
            ->each(function (Appuntamento $a) use (&$inviati): void {
                if ($this->scriviAlSocio($a, AppuntamentoNotification::PROMEMORIA)) {
                    $a->update(['promemoria_il' => now()]);
                    $inviati++;
                }
            });

        return $inviati;
    }

    /** @return Builder<Appuntamento> */
    public function delSocio(Socio $socio): Builder
    {
        return Appuntamento::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $socio->associazione_id)->where('socio_id', $socio->id);
    }

    /** Per i calendari: niente motivo, chi condivide il calendario non lo racconta. */
    public function voce(Appuntamento $appuntamento, Associazione $associazione): VoceCalendario
    {
        return new VoceCalendario(
            uid: 'appuntamento-'.$appuntamento->id.'@'.$this->ics->dominioUid(),
            inizio: $appuntamento->inizio,
            titolo: __('Appuntamento con la segreteria').' – '.$associazione->nome,
            fine: $appuntamento->fine,
            luogo: $this->luogo($appuntamento),
            aggiornatoIl: $appuntamento->updated_at,
            revisione: $appuntamento->disdetto_il === null ? 0 : 1,
            annullata: $appuntamento->disdetto_il !== null,
        );
    }

    /** Per il calendario di chi riceve: senza il nome del socio, che finirebbe da chi ospita il calendario. */
    public function vocePerLoStaff(Appuntamento $appuntamento): VoceCalendario
    {
        $disdetto = $appuntamento->disdetto_il !== null;

        return new VoceCalendario(
            uid: 'appuntamento-staff-'.$appuntamento->id.'@'.$this->ics->dominioUid(),
            inizio: $appuntamento->inizio,
            // Non tutti i calendari mostrano che la voce è annullata
            titolo: ($disdetto ? 'Annullato: ' : '').'Appuntamento con un socio',
            fine: $appuntamento->fine,
            luogo: $appuntamento->sede?->nome,
            url: route('appuntamenti.index', ['dal' => $appuntamento->inizio->toDateString()]),
            aggiornatoIl: $appuntamento->updated_at,
            revisione: $disdetto ? 1 : 0,
            annullata: $disdetto,
        );
    }

    public function luogo(Appuntamento $appuntamento): ?string
    {
        return $appuntamento->sede_id === null ? null : Sede::query()->withoutGlobalScopes()->whereKey($appuntamento->sede_id)->value('nome');
    }

    private function segnaDisdetto(Appuntamento $appuntamento, ?string $messaggio): void
    {
        DB::transaction(function () use ($appuntamento, $messaggio): void {
            $aperto = Appuntamento::allTenants()->withoutGlobalScope('sede')->futuri()->whereKey($appuntamento->id)->lockForUpdate()->exists();
            if (! $aperto) {
                throw ValidationException::withMessages(['appuntamento' => __('Questo appuntamento è già passato o disdetto.')]);
            }
            $appuntamento->update(['disdetto_il' => now(), 'messaggio' => $messaggio]);
        });
    }

    private function scriviAlSocio(Appuntamento $appuntamento, string $momento): bool
    {
        $email = $appuntamento->indirizzoRisposta();
        if ($email === null) {
            return false;
        }
        Notification::route('mail', $email)->notify(new AppuntamentoNotification($appuntamento, $momento));

        return true;
    }
}
