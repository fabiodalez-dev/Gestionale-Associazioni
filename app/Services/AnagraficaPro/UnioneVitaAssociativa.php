<?php

namespace App\Services\AnagraficaPro;

use App\Models\Account;
use App\Models\AdesioneProposta;
use App\Models\AttivitaAdmin;
use App\Models\Candidatura;
use App\Models\Carica;
use App\Models\Cessazione;
use App\Models\ConflittoRiunione;
use App\Models\Consenso;
use App\Models\DelegaRiunione;
use App\Models\DichiarazioneInteressi;
use App\Models\Discussione;
use App\Models\DiscussioneIscrizione;
use App\Models\DiscussioneMessaggio;
use App\Models\DiscussioneProfilo;
use App\Models\DiscussioneSegnalazione;
use App\Models\Elezione;
use App\Models\EmailLog;
use App\Models\EmailQueue;
use App\Models\NotaSocio;
use App\Models\Nucleo;
use App\Models\OpportunitaCrm;
use App\Models\Prenotazione;
use App\Models\PromemoriaInviato;
use App\Models\Proposta;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaModificaDati;
use App\Models\RispostaSondaggio;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\RubricaContatto;
use App\Models\RubricaScheda;
use App\Models\ScambioTurno;
use App\Models\Socio;
use App\Models\TurnoAssegnazione;
use App\Models\TurnoContributo;
use App\Models\Tutela;
use App\Models\ValoreCampoPersonalizzato;
use App\Models\VotanteElezione;
use App\Models\VotanteRiunione;
use App\Models\VotoRiunione;
use App\Services\VolontariTurni\RelazioneTurno;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Unione di due schede dello stesso socio: turni, cariche, riunioni, voti,
 * note, consensi e tutto ciò che si lega alla persona e non a tessere e quote
 * (di quelle si occupa MergeSociService, che chiama questa classe nella sua
 * transazione). Ciò che resta sulla scheda doppia sparisce quando si svuota
 * il cestino: per questo ogni caso in cui qualcosa non passa ha un avviso.
 */
class UnioneVitaAssociativa
{
    /** Righe senza vincoli sul socio: passano tutte. */
    private const SENZA_VINCOLI = [
        Carica::class => ['socio_id'],
        NotaSocio::class => ['socio_id'],
        // Vale l'ultima risposta data, da qualunque scheda
        Consenso::class => ['socio_id'],
        OpportunitaCrm::class => ['socio_id'],
        Proposta::class => ['socio_id'],
        Discussione::class => ['socio_id'],
        DiscussioneMessaggio::class => ['socio_id'],
        RichiestaModificaDati::class => ['socio_id'],
        EmailLog::class => ['socio_id'],
        EmailQueue::class => ['socio_id'],
        TurnoContributo::class => ['socio_id'],
        RubricaContatto::class => ['mittente_socio_id', 'destinatario_socio_id'],
        Prenotazione::class => ['socio_tutelato_id'],
    ];

    /**
     * Una sola riga per socio e per queste colonne: se c'è già, vale quella
     * del principale e l'altra resta sulla scheda nel cestino.
     */
    private const UNA_PER_SOCIO = [
        ConflittoRiunione::class => ['riunione_id', 'punto_indice'],
        DiscussioneSegnalazione::class => ['messaggio_id'],
        PromemoriaInviato::class => ['tessera_id', 'riferimento_id', 'tipo', 'step'],
        RubricaScheda::class => [],
        Candidatura::class => ['elezione_id'],
        DichiarazioneInteressi::class => ['anno'],
        // Queste si contano: la riga doppia si toglie
        AdesioneProposta::class => ['proposta_id'],
        DiscussioneIscrizione::class => ['discussione_id'],
    ];

    /** @var list<string> */
    private array $avvisi = [];

    /** @var list<string> Doppioni senza conseguenze, detti in un avviso solo */
    private array $doppioni = [];

