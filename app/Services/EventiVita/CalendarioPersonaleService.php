<?php

namespace App\Services\EventiVita;

use App\Models\Account;
use App\Models\Adempimento;
use App\Models\AdempimentoAnno;
use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\Carica;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RichiestaSegreteria;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Scadenza;
use App\Models\Socio;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Services\Economia\Scadenzario;
use App\Services\Segreteria\AppuntamentiSegreteria;
use App\Support\ContestoDiSistema;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Voci del calendario personale (issue #38) per il feed /calendario/{token}.ics.
 *
 * Socio: eventi a cui partecipa (non "Non Partecipa"), prenotazioni attive
 * dei suoi account, turni di volontariato proposti o confermati, riunioni
 * non annullate a cui è convocato.
 *
 * Staff: ogni sezione solo se l'utente può vederla (viewAny) e con il suo
 * perimetro di sede (lo scope "sede" legge l'utente della guard web, che il
 * controller del feed imposta sul proprietario del token). Le quote non
 * pagate sono aggregate per data di scadenza, senza importi né nomi; le
 * cariche mostrano solo il ruolo. Le scadenze degli altri moduli sono contate
 * per modulo e giorno: il feed lo legge anche chi ospita il calendario, e nei
 * loro titoli ci sono nomi, importi e casi riservati.
 *
 * Ogni query filtra esplicitamente per associazione_id del token, a
 * prescindere dal contesto di autenticazione della richiesta.
 */
class CalendarioPersonaleService
{
    /** Quanti giorni indietro includere (feed stabile per chi sincronizza). */
    public const GIORNI_PASSATI = 90;

    public function __construct(protected IcsService $ics, protected AppuntamentiSegreteria $appuntamenti, protected Scadenzario $scadenzario) {}

    /**
     * @return Collection<int, VoceCalendario>
     */
    public function vociSocio(Socio $socio, Associazione $associazione): Collection
    {
        $dal = $this->dal();
        $voci = collect();

        // Eventi a cui il socio partecipa (tranne "Non Partecipa")
        $eventiIds = EventoPartecipante::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->where('socio_id', $socio->id)
            ->where('stato_partecipazione', '!=', EventoPartecipante::STATO_NON_PARTECIPA)
            ->pluck('evento_id');

        // Prenotazioni attive degli account collegati al socio
        $accountIds = Account::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->where('socio_id', $socio->id)
            ->whereNull('deleted_at')
            ->pluck('id');

        $eventiPrenotati = Prenotazione::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            // Senza account ha prenotato la segreteria
            ->where(fn ($q) => $q->whereIn('account_id', $accountIds)->orWhere(fn ($w) => $w->whereNull('account_id')->where('socio_tutelato_id', $socio->id)))
            // Annullate insieme all'evento: la voce resta, segnata annullata,
            // perché chi l'ha già sul telefono la veda cambiare
            ->where(fn ($q) => $q->whereIn('stato', Prenotazione::STATI_ATTIVI)
                ->orWhere(fn ($w) => $w->where('stato', Prenotazione::STATO_ANNULLATA)
                    ->whereIn('evento_id', Evento::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)
                        ->whereNotNull('annullato_at')->whereColumn('eventi.annullato_at', 'prenotazioni.annullata_at')->select('id'))))
            ->pluck('evento_id');

        $eventi = Evento::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->whereNull('deleted_at')
            ->whereIn('id', $eventiIds->merge($eventiPrenotati)->unique()->values())
            ->where('stato_pubblicazione', '!=', Evento::STATO_BOZZA)
            ->where('data_evento', '>=', $dal)
            ->orderBy('data_evento')
            ->get();

        foreach ($eventi as $evento) {
            $voci->push($this->ics->voceEvento($evento, $associazione));
        }

        // Turni di volontariato proposti o confermati
        $assegnazioni = TurnoAssegnazione::query()->withoutGlobalScopes()
            ->with(['turno' => fn ($q) => $q->withoutGlobalScopes()->with(['spazio' => fn ($s) => $s->withoutGlobalScopes(), 'evento' => fn ($e) => $e->withoutGlobalScopes()])])
            ->where('associazione_id', $associazione->id)
            ->where('socio_id', $socio->id)
            ->whereIn('stato', [TurnoAssegnazione::STATO_PROPOSTO, TurnoAssegnazione::STATO_CONFERMATO])
            ->get();

        foreach ($assegnazioni as $assegnazione) {
            $turno = $assegnazione->turno;

            if ($turno === null || $turno->associazione_id !== $associazione->id || $turno->data->lt($dal->copy()->startOfDay())) {
                continue;
            }

            [$inizio, $fine] = $this->orariTurno($turno->data, $turno->ora_inizio, $turno->ora_fine);
            $ritrovo = $turno->ritrovo();
            $proposto = $assegnazione->stato === TurnoAssegnazione::STATO_PROPOSTO ? ' (da confermare)' : '';

            $voci->push(new VoceCalendario(
                uid: 'turno-'.$assegnazione->id.'@'.$this->ics->dominioUid(),
                inizio: $inizio,
                titolo: 'Turno: '.$turno->titolo.$proposto,
                fine: $fine,
                giornaliero: $fine === null,
                luogo: $ritrovo['luogo'] ?? null,
                aggiornatoIl: collect([$assegnazione->updated_at, $turno->updated_at])->max(),
                revisione: (int) $turno->revisione,
                geo: isset($ritrovo['coordinate']) ? str_replace(', ', ';', $ritrovo['coordinate']) : null,
            ));
        }

        // Riunioni non annullate a cui il socio è convocato
        $riunioniIds = RiunionePartecipante::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->where('socio_id', $socio->id)
            ->pluck('riunione_id');

        $this->aggiungiRiunioni($voci, $associazione, $riunioniIds);

        // Quelli presi da chi ha la tutela stanno nella conferma che riceve
        foreach ($this->appuntamenti->delSocio($socio)->where('da_tutore', false)->where('inizio', '>=', $dal)->orderBy('inizio')->get() as $appuntamento) {
            $voci->push($this->appuntamenti->voce($appuntamento, $associazione));
        }

        return $voci->values();
    }

    /**
     * @return Collection<int, VoceCalendario>
     */
    public function vociStaff(Utente $utente, Associazione $associazione): Collection
    {
        $dal = $this->dal();
        $voci = collect();

        if ($utente->can('viewAny', Quota::class)) {
            // Quote non pagate aggregate per scadenza: niente importi né nomi
            $perData = Quota::query()->forAssociazione($associazione->id)->senzaCestinati()
                ->whereNull('data_pagamento')
                ->whereNotNull('data_scadenza')
                ->whereDate('data_scadenza', '>=', $dal->toDateString())
                ->toBase()
                ->selectRaw('data_scadenza, count(*) as totale')
                ->groupBy('data_scadenza')
                ->orderBy('data_scadenza')
                ->get();

            foreach ($perData as $riga) {
                $data = Carbon::parse($riga->data_scadenza);
                $totale = (int) $riga->totale;

                $voci->push(new VoceCalendario(
                    uid: 'quote-'.$associazione->id.'-'.$data->format('Ymd').'@'.$this->ics->dominioUid(),
                    inizio: $data,
                    titolo: $totale === 1 ? '1 quota da incassare in scadenza' : $totale.' quote da incassare in scadenza',
                    giornaliero: true,
                    url: route('quote.index'),
                ));
            }
        }

        if ($utente->can('viewAny', Scadenza::class)) {
            $scadenze = Scadenza::query()->forAssociazione($associazione->id)
                ->where('stato', Scadenza::STATO_ATTIVA)
                ->whereDate('data_scadenza', '>=', $dal->toDateString())
                ->orderBy('data_scadenza')
                ->get();

            foreach ($scadenze as $scadenza) {
                $voci->push(new VoceCalendario(
                    uid: 'scadenza-'.$scadenza->id.'@'.$this->ics->dominioUid(),
                    inizio: $scadenza->data_scadenza,
                    titolo: 'Scadenza: '.$scadenza->titolo,
                    giornaliero: true,
                    descrizione: filled($scadenza->descrizione) ? strip_tags((string) $scadenza->descrizione) : null,
                    aggiornatoIl: $scadenza->updated_at,
                ));
            }
        }

        if ($utente->can('viewAny', Adempimento::class)) {
            $this->aggiungiAdempimenti($voci, $associazione, $dal);
        }

        if ($utente->can('viewAny', Carica::class)) {
            // Fine dei mandati: solo il ruolo, senza il nome della persona
            $cariche = Carica::query()->forAssociazione($associazione->id)
                ->whereNotNull('fine')
                ->whereDate('fine', '>=', $dal->toDateString())
                ->orderBy('fine')
                ->get();

            foreach ($cariche as $carica) {
                $voci->push(new VoceCalendario(
                    uid: 'carica-'.$carica->id.'@'.$this->ics->dominioUid(),
                    inizio: $carica->fine,
                    titolo: 'Fine mandato: '.$carica->ruolo,
                    giornaliero: true,
                    aggiornatoIl: $carica->updated_at,
                ));
            }
        }

        if ($utente->can('viewAny', Riunione::class)) {
            $this->aggiungiRiunioni($voci, $associazione, null);
        }

        if ($utente->can('viewAny', RichiestaSegreteria::class)) {
            $appuntamenti = Appuntamento::query()->forAssociazione($associazione->id)
                ->with(['sede' => fn ($q) => $q->withoutGlobalScopes()])
                ->where('inizio', '>=', $dal)
                ->orderBy('inizio')
                ->get();

            foreach ($appuntamenti as $appuntamento) {
                $voci->push($this->appuntamenti->vocePerLoStaff($appuntamento));
            }
        }

        $this->aggiungiModuli($voci, $utente, $associazione, $dal);

        return $voci->values();
    }

    /**
     * Le scadenze di tutti i moduli dello scadenzario, una voce per modulo e giorno (#380).
     *
     * @param  Collection<int, VoceCalendario>  $voci
     */
    protected function aggiungiModuli(Collection $voci, Utente $utente, Associazione $associazione, CarbonInterface $dal): void
    {
        // Le query dei moduli usano solo gli scope: tenant e sedi vanno impostati
        // come se la persona fosse entrata in questa associazione
        $scadenze = ContestoDiSistema::esegui(function () use ($utente, $associazione, $dal): array {
            auth()->guard('web')->setUser($utente);
            session(['associazione_id' => $associazione->id]);

            return $this->scadenzario->deiModuli($utente, Carbon::parse($dal->toDateString()), OraItaliana::giorno()->addYear()->endOfDay());
        });

        $perGiorno = collect($scadenze)
            ->filter(fn (array $voce): bool => $voce['data'] !== null)
            ->groupBy(fn (array $voce): string => $voce['tipo'].'|'.$voce['data']->format('Y-m-d'));

        foreach ($perGiorno as $chiave => $gruppo) {
            [$tipo, $giorno] = explode('|', (string) $chiave);
            $totale = $gruppo->count();

            $voci->push(new VoceCalendario(
                uid: 'fonte-'.$tipo.'-'.$associazione->id.'-'.str_replace('-', '', $giorno).'@'.$this->ics->dominioUid(),
                inizio: Carbon::parse($giorno),
                titolo: Scadenzario::FONTI[$tipo][0][2].': '.($totale === 1 ? '1 scadenza' : $totale.' scadenze'),
                giornaliero: true,
                url: route('scadenzario.index', ['tipo' => $tipo, 'dal' => $giorno, 'al' => $giorno]),
            ));
        }
    }

    protected function dal(): CarbonInterface
    {
        return now()->subDays(self::GIORNI_PASSATI);
    }

    /**
     * Riunioni non annullate del tenant (tutte, o solo quelle indicate).
     *
     * @param  Collection<int, VoceCalendario>  $voci
     * @param  Collection<int, mixed>|null  $soloIds
     */
    protected function aggiungiRiunioni(Collection $voci, Associazione $associazione, ?Collection $soloIds): void
    {
        if ($soloIds !== null && $soloIds->isEmpty()) {
            return;
        }

        $riunioni = Riunione::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->when($soloIds !== null, fn ($q) => $q->whereIn('id', $soloIds))
            ->where('stato', '!=', Riunione::STATO_ANNULLATA)
            ->where('data_ora', '>=', $this->dal())
            ->orderBy('data_ora')
            ->get();

        foreach ($riunioni as $riunione) {
            $voci->push(new VoceCalendario(
                uid: 'riunione-'.$riunione->id.'@'.$this->ics->dominioUid(),
                inizio: $riunione->data_ora,
                titolo: $riunione->organoLabel().': '.$riunione->titolo,
                fine: $riunione->data_ora->copy()->addHours(2),
                luogo: filled($riunione->luogo) ? (string) $riunione->luogo : null,
                aggiornatoIl: $riunione->updated_at,
            ));
        }
    }

    /**
     * Adempimenti annuali attivi non completati, per l'anno corrente e il
     * successivo, all'ultimo giorno del mese di scadenza.
     *
     * @param  Collection<int, VoceCalendario>  $voci
     */
    protected function aggiungiAdempimenti(Collection $voci, Associazione $associazione, CarbonInterface $dal): void
    {
        $adempimenti = Adempimento::query()->forAssociazione($associazione->id)
            ->attivi()
            ->whereNotNull('mese_scadenza')
            ->orderBy('mese_scadenza')
            ->get();

        if ($adempimenti->isEmpty()) {
            return;
        }

        $anni = [(int) OraItaliana::oggi()->year, (int) OraItaliana::oggi()->year + 1];

        $completati = AdempimentoAnno::query()->forAssociazione($associazione->id)
            ->whereIn('adempimento_id', $adempimenti->pluck('id'))
            ->whereIn('anno', $anni)
            ->whereNotNull('completato_at')
            ->get(['adempimento_id', 'anno'])
            ->map(fn (AdempimentoAnno $riga) => $riga->adempimento_id.'|'.$riga->anno)
            ->flip();

        foreach ($anni as $anno) {
            foreach ($adempimenti as $adempimento) {
                if ($completati->has($adempimento->id.'|'.$anno)) {
                    continue;
                }

                $mese = max(1, min(12, (int) $adempimento->mese_scadenza));
                $data = Carbon::create($anno, $mese, 1)->endOfMonth()->startOfDay();

                if ($data->lt($dal)) {
                    continue;
                }

                $voci->push(new VoceCalendario(
                    uid: 'adempimento-'.$adempimento->id.'-'.$anno.'@'.$this->ics->dominioUid(),
                    inizio: $data,
                    titolo: 'Adempimento: '.$adempimento->titolo,
                    giornaliero: true,
                    aggiornatoIl: $adempimento->updated_at,
                ));
            }
        }
    }

    /**
     * Inizio e fine di un turno; senza orari diventa un evento giornaliero
     * (fine null).
     *
     * @return array{0: CarbonInterface, 1: ?CarbonInterface}
     */
    protected function orariTurno(CarbonInterface $data, ?string $oraInizio, ?string $oraFine): array
    {
        if (blank($oraInizio)) {
            return [$data->copy()->startOfDay(), null];
        }

        $inizio = Carbon::parse($data->toDateString().' '.$oraInizio);
        $fine = filled($oraFine) ? Carbon::parse($data->toDateString().' '.$oraFine) : $inizio->copy()->addHour();

        if ($fine->lte($inizio)) {
            $fine = $inizio->copy()->addHour();
        }

        return [$inizio, $fine];
    }
}
