<?php

namespace App\Services\Struttura;

use App\Models\Carica;
use App\Models\Cessazione;
use App\Models\ModelloDelibera;
use App\Models\RendicontoCassa;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\VotazioneRiunione;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\RendicontoPerCassa;
use App\Services\Iscrizioni\SedutaAmmissioni;
use App\Support\PerimetroSedi;
use Illuminate\Support\Carbon;

/**
 * Testi delle delibere che tornano ogni anno. Il punto all'ordine del giorno
 * ricorda il modello scelto; quando si genera il verbale i segnaposto
 * prendono i dati del gestionale. Un dato che manca lascia una riga da
 * completare a mano, mai un testo inventato.
 */
class ModelliDelibera
{
    public const DA_COMPLETARE = '________';

    /** @var array<string, array{nome: string, testo: string}> */
    private const PREDEFINITI = [
        'ammissione_soci' => ['nome' => 'Ammissione di nuovi soci', 'testo' => 'Vengono esaminate le domande di ammissione ricevute, verificando i requisiti dello statuto. {{organo}}, con {{favorevoli}} voti favorevoli, {{contrari}} contrari e {{astenuti}} astenuti, {{esito}} l\'ammissione di: {{soci_ammessi}}.{{se_approvato}} L\'ammissione è comunicata agli interessati e annotata nel libro degli associati.{{fine_se}}'],
        'rendiconto' => ['nome' => 'Approvazione del rendiconto', 'testo' => 'Viene illustrato il rendiconto dell\'esercizio {{esercizio}}: entrate {{entrate}}, uscite {{uscite}}, risultato {{risultato}}. {{organo}}, con {{favorevoli}} voti favorevoli, {{contrari}} contrari e {{astenuti}} astenuti, {{esito}} il rendiconto, che si allega al verbale.'],
        'preventivo' => ['nome' => 'Approvazione del preventivo', 'testo' => 'Viene illustrato il bilancio preventivo per l\'esercizio {{esercizio_prossimo}}. {{organo}}, con {{favorevoli}} voti favorevoli, {{contrari}} contrari e {{astenuti}} astenuti, {{esito}} il preventivo, che si allega al verbale.'],
        'quote' => ['nome' => 'Quote associative', 'testo' => 'Si discute l\'importo della quota associativa per l\'anno ________. {{organo}}, con {{favorevoli}} voti favorevoli, {{contrari}} contrari e {{astenuti}} astenuti, {{esito}} la proposta di fissare la quota in ________ euro, da versare entro il ________.'],
        'cariche' => ['nome' => 'Nomina delle cariche', 'testo' => '{{organo}}, con {{favorevoli}} voti favorevoli, {{contrari}} contrari e {{astenuti}} astenuti, {{esito}} la nomina di ________ alla carica di ________.{{se_approvato}} Chi è nominato accetta e dichiara di non trovarsi in una causa di ineleggibilità o decadenza.{{fine_se}} Alla data della riunione risultano in carica: {{cariche}}.'],
        'decadenza' => ['nome' => 'Decadenza per mancato pagamento', 'testo' => 'Si prende atto che, nonostante il preavviso, alcuni soci non hanno versato la quota. {{organo}}, con {{favorevoli}} voti favorevoli, {{contrari}} contrari e {{astenuti}} astenuti, {{esito}} la decadenza di: {{soci_decaduti}}.{{se_approvato}} La decisione è comunicata agli interessati.{{fine_se}}'],
    ];

    /** Segnaposto e spiegazione per chi scrive un modello. */
    public const SEGNAPOSTI = [
        'associazione' => 'nome dell\'associazione',
        'organo' => 'organo che si riunisce',
        'data' => 'data della riunione',
        'luogo' => 'luogo della riunione',
        'presenti' => 'numero dei presenti',
        'punto' => 'titolo del punto',
        'favorevoli' => 'voti favorevoli',
        'contrari' => 'voti contrari',
        'astenuti' => 'astenuti',
        'esito' => '«approva», «respinge» o «rinvia»',
        'se_approvato' => 'da qui a {{fine_se}} il testo resta solo se il punto non è stato respinto o rinviato',
        'soci_ammessi' => 'candidati portati nella riunione; altrimenti domande decise quel giorno, dopo, o ancora in attesa',
        'soci_decaduti' => 'soci dichiarati decaduti con delibera di quel giorno',
        'cariche' => 'cariche sociali alla data della riunione',
        'esercizio' => 'ultimo esercizio finito prima della riunione',
        'esercizio_prossimo' => 'esercizio dopo quello in corso',
        'entrate' => 'entrate di quell\'ultimo esercizio',
        'uscite' => 'uscite di quell\'ultimo esercizio',
        'risultato' => 'avanzo o disavanzo di quell\'ultimo esercizio, dopo imposte e investimenti',
    ];