    /**
     * @return array{cariche: int, turni: int, riunioni: int, avvisi: list<string>}
     */
    public function sposta(Socio $principale, Socio $duplicato): array
    {
        $this->avvisi = $this->doppioni = [];

        $cariche = 0;
        foreach (self::SENZA_VINCOLI as $modello => $colonne) {
            foreach ($colonne as $colonna) {
                $spostate = $this->righe($modello)->where($colonna, $duplicato->id)->update([$colonna => $principale->id]);
                $cariche += $modello === Carica::class ? $spostate : 0;
            }
        }
        $this->carichePiuVolte($principale);

        foreach (self::UNA_PER_SOCIO as $modello => $chiave) {
            $this->spostaUniche($modello, $chiave, $principale, $duplicato);
        }

        $turni = $this->turni($principale, $duplicato);
        RelazioneTurno::fileDi($duplicato)->each(fn (Media $f) => $f->setCustomProperty('socio_id', $principale->id)->save());
        $riunioni = $this->riunioni($principale, $duplicato);
        $this->deleghe($principale, $duplicato);
        $this->voti($principale, $duplicato);
        $this->profiloDiscussioni($principale, $duplicato);
        $this->etichette($principale, $duplicato);
        $this->campiPersonalizzati($principale, $duplicato);
        $this->tutele($principale, $duplicato);
        $this->collegamenti($principale, $duplicato);
        $this->nucleo($principale, $duplicato);
        $this->cessazioni($principale, $duplicato);
        $this->domande($principale, $duplicato);
        $this->delibere($principale, $duplicato);
        $this->rifiutoEmail($principale, $duplicato);
        if ($this->doppioni !== []) {
            $this->avvisi[] = 'Il principale li aveva già, quindi restano sulla scheda nel cestino: '.implode(', ', $this->doppioni).'.';
        }

        return ['cariche' => $cariche, 'turni' => $turni, 'riunioni' => $riunioni, 'avvisi' => $this->avvisi];
    }

    /**
     * @param  class-string<Model>  $modello
     * @return Builder<Model>
     */
    private function righe(string $modello): Builder
    {
        return $modello::query()->withoutGlobalScopes();
    }

    private function carichePiuVolte(Socio $principale): void
    {
        $doppie = Carica::query()->withoutGlobalScopes()->attive()->where('socio_id', $principale->id)
            ->pluck('ruolo')->duplicates()->unique();
        if ($doppie->isNotEmpty()) {
            $this->avvisi[] = 'Il socio ha ora più volte la stessa carica attiva ('.$doppie->implode(', ').'): chiudi quella doppia in Organi sociali.';
        }
    }

    /**
     * @param  class-string<Model>  $modello
     * @param  list<string>  $chiave
     */
    private function spostaUniche(string $modello, array $chiave, Socio $principale, Socio $duplicato): void
    {
        if ($modello === Candidatura::class) {
            $this->candidatureDoppie($principale, $duplicato);
        }
        $doppie = 0;
        foreach ($this->righe($modello)->where('socio_id', $duplicato->id)->get() as $riga) {
            if (! $this->righe($modello)->where('socio_id', $principale->id)->where($riga->only($chiave))->exists()) {
                $this->righe($modello)->whereKey($riga->getKey())->update(['socio_id' => $principale->id]);
            } elseif (in_array($modello, [AdesioneProposta::class, DiscussioneIscrizione::class], true)) {
                $this->righe($modello)->whereKey($riga->getKey())->delete();
            } else {
                $doppie++;
            }
        }

        if ($doppie > 0 && $modello === DichiarazioneInteressi::class) {
            $this->avvisi[] = "{$doppie} anni con una dichiarazione sui conflitti di interesse per ciascuna scheda: vale quella del principale, l'altra resta sulla scheda nel cestino.";
        }
        if ($doppie > 0 && $modello === RubricaScheda::class) {
            $this->doppioni[] = 'la scheda della rubrica';
        }
    }

