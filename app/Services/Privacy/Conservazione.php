<?php

namespace App\Services\Privacy;

use App\Models\Account;
use App\Models\Appuntamento;
use App\Models\Beneficiario;
use App\Models\CandidatoSeduta;
use App\Models\CandidaturaVolontario;
use App\Models\Cessazione;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\PassaggioConsegne;
use App\Models\Prenotazione;
use App\Models\RegolaConservazione;
use App\Models\RichiestaInteressato;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaPrestito;
use App\Models\RichiestaSegreteria;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\ViaggioMezzo;
use App\Models\VolontarioRegistro;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Dati oltre il tempo scelto dall'associazione. L'anteprima e l'esecuzione
 * usano la stessa ricerca: si riduce solo ciò che è stato mostrato, e solo
 * se nel frattempo nulla è cambiato (impronta).
 */
class Conservazione
{
    /** Righe per categoria a ogni conferma: di più non si controllano a occhio. */
    public const LIMITE = 200;

    public function __construct(private readonly AnonimizzaSocio $soci) {}

    /**
     * @return array<string, array{totale: int, righe: list<array{id: string, nome: string, dettaglio: string}>}>
     */
    public function anteprima(string $associazioneId): array
    {
        $anteprima = [];
        foreach ($this->regole($associazioneId) as $categoria => $mesi) {
            $query = $this->query($categoria, $associazioneId, $mesi);
            $anteprima[$categoria] = [
                'totale' => (clone $query)->count(),
                'righe' => $query->orderBy('id')->limit(self::LIMITE)->get()->map(fn (Model $m): array => $this->riga($m))->values()->all(),
            ];
        }

        return $anteprima;
    }

    /** @param  array<string, array{totale: int, righe: list<array{id: string, nome: string, dettaglio: string}>}>  $anteprima */
    public function impronta(array $anteprima): string
    {
        return hash('sha256', (string) json_encode(array_map(fn (array $v): array => array_column($v['righe'], 'id'), $anteprima)));
    }

    /**
     * Riduce le righe dell'anteprima, ricontrollandole una per una.
     *
     * @param  array<string, array{totale: int, righe: list<array{id: string, nome: string, dettaglio: string}>}>  $anteprima
     * @return array<string, int> righe ridotte per categoria
     */
    public function applica(string $associazioneId, array $anteprima): array
    {
        $fatte = [];
        foreach ($this->regole($associazioneId) as $categoria => $mesi) {
            $fatte[$categoria] = 0;
            foreach (array_column($anteprima[$categoria]['righe'] ?? [], 'id') as $id) {
                $fatte[$categoria] += DB::transaction(function () use ($categoria, $associazioneId, $mesi, $id): int {
                    $riga = $this->query($categoria, $associazioneId, $mesi)->whereKey($id)->lockForUpdate()->first();
                    if ($riga instanceof RichiestaIscrizione) {
                        CandidatoSeduta::svuota(RichiestaIscrizione::query()->withoutGlobalScopes()->whereKey($riga->id));
                    }
                    match (true) {
                        $riga instanceof Socio && $riga->stato === Socio::STATO_NON_AMMESSO => $this->soci->elimina($riga),
                        $riga instanceof Socio => $this->soci->riduci($riga),
                        $riga instanceof RichiestaIscrizione => activity()->withoutLogging(fn () => $riga->forceFill(['dati_form' => [], 'motivo_rifiuto' => null, 'ricorso_motivi' => null])->save()),
                        $riga instanceof Beneficiario, $riga instanceof ViaggioMezzo => $riga->riduci(),
                        $riga instanceof CandidaturaVolontario, $riga instanceof RichiestaSegreteria, $riga instanceof RichiestaPrestito, $riga instanceof Appuntamento, $riga instanceof PassaggioConsegne => $riga->delete(),
                        $riga instanceof Evento => Prenotazione::togliPartecipanti(Prenotazione::query()->withoutGlobalScopes()->where('evento_id', $riga->id)),
                        $riga instanceof RimborsoSpese => $riga->togliConto(),
                        $riga instanceof Account => activity()->withoutLogging(fn () => $riga->anonimizza()),
                        default => null,
                    };

                    return $riga === null ? 0 : 1;
                });
            }
        }

        return $fatte;
    }