    /**
     * Predefiniti, anche cambiati, e testi propri. La chiave è quella che
     * resta scritta nel punto all'ordine del giorno.
     *
     * @return array<string, array{nome: string, testo: string, predefinito: bool, cambiato: bool}>
     */
    public function elenco(): array
    {
        $propri = ModelloDelibera::query()->orderBy('nome')->get();
        $elenco = [];
        foreach (self::PREDEFINITI as $codice => $modello) {
            $suo = $propri->firstWhere('codice', $codice);
            $elenco[$codice] = ['nome' => $suo->nome ?? $modello['nome'], 'testo' => $suo->testo ?? $modello['testo'], 'predefinito' => true, 'cambiato' => $suo !== null];
        }
        foreach ($propri->whereNull('codice') as $modello) {
            $elenco[$modello->id] = ['nome' => $modello->nome, 'testo' => $modello->testo, 'predefinito' => false, 'cambiato' => false];
        }

        return $elenco;
    }

    /** @param  array{nome: string, testo: string}  $dati */
    public function salva(string $associazioneId, ?string $chiave, array $dati): void
    {
        // Resta com'è scritto, anche con un «<»: le pagine lo mostrano come testo
        $dati['testo'] = trim($dati['testo']);
        if ($chiave === null) {
            ModelloDelibera::query()->create($dati + ['associazione_id' => $associazioneId]);
        } elseif (isset(self::PREDEFINITI[$chiave])) {
            ModelloDelibera::query()->updateOrCreate(['associazione_id' => $associazioneId, 'codice' => $chiave], $dati);
        } else {
            ModelloDelibera::query()->whereNull('codice')->findOrFail($chiave)->update($dati);
        }
    }

    public function predefinito(string $chiave): bool
    {
        return isset(self::PREDEFINITI[$chiave]);
    }

    /** Elimina un testo proprio, o rimette quello predefinito. */
    public function togli(string $chiave): void
    {
        $modello = isset(self::PREDEFINITI[$chiave])
            ? ModelloDelibera::query()->where('codice', $chiave)->first()
            : ModelloDelibera::query()->whereNull('codice')->findOrFail($chiave);
        $modello?->delete();
    }

    /** Testo del modello scelto per il punto, compilato. Null se non ce n'è uno. */
    public function perPunto(Riunione $riunione, int $punto): ?string
    {
        $chiave = is_array($riunione->odg) && is_array($riunione->odg[$punto] ?? null) ? ($riunione->odg[$punto]['modello'] ?? null) : null;
        $modello = is_string($chiave) ? ($this->elenco()[$chiave] ?? null) : null;

        return $modello === null ? null : $this->compila($modello['testo'], $riunione, $punto);
    }

    /**
     * Tutti i modelli compilati, da incollare nel verbale.
     *
     * @return array<string, array{nome: string, testo: string}>
     */
    public function perVerbale(?Riunione $riunione): array
    {
        return array_map(fn (array $m): array => ['nome' => $m['nome'], 'testo' => $this->compila($m['testo'], $riunione)], $this->elenco());
    }