    /**
     * Candidato due volte alla stessa elezione: resta la candidatura accettata.
     * Se lo sono entrambe quella doppia si ritira, ma solo finché le
     * candidature sono aperte: a voto aperto la scheda non si cambia.
     */
    private function candidatureDoppie(Socio $principale, Socio $duplicato): void
    {
        $sue = Candidatura::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->lockForUpdate()->get()->keyBy('elezione_id');
        $doppie = Candidatura::query()->withoutGlobalScopes()->where('socio_id', $duplicato->id)->whereIn('elezione_id', $sue->keys())->lockForUpdate()->get();
        $stati = Elezione::query()->withoutGlobalScopes()->whereIn('id', $doppie->pluck('elezione_id'))->pluck('stato', 'id');
        [$unite, $votabili, $concluse] = [0, 0, 0];

        foreach ($doppie as $doppia) {
            $sua = $sue[$doppia->elezione_id];
            $stato = $stati[$doppia->elezione_id];
            if ($doppia->isValida() && ! $sua->isValida()) {
                // Ritirata o mai accettata, sulla scheda di voto non c'è mai stata: lascia il posto all'altra
                $sua->delete();
                $unite++;
            } elseif ($stato === Elezione::STATO_CANDIDATURE) {
                $doppia->update(['ritirata_at' => $doppia->ritirata_at ?? now()]);
                $unite++;
            } elseif ($doppia->isValida()) {
                $stato === Elezione::STATO_PROCLAMATA ? $concluse++ : $votabili++;
            }
        }

        if ($unite > 0) {
            $this->avvisi[] = "In {$unite} elezioni il socio era candidato con entrambe le schede: ne resta una sola, quella accettata se c'era.";
        }
        if ($votabili > 0) {
            $this->avvisi[] = "In {$votabili} elezioni già al voto il socio compare due volte fra i candidati e le preferenze possono dividersi: verificalo prima di proclamare gli eletti.";
        }
        if ($concluse > 0) {
            $this->doppioni[] = "le candidature a {$concluse} elezioni concluse";
        }
    }

    /** Una persona, un posto: dello stesso turno resta un'assegnazione sola e le ore non si sommano. */
    private function turni(Socio $principale, Socio $duplicato): int
    {
        $peso = [TurnoAssegnazione::STATO_CONFERMATO => 2, TurnoAssegnazione::STATO_PROPOSTO => 1];
        $assegnazioni = fn (Socio $socio): Builder => TurnoAssegnazione::query()->withoutGlobalScopes()->where('socio_id', $socio->id);
        $unite = 0;
        $righe = $assegnazioni($duplicato)->lockForUpdate()->get();

        foreach ($righe as $riga) {
            $sua = $assegnazioni($principale)->where('turno_id', $riga->turno_id)->lockForUpdate()->first();
            if ($sua !== null) {
                $unite++;
                // Resta quella confermata, con le ore più alte fra le due
                if (($peso[$riga->stato] ?? 0) > ($peso[$sua->stato] ?? 0)) {
                    $sua->fill($riga->only(['stato', 'motivo_rinuncia']));
                }
                if ((float) $riga->ore_effettive > (float) $sua->ore_effettive) {
                    $sua->fill($riga->only(['ore_effettive', 'valore_orario']));
                }
                $sua->save();
                $this->scambi($riga, $sua);
                $riga->delete();

                continue;
            }
            $riga->update(['socio_id' => $principale->id]);
        }

        // Aveva risposto con l'altra scheda alla propria ricerca: si torna a cercare
        ScambioTurno::query()->withoutGlobalScopes()->where('aperto', true)
            ->where('sostituto_id', $principale->id)
            ->whereIn('assegnazione_id', $assegnazioni($principale)->select('id'))
            ->get()->each(fn (ScambioTurno $scambio) => $scambio->riapri());

        if ($unite > 0) {
            $this->avvisi[] = "{$unite} turni avevano entrambe le schede: resta un'assegnazione sola, con le ore più alte fra le due.";
        }

        return $righe->count();
    }

    /** Le sostituzioni seguono l'assegnazione che resta; di aperte ce ne può essere una sola. */
    private function scambi(TurnoAssegnazione $tolta, TurnoAssegnazione $tenuta): void
    {
        $scambi = fn (): Builder => ScambioTurno::query()->withoutGlobalScopes();
        if ($scambi()->where('assegnazione_id', $tenuta->id)->where('aperto', true)->exists()) {
            $scambi()->where('assegnazione_id', $tolta->id)->where('aperto', true)->get()
                ->each(fn (ScambioTurno $scambio) => $scambio->chiudi(ScambioTurno::ANNULLATO));
        }
        foreach (['assegnazione_id', 'con_assegnazione_id'] as $colonna) {
            $scambi()->where($colonna, $tolta->id)->update([$colonna => $tenuta->id]);
        }
    }