    /** Soci cessati di cui manca la data: la regola non può contarli. */
    public function cessatiSenzaData(string $associazioneId): int
    {
        return Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('associazione_id', $associazioneId)
            ->whereIn('stato', Socio::STATI_CESSATI)->whereNull('dati_ridotti_il')
            ->where(fn (Builder $q) => $q->where('cessazione_da_registrare', true)
                ->orWhereNotIn('id', Cessazione::query()->withoutGlobalScopes()->select('socio_id')->where('associazione_id', $associazioneId)))->count();
    }

    /** @return array<string, int> categoria => mesi */
    public function regole(string $associazioneId): array
    {
        return RegolaConservazione::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
            ->whereIn('categoria', array_keys(RegolaConservazione::CATEGORIE))->orderBy('categoria')->pluck('mesi', 'categoria')->all();
    }

    /** @return Builder<Socio>|Builder<RichiestaIscrizione>|Builder<Beneficiario>|Builder<ViaggioMezzo>|Builder<Account>|Builder<CandidaturaVolontario>|Builder<RichiestaSegreteria>|Builder<RichiestaPrestito>|Builder<Appuntamento>|Builder<PassaggioConsegne>|Builder<Evento>|Builder<RimborsoSpese> */
    private function query(string $categoria, string $associazioneId, int $mesi): Builder
    {
        $limite = OraItaliana::giorno()->subMonthsNoOverflow($mesi);

        return match ($categoria) {
            'soci_cessati' => $this->sociCessati($associazioneId, $limite->toDateString()),
            'schede_non_ammessi' => $this->nonAmmessi($associazioneId, $limite),
            'domande_rifiutate' => RichiestaIscrizione::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->where('stato', RichiestaIscrizione::STATO_RIFIUTATA)->where('gestita_at', '<', $limite)
                // Un ricorso si chiude da quando è deciso
                ->where(fn (Builder $q) => $q->whereNull('ricorso_chiesto_il')->orWhere('ricorso_deciso_il', '<', $limite->toDateString()))
                ->where(fn (Builder $q) => $q->whereJsonLength('dati_form', '>', 0)->orWhereNotNull('motivo_rifiuto')->orWhereNotNull('ricorso_motivi')),
            'beneficiari' => Beneficiario::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->whereNull('ridotto_il')->whereNotNull('dati')->where('created_at', '<', $limite)
                ->whereDoesntHave('interventi', fn (Builder $q) => $q->withoutGlobalScopes()->whereDate('data', '>=', $limite->toDateString())),
            'candidature_volontari' => CandidaturaVolontario::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->whereNotIn('stato', CandidaturaVolontario::APERTE)->where('decisa_il', '<', $limite),
            'appuntamenti' => Appuntamento::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('fine', '<', $limite),
            'richieste_prestito' => RichiestaPrestito::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->whereNotIn('stato', RichiestaPrestito::APERTE)->where('chiusa_il', '<', $limite),
            'richieste_segreteria' => RichiestaSegreteria::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->where('stato', RichiestaSegreteria::CHIUSA)->where('chiusa_il', '<', $limite),
            'passaggi_consegne' => PassaggioConsegne::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->where('stato', PassaggioConsegne::CHIUSO)->where('chiuso_il', '<', $limite),
            'partecipanti_eventi' => Evento::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->whereRaw('COALESCE(data_fine, data_evento) < ?', [$limite->toDateString()])
                ->whereHas('prenotazioni', fn (Builder $q) => $q->withoutGlobalScopes()->where(fn (Builder $p) => $p->whereNotNull('telefono')
                    ->orWhereHas('partecipanti', fn (Builder $c) => $c->withoutGlobalScopes()))),
            'iban_rimborsi' => RimborsoSpese::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->where(fn (Builder $q) => $q->whereNotNull('iban')->orWhereNotNull('intestatario_conto')
                    ->orWhereHas('bonifici', fn (Builder $b) => $b->withoutGlobalScopes()->whereNotNull('iban')))
                ->where(fn (Builder $q) => $q->where(fn (Builder $p) => $p->where('stato', RimborsoSpese::STATO_PAGATO)->where('pagato_il', '<', $limite->toDateString()))
                    ->orWhere(fn (Builder $r) => $r->where('stato', RimborsoSpese::STATO_RIFIUTATO)->where('deciso_il', '<', $limite)))
                ->with(['socio' => fn ($q) => $q->withoutGlobalScopes()]),
            'fogli_viaggio' => ViaggioMezzo::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)
                ->where('rientrato_il', '<', $limite)
                ->where(fn (Builder $q) => $q->whereNotNull('socio_id')->orWhereNotNull('autista')->orWhereNotNull('motivo'))
                ->with(['attrezzatura' => fn ($q) => $q->withoutGlobalScopes(), 'socio' => fn ($q) => $q->withoutGlobalScopes()]),
            default => $this->accountInutilizzati($associazioneId, $limite),
        };
    }

    /**
     * Schede conservate dopo un rifiuto: contano dall'ultima decisione, e con
     * un ricorso aperto o una richiesta sui dati si aspetta.
     *
     * @return Builder<Socio>
     */
    private function nonAmmessi(string $associazioneId, CarbonInterface $limite): Builder
    {
        $domande = fn (): Builder => RichiestaIscrizione::query()->withoutGlobalScopes()->select('socio_id')->where('associazione_id', $associazioneId)->whereNotNull('socio_id');

        return Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('associazione_id', $associazioneId)
            ->where('stato', Socio::STATO_NON_AMMESSO)
            ->whereNotIn('id', $domande()->where(fn (Builder $q) => $q->where('gestita_at', '>=', $limite)->orWhere('ricorso_deciso_il', '>=', $limite->toDateString())
                ->orWhere(fn (Builder $r) => $r->whereNotNull('ricorso_chiesto_il')->whereNull('ricorso_esito'))))
            // La domanda può essere sparita con l'account: vale l'ultima modifica della scheda
            ->where(fn (Builder $q) => $q->whereIn('id', $domande())->orWhere('updated_at', '<', $limite))
            ->whereNotIn('id', $this->conRichiestaAperta($associazioneId));
    }

    /**
     * Ferma la cancellazione una richiesta aperta, o una limitazione accolta e non ancora finita (art. 18).
     *
     * @return Builder<RichiestaInteressato>
     */
    private function conRichiestaAperta(string $associazioneId): Builder
    {
        return RichiestaInteressato::query()->withoutGlobalScopes()->select('socio_id')->where('associazione_id', $associazioneId)->whereNotNull('socio_id')
            ->where(fn (Builder $q) => $q->whereNull('chiusa_il')
                ->orWhere(fn (Builder $l) => $l->where('tipo', 'limitazione')->whereIn('esito', ['accolta', 'in_parte'])->whereNull('limitazione_finita_il')));
    }

    /** @return Builder<Socio> */
    private function sociCessati(string $associazioneId, string $limite): Builder
    {
        $altri = fn (Builder $q): Builder => $q->withoutGlobalScopes()->select('socio_id')->where('associazione_id', $associazioneId)->whereNotNull('socio_id');

        return Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('associazione_id', $associazioneId)
            ->whereIn('stato', Socio::STATI_CESSATI)->whereNull('dati_ridotti_il')
            // La data in registro può essere di un'uscita precedente
            ->where('cessazione_da_registrare', false)
            ->whereIn('id', $altri(Cessazione::query())->groupBy('socio_id')->havingRaw('MAX(data) < ?', [$limite]))
            ->whereNotIn('id', $this->conRichiestaAperta($associazioneId))
            // Chi è uscito ma insegna o fa ancora il volontario va contattato
            ->whereNotIn('id', $altri(Istruttore::query())->whereNull('deleted_at')->where('attivo', true))
            ->whereNotIn('id', VolontarioRegistro::query()->withoutGlobalScopes()->attivi()->select('socio_id')->where('associazione_id', $associazioneId)->whereNotNull('socio_id'));
    }

    /** @return Builder<Account> */
    private function accountInutilizzati(string $associazioneId, \DateTimeInterface $limite): Builder
    {
        return Account::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('associazione_id', $associazioneId)
            ->where(fn (Builder $q) => $q->whereNull('socio_id')
                ->orWhereIn('socio_id', Socio::query()->withoutGlobalScopes()->select('id')->where('associazione_id', $associazioneId)->whereNotNull('dati_ridotti_il')))
            ->where('created_at', '<', $limite)
            ->where(fn (Builder $q) => $q->whereNull('ultimo_accesso_at')->orWhere('ultimo_accesso_at', '<', $limite))
            ->whereDoesntHave('prenotazioni', fn (Builder $q) => $q->withoutGlobalScopes()
                ->where(fn (Builder $p) => $p->where('prenotazioni.created_at', '>=', $limite)
                    ->orWhereHas('evento', fn (Builder $e) => $e->withoutGlobalScopes()->where('data_evento', '>=', OraItaliana::giorno()))))
            ->whereNotIn('id', RichiestaIscrizione::query()->withoutGlobalScopes()->select('account_id')->whereNotNull('account_id')->where('stato', RichiestaIscrizione::STATO_IN_ATTESA))
            // Un genitore può entrare di rado: finché segue un minore l'account serve
            ->whereNotIn('id', Tutela::query()->withoutGlobalScopes()->select('account_id')->whereNotNull('account_id')->whereNull('revocata_at')
                ->where(fn (Builder $q) => $q->whereNull('valida_al')->orWhereDate('valida_al', '>=', OraItaliana::giorno())));
    }

    /** @return array{id: string, nome: string, dettaglio: string} */
    private function riga(Model $m): array
    {
        $data = fn (mixed $d): string => $d instanceof \DateTimeInterface ? $d->format('d/m/Y') : '—';

        return ['id' => (string) $m->getKey()] + match (true) {
            $m instanceof Socio && $m->stato === Socio::STATO_NON_AMMESSO => ['nome' => $m->nome_completo, 'dettaglio' => 'non ammesso il '.$data(OraItaliana::di($m->domandeIscrizione()->withoutGlobalScopes()->latest('gestita_at')->first()->gestita_at ?? $m->updated_at))],
            $m instanceof Socio => ['nome' => $m->nome_completo.' (n. '.$m->numero_socio.')', 'dettaglio' => 'cessato il '.$data($m->cessazioni()->withoutGlobalScopes()->latest('data')->first()?->data)],
            $m instanceof RichiestaIscrizione => ['nome' => trim(($m->dati_form['nome'] ?? '').' '.($m->dati_form['cognome'] ?? '')) ?: 'Domanda senza nome', 'dettaglio' => 'rifiutata il '.$data(OraItaliana::di($m->gestita_at))],
            // Chi cura la conservazione può non avere il permesso sulle schede: solo il codice
            $m instanceof Beneficiario => ['nome' => $m->codice, 'dettaglio' => 'registrato il '.$data(OraItaliana::di($m->created_at))],
            $m instanceof CandidaturaVolontario => ['nome' => $m->nome_completo, 'dettaglio' => mb_strtolower(CandidaturaVolontario::STATI[$m->stato]).' il '.$data(OraItaliana::di($m->decisa_il))],
            $m instanceof Appuntamento => ['nome' => Socio::query()->withoutGlobalScopes()->find($m->socio_id)->nome_completo ?? '', 'dettaglio' => 'del '.$data($m->inizio)],
            $m instanceof RichiestaPrestito => ['nome' => Socio::query()->withoutGlobalScopes()->find($m->socio_id)->nome_completo ?? '', 'dettaglio' => 'chiusa il '.$data(OraItaliana::di($m->chiusa_il))],
            // Chi cura la conservazione può non avere il permesso di leggerla: niente oggetto
            $m instanceof RichiestaSegreteria => ['nome' => $m->richiedente, 'dettaglio' => 'chiusa il '.$data(OraItaliana::di($m->chiusa_il))],
            $m instanceof PassaggioConsegne => ['nome' => $m->persona, 'dettaglio' => 'chiuso il '.$data(OraItaliana::di($m->chiuso_il))],
            $m instanceof Evento => ['nome' => $m->titolo, 'dettaglio' => 'evento del '.$data($m->data_evento)],
            $m instanceof RimborsoSpese => ['nome' => $m->socio->nome_completo ?? '', 'dettaglio' => $m->pagato_il !== null ? 'pagato il '.$data($m->pagato_il) : 'rifiutato il '.$data(OraItaliana::di($m->deciso_il))],
            $m instanceof ViaggioMezzo => ['nome' => $m->nomeAutista(), 'dettaglio' => $m->attrezzatura?->nome.', viaggio del '.$data($m->partito_il)],
            $m instanceof Account => ['nome' => trim($m->nome.' '.$m->cognome), 'dettaglio' => $m->ultimo_accesso_at === null ? 'mai entrato, creato il '.$data(OraItaliana::di($m->created_at)) : 'ultimo accesso il '.$data(OraItaliana::di($m->ultimo_accesso_at))],
            default => ['nome' => '', 'dettaglio' => ''],
        };
    }
}