    public function compila(string $testo, ?Riunione $riunione, ?int $punto = null): string
    {
        $valori = [];
        $nonApprovato = $riunione !== null && in_array($this->valore('esito', $riunione, $punto), ['respinge', 'rinvia'], true);
        $testo = (string) preg_replace('/\{\{\s*se_approvato\s*\}\}(.*?)\{\{\s*fine_se\s*\}\}/su', $nonApprovato ? '' : '$1', $testo);

        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', function (array $trovato) use ($riunione, $punto, &$valori): string {
            $valori[$trovato[1]] ??= $riunione === null ? null : $this->valore($trovato[1], $riunione, $punto);

            return filled($valori[$trovato[1]]) ? (string) $valori[$trovato[1]] : self::DA_COMPLETARE;
        }, $testo);
    }

    private function valore(string $nome, Riunione $riunione, ?int $punto): ?string
    {
        $votazione = $punto === null ? null : $riunione->votazioni->firstWhere('punto_indice', $punto);
        $votazione = $votazione instanceof VotazioneRiunione && ! $votazione->isAperta() ? $votazione : null;

        return match ($nome) {
            'associazione' => $riunione->associazione?->nome,
            'organo' => $riunione->isAssemblea() ? 'L\'assemblea' : 'Il consiglio direttivo',
            'data' => $riunione->data_ora->format('d/m/Y'),
            'luogo' => $riunione->luogo,
            'presenti' => $riunione->isAssemblea()
                ? (string) app(AssembleaService::class)->quorum($riunione)['presenti']
                : (string) $riunione->partecipanti()->where('stato', RiunionePartecipante::STATO_CONFERMATO)->count(),
            'punto' => $punto === null ? null : ($riunione->odg[$punto]['punto'] ?? null),
            'favorevoli', 'contrari', 'astenuti' => $votazione === null ? null : (string) $votazione->getAttribute($nome),
            'esito' => match ($votazione?->esito) {
                VotazioneRiunione::ESITO_APPROVATO => 'approva',
                VotazioneRiunione::ESITO_RESPINTO => 'respinge',
                VotazioneRiunione::ESITO_RINVIATO => 'rinvia',
                default => null,
            },
            // Chi vede solo una sede avrebbe un elenco incompleto senza saperlo
            'soci_ammessi', 'soci_decaduti', 'cariche' => PerimetroSedi::limitato() ? null : $this->persone($nome, $riunione),
            'esercizio', 'esercizio_prossimo', 'entrate', 'uscite', 'risultato' => $this->economia($nome, $riunione),
            default => null,
        };
    }

    /** Il modello non deve mostrare dati che chi scrive non può leggere altrove. */
    private function puo(string $permesso): bool
    {
        $utente = auth()->user();

        return $utente instanceof Utente && ($utente->isSuperAdmin() || $utente->can($permesso));
    }

    private function persone(string $nome, Riunione $riunione): ?string
    {
        return match ($nome) {
            'soci_ammessi' => $this->puo('iscrizioni.view') ? $this->ammessi($riunione) : null,
            'soci_decaduti' => $this->puo('soci.view') ? $this->decaduti($riunione) : null,
            default => $this->puo('soci.view') ? $this->cariche($riunione) : null,
        };
    }

    private function ammessi(Riunione $riunione): string
    {
        $inSeduta = app(SedutaAmmissioni::class)->nomiPerVerbale($riunione);
        if ($inSeduta !== null) {
            return $inSeduta;
        }

        // La riunione ha l'ora scritta nel modulo, le domande quella del server
        $inizio = Carbon::parse($riunione->data_ora->format('Y-m-d H:i:s'), 'Europe/Rome')->utc();

        return RichiestaIscrizione::query()
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('stato', RichiestaIscrizione::STATO_APPROVATA)->whereDate('delibera_data', $riunione->data_ora->toDateString()))
                ->orWhere(fn ($w) => $w->where('stato', RichiestaIscrizione::STATO_IN_ATTESA)->where('created_at', '<=', $inizio))
                // Approvate dopo la riunione senza scrivere la data di delibera
                ->orWhere(fn ($w) => $w->where('stato', RichiestaIscrizione::STATO_APPROVATA)->whereNull('delibera_data')->where('created_at', '<=', $inizio)->where('gestita_at', '>=', $inizio)))
            ->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('created_at')->get()
            ->map(fn (RichiestaIscrizione $r): string => $r->nomeCandidato())->implode(', ');
    }

    private function decaduti(Riunione $riunione): string
    {
        return Cessazione::query()->where('tipo', Cessazione::TIPO_DECADENZA)->whereDate('delibera_data', $riunione->data_ora->toDateString())
            ->with(['socio' => fn ($q) => $q->withTrashed()])->get()
            ->map(fn (Cessazione $c): ?string => $c->socio?->nome_completo)->filter()->sort()->implode(', ');
    }

    private function cariche(Riunione $riunione): string
    {
        $giorno = $riunione->data_ora->toDateString();

        return Carica::query()->whereDate('inizio', '<=', $giorno)->where(fn ($q) => $q->whereNull('fine')->orWhereDate('fine', '>=', $giorno))
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed()])->orderBy('inizio')->get()
            ->filter(fn (Carica $c): bool => $c->socio instanceof Socio)
            ->map(fn (Carica $c): string => $c->socio->nome_completo.' ('.$c->ruolo.')')->implode(', ');
    }

    private function economia(string $nome, Riunione $riunione): ?string
    {
        $calendario = CalendarioEsercizi::delTenant();
        $corrente = $calendario->corrente($riunione->data_ora);
        if ($nome === 'esercizio_prossimo') {
            return $calendario->etichetta($corrente + 1);
        }
        if ($nome === 'esercizio') {
            return $calendario->etichetta($corrente - 1);
        }
        if (auth()->user()?->can('viewAny', RendicontoCassa::class) !== true) {
            return null;
        }
        $rendiconto = new RendicontoPerCassa($corrente - 1, $calendario);
        // Con movimenti senza voce i totali non sono ancora quelli giusti
        if ($rendiconto->daClassificare()['numero'] > 0) {
            return null;
        }
        $totali = $rendiconto->totali();
        $euro = number_format($totali[['entrate' => 'entrate', 'uscite' => 'uscite'][$nome] ?? 'complessivo'][0], 2, ',', '.').' euro';

        return $nome === 'risultato' && abs($totali['complessivo'][0] - $totali['prima_imposte'][0]) >= 0.01 ? $euro.' (dopo imposte e investimenti)' : $euro;
    }
}