    private function riunioni(Socio $principale, Socio $duplicato): int
    {
        $peso = [RiunionePartecipante::STATO_CONFERMATO => 2, RiunionePartecipante::STATO_ASSENTE => 1];
        $presenti = 0;
        $righe = RiunionePartecipante::query()->withoutGlobalScopes()->where('socio_id', $duplicato->id)->lockForUpdate()->get();

        foreach ($righe as $riga) {
            $sua = RiunionePartecipante::query()->withoutGlobalScopes()
                ->where('riunione_id', $riga->riunione_id)->where('socio_id', $principale->id)->lockForUpdate()->first();
            if ($sua === null) {
                $riga->update(['socio_id' => $principale->id]);

                continue;
            }
            $presenti += $riga->isPresente() && $sua->isPresente() ? 1 : 0;
            if (($peso[$riga->stato] ?? 0) > ($peso[$sua->stato] ?? 0)) {
                $sua->fill($riga->only(['stato', 'presente_at']));
            }
            $sua->avente_diritto_voto = $sua->avente_diritto_voto || $riga->avente_diritto_voto;
            $sua->carica_ruolo ??= $riga->carica_ruolo;
            $sua->utente_id ??= $riga->utente_id;
            // Prima via la doppia: anche l'utente è uno solo per riunione
            $riga->delete();
            $sua->save();
        }

        if ($presenti > 0) {
            $this->avvisi[] = "In {$presenti} riunioni risultavano presenti entrambe le schede: ora la presenza è una sola. Controlla i numeri dei verbali.";
        }

        return $righe->count();
    }

    private function deleghe(Socio $principale, Socio $duplicato): void
    {
        $deleghe = fn (): Builder => DelegaRiunione::query()->withoutGlobalScopes();
        $daTenere = Riunione::query()->withoutGlobalScopes()->where('associazione_id', $principale->associazione_id)->where('stato', Riunione::STATO_PIANIFICATA)->pluck('id');

        // Fra le due schede, o una seconda delega per la stessa riunione: quella
        // di una riunione da tenere si toglie, di una già tenuta resta com'era
        $giaDate = $deleghe()->where('delegante_socio_id', $principale->id)->pluck('riunione_id');
        $doppie = $deleghe()->where(fn (Builder $q) => $q
            ->where(fn (Builder $w) => $w->where('delegante_socio_id', $duplicato->id)->where('delegato_socio_id', $principale->id))
            ->orWhere(fn (Builder $w) => $w->where('delegante_socio_id', $principale->id)->where('delegato_socio_id', $duplicato->id))
            ->orWhere(fn (Builder $w) => $w->where('delegante_socio_id', $duplicato->id)->whereIn('riunione_id', $giaDate)))
            ->get();
        $tolte = $doppie->whereIn('riunione_id', $daTenere);
        $tolte->each(fn (DelegaRiunione $delega) => $delega->delete());
        $restano = $doppie->diff($tolte)->modelKeys();

        foreach (['delegante_socio_id', 'delegato_socio_id'] as $colonna) {
            $deleghe()->where($colonna, $duplicato->id)->whereNotIn('id', $restano)->update([$colonna => $principale->id]);
        }

        if ($tolte->isNotEmpty()) {
            $this->avvisi[] = $tolte->count().' deleghe per riunioni da tenere sono state tolte: erano fra le due schede, o doppie.';
        }
        if ($restano !== []) {
            $this->avvisi[] = count($restano).' deleghe di riunioni già tenute restano sulla scheda nel cestino: erano fra le due schede, o doppie.';
        }

        $limiti = Riunione::query()->withoutGlobalScopes()->whereIn('id', $daTenere)->pluck('max_deleghe_per_socio', 'id');
        $daControllare = $deleghe()->where('delegato_socio_id', $principale->id)->whereIn('riunione_id', $daTenere)->pluck('riunione_id')->countBy()
            ->filter(fn (int $ricevute, string $riunione) => $ricevute > (int) $limiti[$riunione]
                || $deleghe()->where('riunione_id', $riunione)->where('delegante_socio_id', $principale->id)->exists());
        if ($daControllare->isNotEmpty()) {
            $this->avvisi[] = "Per {$daControllare->count()} riunioni da tenere il socio ha troppe deleghe, o ne ha sia date sia ricevute: controllale.";
        }
    }

    /** Un voto già dato non si cancella: se hanno votato entrambe le schede i conteggi restano quelli proclamati. */
    private function voti(Socio $principale, Socio $duplicato): void
    {
        $giaVotate = VotanteRiunione::query()->withoutGlobalScopes()->where('rappresentato_socio_id', $principale->id)->pluck('votazione_id');
        VotanteRiunione::query()->withoutGlobalScopes()->where('rappresentato_socio_id', $duplicato->id)
            ->whereNotIn('votazione_id', $giaVotate)->update(['rappresentato_socio_id' => $principale->id]);
        VotoRiunione::query()->withoutGlobalScopes()->where('socio_id', $duplicato->id)
            ->whereNotIn('votazione_id', $giaVotate)->update(['socio_id' => $principale->id]);

        $votanti = fn (Socio $socio): Builder => VotanteElezione::query()->withoutGlobalScopes()->where('rappresentato_socio_id', $socio->id);
        foreach ($votanti($duplicato)->get() as $riga) {
            if (! $votanti($principale)->where('elezione_id', $riga->elezione_id)->where('turno', $riga->turno)->exists()) {
                VotanteElezione::query()->withoutGlobalScopes()->whereKey($riga->getKey())->update(['rappresentato_socio_id' => $principale->id]);
            }
        }

        $doppi = VotanteRiunione::query()->withoutGlobalScopes()->where('rappresentato_socio_id', $duplicato->id)->count() + $votanti($duplicato)->count();
        if ($doppi > 0) {
            $this->avvisi[] = "In {$doppi} votazioni avevano votato entrambe le schede: i risultati non cambiano e il secondo voto resta sulla scheda nel cestino. Verifica se era regolare.";
        }
        foreach ([VotanteRiunione::class, VotanteElezione::class] as $modello) {
            $this->righe($modello)->where('votante_socio_id', $duplicato->id)->update(['votante_socio_id' => $principale->id]);
        }
    }

    /** Chi era sospeso dalle discussioni con una delle due schede resta sospeso. */
    private function profiloDiscussioni(Socio $principale, Socio $duplicato): void
    {
        $profilo = fn (Socio $socio): ?DiscussioneProfilo => DiscussioneProfilo::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->first();
        [$suo, $altro] = [$profilo($principale), $profilo($duplicato)];
        if ($altro === null) {
            return;
        }
        if ($suo === null) {
            $altro->update(['socio_id' => $principale->id]);

            return;
        }
        $suo->regolamento_accettato_at ??= $altro->regolamento_accettato_at;
        if ($suo->sospeso_at === null) {
            $suo->fill($altro->only(['sospeso_at', 'sospeso_motivo']));
        }
        $suo->save();
        $altro->delete();
    }

    private function etichette(Socio $principale, Socio $duplicato): void
    {
        foreach (['socio_tags' => 'tag_id', 'socio_mansioni' => 'mansione_id'] as $tabella => $colonna) {
            DB::table($tabella)->where('socio_id', $duplicato->id)
                ->whereNotIn($colonna, DB::table($tabella)->where('socio_id', $principale->id)->pluck($colonna))
                ->update(['socio_id' => $principale->id]);
        }
    }

    private function campiPersonalizzati(Socio $principale, Socio $duplicato): void
    {
        $valori = fn (Socio $socio): Builder => ValoreCampoPersonalizzato::query()->withoutGlobalScopes()->where('socio_id', $socio->id);
        $suoi = $valori($principale)->get()->keyBy('campo_id');
        $diversi = 0;
        foreach ($valori($duplicato)->get() as $valore) {
            $suo = $suoi->get($valore->campo_id);
            if ($suo === null) {
                $valore->update(['socio_id' => $principale->id]);
            } elseif (blank($suo->valore)) {
                $suo->update(['valore' => $valore->valore]);
            } elseif (filled($valore->valore) && $valore->valore !== $suo->valore) {
                $diversi++;
            }
        }
        if ($diversi > 0) {
            $this->avvisi[] = "{$diversi} campi personalizzati avevano valori diversi: resta quello del principale.";
        }
    }

    /**
     * Lo stesso tutore su entrambe le schede resta una volta sola. Chi l'ha
     * persa su quella del principale non la riprende da quella doppia: unire
     * due schede non deve ridare l'accesso ai dati di un minorenne.
     */
    private function tutele(Socio $principale, Socio $duplicato): void
    {
        $finita = fn (Builder $q): Builder => $q->whereNotNull('revocata_at')->orWhereDate('valida_al', '<', OraItaliana::oggi()->toDateString());
        $inCorso = fn (Builder $q): Builder => $q->whereNull('revocata_at')->where(fn (Builder $w) => $w->whereNull('valida_al')->orWhereDate('valida_al', '>=', OraItaliana::oggi()->toDateString()));
        $tutele = fn (Socio $socio): Builder => Tutela::query()->withoutGlobalScopes()->where('socio_id', $socio->id);
        $conto = fn (Socio $socio, bool $finite) => $tutele($socio)->where($finite ? $finita : $inCorso)->pluck('account_id')->unique();

        [$attivi, $persi] = [$conto($principale, false), $conto($principale, true)];
        $discordi = $conto($duplicato, false)->intersect($persi)->diff($attivi)
            ->merge($conto($duplicato, true)->intersect($attivi)->diff($conto($duplicato, false)))->unique();

        $tutele($duplicato)->where(fn (Builder $q) => $q->where($finita)->orWhereNotIn('account_id', $attivi->merge($persi)))
            ->update(['socio_id' => $principale->id]);

        if ($discordi->isNotEmpty()) {
            $this->avvisi[] = "{$discordi->count()} tutori risultavano attivi su una scheda e non più sull'altra: vale quella del principale. Controlla nella scheda chi ha la tutela oggi.";
        }
    }

    /** Ciò che punta al socio senza un vincolo: attività della segreteria, sondaggi e foto. */
    private function collegamenti(Socio $principale, Socio $duplicato): void
    {
        $tipo = $principale->getMorphClass();
        AttivitaAdmin::query()->withoutGlobalScopes()->where('notabile_type', $tipo)->where('notabile_id', $duplicato->id)->update(['notabile_id' => $principale->id]);

        RichiestaModificaDati::query()->withoutGlobalScopes()->where('origine_type', $tipo)->where('origine_id', $duplicato->id)->update(['origine_id' => $principale->id]);

        $risposte = fn (Socio $socio): Builder => RispostaSondaggio::query()->withoutGlobalScopes()->where('votante_type', $tipo)->where('votante_id', $socio->id);
        $risposte($duplicato)->whereNotIn('sondaggio_id', $risposte($principale)->pluck('sondaggio_id'))->update(['votante_id' => $principale->id]);
        if (($doppie = $risposte($duplicato)->distinct()->count('sondaggio_id')) > 0) {
            $this->doppioni[] = "le risposte a {$doppie} sondaggi";
        }

        $foto = fn (Socio $socio): Builder => Media::query()->where('model_type', $tipo)->where('model_id', $socio->id)->where('collection_name', Socio::COLLEZIONE_FOTO);
        if (! $foto($principale)->exists()) {
            $foto($duplicato)->update(['model_id' => $principale->id]);
            $principale->unsetRelation('media');
        } elseif ($foto($duplicato)->exists()) {
            $this->doppioni[] = 'la foto';
        }
    }

    /** Il principale senza nucleo ha già preso quello del duplicato. */
    private function nucleo(Socio $principale, Socio $duplicato): void
    {
        foreach (Nucleo::query()->withoutGlobalScopes()->where('capofamiglia_id', $duplicato->id)->get() as $nucleo) {
            if ($nucleo->id === $principale->nucleo_id) {
                $nucleo->update(['capofamiglia_id' => $principale->id]);
            } else {
                $this->avvisi[] = "Il duplicato era capofamiglia del nucleo «{$nucleo->nome}», il principale è in un altro: scegli chi lo sostituisce.";
            }
        }
    }

    /** Nel libro soci un'uscita accanto a chi è ancora socio sarebbe sbagliata, e una cessazione non si può togliere. */
    private function cessazioni(Socio $principale, Socio $duplicato): void
    {
        $cessazioni = Cessazione::query()->withoutGlobalScopes()->where('socio_id', $duplicato->id);
        if ($principale->isCessato()) {
            $ultima = Cessazione::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->max('data');
            // Con l'uscita più recente ora nel registro non ce n'è un'altra da registrare
            if ($duplicato->isCessato() && ! $duplicato->cessazione_da_registrare && ($data = (clone $cessazioni)->max('data')) !== null && ($ultima === null || $data > $ultima)) {
                $principale->forceFill(['cessazione_da_registrare' => false])->saveQuietly();
            }
            $cessazioni->update(['socio_id' => $principale->id]);
        } elseif ($cessazioni->exists()) {
            $this->avvisi[] = 'La cessazione registrata sul duplicato resta sulla sua scheda, perché il principale è ancora socio: se era uscito e poi rientrato, annotalo subito. Il cestino si svuota da solo dopo 90 giorni.';
        }
    }

    /**
     * Una domanda in attesa passa solo a chi è in attesa anche lui, perché
     * approvarla su un socio già ammesso ne cambierebbe la data di ammissione.
     * Negli altri casi si chiude qui, senza scrivere a nessuno: rifiutarla
     * dalla segreteria eliminerebbe per sempre la scheda nel cestino e direbbe
     * a un socio che non è stato ammesso.
     */
    private function domande(Socio $principale, Socio $duplicato): void
    {
        $inAttesa = fn (Socio $socio): Builder => RichiestaIscrizione::query()->withoutGlobalScopes()->inAttesa()->where('socio_id', $socio->id);
        $domande = $inAttesa($duplicato)->lockForUpdate()->get();
        if ($domande->isNotEmpty()) {
            if ($principale->stato === Socio::STATO_IN_ATTESA && ! $inAttesa($principale)->exists()) {
                $inAttesa($duplicato)->update(['socio_id' => $principale->id]);
            } elseif ($principale->isCessato() || $principale->stato === Socio::STATO_NON_AMMESSO) {
                // Chi era uscito chiede di rientrare: la domanda va decisa davvero
                $this->avvisi[] = 'Il principale non è più socio e il duplicato ha una domanda di iscrizione in attesa. Non rifiutarla, eliminerebbe la scheda: ripristina il duplicato da Soci, Cestino, decidi la domanda e poi unisci di nuovo tenendo quella scheda come principale.';
            } else {
                foreach ($domande as $domanda) {
                    $domanda->forceFill(['stato' => RichiestaIscrizione::STATO_RIFIUTATA, 'motivo_rifiuto' => RichiestaIscrizione::MOTIVO_UNITA, 'socio_id' => null, 'gestita_at' => now()])->save();
                }
                $account = fn (): Builder => Account::query()->withoutGlobalScopes()->whereKey($domande->pluck('account_id')->filter());
                $account()->update(['richiesta_socio_at' => null]);
                $daCollegare = Account::query()->withoutGlobalScopes()->where('socio_id', $principale->id)->exists() ? null : $account()->whereNull('socio_id')->value('email');
                $this->avvisi[] = 'La domanda di iscrizione in attesa del duplicato è stata chiusa: per questa persona vale la scheda del principale. Nessuna email è partita.'
                    .($daCollegare === null ? '' : " L'account che l'aveva inviata ({$daCollegare}) non è collegato a nessun socio: se è della stessa persona, collegalo tu dalla pagina dell'account.");
            }
        }
        if (filled($duplicato->codice_referral) && filled($principale->codice_referral)) {
            RichiestaIscrizione::query()->withoutGlobalScopes()->where('associazione_id', $principale->associazione_id)
                ->where('referral_codice', $duplicato->codice_referral)->update(['referral_codice' => $principale->codice_referral]);
        }
    }

    /** Il libro soci legge la delibera dalla domanda approvata: se il principale non ne ha una, prende quella del duplicato. */
    private function delibere(Socio $principale, Socio $duplicato): void
    {
        $approvate = fn (Socio $socio): Builder => RichiestaIscrizione::query()->withoutGlobalScopes()->where('socio_id', $socio->id)
            ->where('stato', RichiestaIscrizione::STATO_APPROVATA)->whereNotNull('delibera_numero');
        $numeri = $approvate($duplicato)->orderBy('gestita_at')->pluck('delibera_numero')->implode(', ');
        if ($numeri === '') {
            return;
        }
        if ($principale->stato !== Socio::STATO_IN_ATTESA && ! $approvate($principale)->exists()) {
            $approvate($duplicato)->update(['socio_id' => $principale->id]);
            $this->avvisi[] = "La delibera di ammissione ({$numeri}) era solo sul duplicato ed è passata al principale: controlla nel libro soci che vada d'accordo con la sua data di ammissione.";
        } else {
            $this->avvisi[] = "La delibera di ammissione del duplicato ({$numeri}) resta sulla scheda nel cestino.";
        }
    }

    /** Chi ha detto di no alle email con una delle due schede non le riceve. */
    private function rifiutoEmail(Socio $principale, Socio $duplicato): void
    {
        if ($duplicato->email_opt_out && ! $principale->email_opt_out) {
            $principale->forceFill(['email_opt_out' => true])->save();
            $this->avvisi[] = 'Con la scheda doppia il socio aveva rifiutato le email: ora non le riceve più.';
        }
    }
}
