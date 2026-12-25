<?php

namespace App\Services\Adempimenti;

use App\Models\Associazione;
use App\Models\Movimento;
use App\Models\RendicontoCassa;
use App\Models\Socio;
use App\Models\VolontarioRegistro;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\RendicontoPerCassa;
use App\Services\VolontariTurni\ValoreVolontariato;
use App\Settings\EnteSettings;
use App\Support\ModalitaAsdAttiva;
use App\Support\SoglieDiLegge;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Confronta i dati del gestionale con le soglie di legge dell'ente
 * (SoglieDiLegge). Segnala e spiega, non blocca nulla.
 */
class ControlloSoglie
{
    public const OK = 'ok';

    public const VICINA = 'vicina';

    public const SUPERATA = 'superata';

    public const DATI_MANCANTI = 'dati_mancanti';

    /** Da qui in su la soglia è vicina. */
    private const AVVISO = 0.8;

    public function __construct(private readonly ValoreVolontariato $volontariato) {}

    /**
     * @return list<array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string}>
     */
    public function calcola(Associazione $associazione, int $anno): array
    {
        $ente = $associazione->impostazioni(EnteSettings::class);
        $calendario = CalendarioEsercizi::per($associazione);
        $voci = [];
        if ($ente->terzoSettore()) {
            $rendiconto = new RendicontoPerCassa($anno, $calendario);
            $entrate = [$anno => $rendiconto->entrate($anno), $anno - 1 => $rendiconto->entrate($anno - 1)];
            $dati = RendicontoCassa::query()->whereIn('anno', [$anno, $anno - 1])->get()->keyBy('anno');
            $dipendenti = $dati->get($anno)?->dipendenti_medi;
            $dipendenti = $dipendenti === null ? null : (float) $dipendenti;

            $voci[] = $this->rendiconto([$calendario->etichetta($anno - 1), $calendario->etichetta($anno), $calendario->etichetta($anno + 1)], $rendiconto->entratePerLimiti(), $entrate[$anno], $ente->personalita_giuridica);
            $voci[] = $this->entrate('compensi', 'Compensi da pubblicare', $entrate[$anno], SoglieDiLegge::COMPENSI_PUBBLICATI, 'Pubblica ogni anno sul sito i compensi dati ad amministratori, organi di controllo, dirigenti e associati.');
            $voci[] = $this->entrate('bilancio_sociale', 'Bilancio sociale', $entrate[$anno], SoglieDiLegge::BILANCIO_SOCIALE, 'Deposita il bilancio sociale al RUNTS e pubblicalo sul sito.');
            $voci[] = $this->dueSuTre('organo_controllo', 'Organo di controllo', SoglieDiLegge::ORGANO_CONTROLLO, $anno, $entrate, $dati, $calendario, 'L\'assemblea deve nominare un organo di controllo.');
            $voci[] = $this->dueSuTre('revisione', 'Revisione legale dei conti', SoglieDiLegge::REVISIONE_LEGALE, $anno, $entrate, $dati, $calendario, 'Serve un revisore legale dei conti o una società di revisione.');
            $voci[] = $this->diverse($rendiconto, $entrate[$anno], $this->volontariato->totali(...$calendario->giorni($anno)));
            if ($ente->tipo !== 'ets') {
                $voci[] = $this->lavoratori($ente->tipo, $dipendenti);
                $voci[] = $this->soci($ente->tipo);
            }
        }
        $voci[] = $this->contanti($calendario->giorni($anno), self::sportiva($associazione));

        return $voci;
    }

    /**
     * Soglie da mostrare in dashboard: quelle superate nell'ultimo anno
     * finito, che hanno già fatto scattare un obbligo, e quelle superate o
     * vicine nell'anno in corso.
     *
     * @return list<array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string, esercizio: string|null}>
     */
    public function daSeguire(Associazione $associazione): array
    {
        $calendario = CalendarioEsercizi::per($associazione);
        $anno = $calendario->corrente();
        // Soci, volontari e contanti si guardano solo oggi
        $diOggi = fn (array $v): bool => preg_match('/^(soci|lavoratori|contanti)/', $v['codice']) === 1;
        $finito = array_filter($this->calcola($associazione, $anno - 1), fn (array $v) => $v['stato'] === self::SUPERATA && ! $diOggi($v));
        $corrente = array_filter($this->calcola($associazione, $anno), fn (array $v) => in_array($v['stato'], [self::VICINA, self::SUPERATA], true));

        return [
            ...array_map(fn (array $v) => $v + ['esercizio' => $calendario->etichetta($anno - 1)], array_values($finito)),
            ...array_map(fn (array $v) => $v + ['esercizio' => $diOggi($v) ? null : $calendario->etichetta($anno)], array_values($corrente)),
        ];
    }

    /** Importo da cui un pagamento in contanti è vietato per questa associazione. */
    public static function limiteContanti(Associazione $associazione): int
    {
        return self::sportiva($associazione) ? SoglieDiLegge::CONTANTI_SPORT : SoglieDiLegge::CONTANTI;
    }

    private static function sportiva(Associazione $associazione): bool
    {
        return app(ModalitaAsdAttiva::class)->attiva($associazione->id);
    }

    public static function inContanti(?string $metodo): bool
    {
        return preg_match('/contant|cash/i', (string) $metodo) === 1;
    }

    /**
     * @param  array{0: string, 1: string, 2: string}  $esercizi  precedente, corrente e successivo
     * @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string}
     */
    private function rendiconto(array $esercizi, float $entrate, float $dellAnno, bool $personalita): array
    {
        // Il modello dipende dalle entrate dell'anno prima, come nella pagina del rendiconto
        $limite = $personalita ? SoglieDiLegge::RENDICONTO_AGGREGATO : SoglieDiLegge::RENDICONTO_CASSA;
        $testo = match (true) {
            $entrate > $limite => 'Il rendiconto per cassa non basta più: serve il bilancio con stato patrimoniale, rendiconto gestionale e relazione di missione.',
            $entrate > SoglieDiLegge::RENDICONTO_AGGREGATO => 'Puoi usare il rendiconto per cassa con le voci (Modello D), non quello in forma aggregata.',
            default => 'Puoi usare il rendiconto per cassa, anche in forma aggregata (Modello E).',
        };

        if ($entrate <= $limite && $dellAnno > $limite) {
            $testo .= ' Con le entrate del '.$esercizi[1].' non basterà più dal rendiconto del '.$esercizi[2].'.';
        }

        return $this->voce('rendiconto', "Rendiconto per cassa del {$esercizi[1]}", $entrate > $limite ? self::SUPERATA : $this->stato(min(1, max($entrate, $dellAnno) / $limite)),
            "Entrate del {$esercizi[0]}: ".$this->euro($entrate).', limite '.$this->euro($limite).". Entrate del {$esercizi[1]}, che contano per l'anno dopo: ".$this->euro($dellAnno), $testo);
    }

    /** @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string} */
    private function entrate(string $codice, string $nome, float $entrate, int $limite, string $obbligo): array
    {
        return $this->voce($codice, $nome, $this->stato($entrate / $limite), $this->euro($entrate).' di entrate su '.$this->euro($limite), ($entrate > $limite ? '' : 'Oltre la soglia: ').$obbligo);
    }

    /**
     * Obbligo che scatta se per due esercizi di seguito si superano due
     * limiti su tre. Con un dato mancante si dice solo ciò che è certo.
     *
     * @param  array{attivo: int, entrate: int, dipendenti: int}  $limiti
     * @param  array<int, float>  $entrate
     * @param  Collection<int|string, RendicontoCassa>  $dati
     * @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string}
     */
    private function dueSuTre(string $codice, string $nome, array $limiti, int $anno, array $entrate, Collection $dati, CalendarioEsercizi $calendario, string $obbligo): array
    {
        $esito = $righe = [];
        $vicini = 0;
        foreach ([$anno - 1, $anno] as $a) {
            $valori = ['attivo' => $dati->get($a)?->totale_attivo, 'entrate' => $entrate[$a], 'dipendenti' => $dati->get($a)?->dipendenti_medi];
            $superati = count(array_filter($limiti, fn (int $limite, string $k) => $valori[$k] !== null && (float) $valori[$k] > $limite, ARRAY_FILTER_USE_BOTH));
            $vicini = count(array_filter($limiti, fn (int $limite, string $k) => $valori[$k] !== null && (float) $valori[$k] >= round($limite * self::AVVISO, 2), ARRAY_FILTER_USE_BOTH));
            $mancanti = count(array_filter($valori, fn ($v) => $v === null));
            $esito[] = $superati >= 2 ? true : ($superati + $mancanti >= 2 ? null : false);
            $righe[] = "{$calendario->etichetta($a)}: {$superati} su 3 superati".($mancanti > 0 ? ' ('.($mancanti === 1 ? 'manca 1 dato' : "mancano {$mancanti} dati").')' : '');
        }
        $stato = match (true) {
            // Nell'ultimo anno due limiti superati, o quasi
            in_array(false, $esito, true) => $vicini >= 2 ? self::VICINA : self::OK,
            in_array(null, $esito, true) => self::DATI_MANCANTI,
            default => self::SUPERATA,
        };
        $regola = 'Attivo oltre '.$this->euro($limiti['attivo']).', entrate oltre '.$this->euro($limiti['entrate']).", più di {$limiti['dipendenti']} dipendenti in media: l'obbligo scatta se ne superi due per due anni di seguito. ";

        return $this->voce($codice, $nome, $stato, implode('; ', $righe), $stato === self::SUPERATA ? $obbligo : $regola.'In quel caso: '.lcfirst($obbligo));
    }

    /**
     * @param  array{ore: float, valore: float, senza_tariffa: float, fuori_registro: float}  $volontari
     * @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string}
     */
    private function diverse(RendicontoPerCassa $rendiconto, float $entrate, array $volontari): array
    {
        $ricavi = $rendiconto->sezioni()['B']['entrate']['totale'][0];
        // Nei costi la legge conta anche il lavoro dei volontari iscritti nel registro
        $costi = $rendiconto->totali()['uscite'][0] + $rendiconto->daClassificare()['uscite'] + $volontari['valore'];
        // Basta una delle due: conta la più favorevole
        $quota = $ricavi <= 0 ? 0.0 : min(
            $entrate > 0 ? $ricavi * 100 / $entrate / SoglieDiLegge::DIVERSE_SU_ENTRATE : INF,
            $costi > 0 ? $ricavi * 100 / $costi / SoglieDiLegge::DIVERSE_SU_COSTI : INF,
        );
        $percento = fn (float $su): string => $su > 0 ? number_format($ricavi * 100 / $su, 1, ',', '.').'%' : 'non calcolabile';
        $ore = rtrim(rtrim(number_format($volontari['senza_tariffa'], 2, ',', '.'), '0'), ',');
        $lavoro = match (true) {
            $volontari['valore'] <= 0 && $volontari['senza_tariffa'] > 0 => "Nei costi la legge conta anche il lavoro dei volontari, che qui non c'è: {$ore} ore non hanno una tariffa. In «Valore delle ore» scrivi le tariffe, se mancano, e assegnale a queste ore.",
            $volontari['valore'] <= 0 => 'Nei costi la legge conta anche il lavoro dei volontari, che qui non c\'è: scrivi le tariffe in «Valore delle ore».',
            $volontari['senza_tariffa'] > 0 => 'Nei costi c\'è anche il lavoro dei volontari iscritti nel registro, '.$this->euro($volontari['valore']).", ma {$ore} ore non hanno ancora una tariffa.",
            default => 'Nei costi c\'è anche il lavoro dei volontari iscritti nel registro, '.$this->euro($volontari['valore']).'.',
        };

        return $this->voce('diverse', 'Attività diverse', $this->stato($quota),
            $this->euro($ricavi).': '.$percento($entrate).' delle entrate (limite 30%), '.$percento($costi).' dei costi (limite 66%)',
            ($quota > 1
                ? 'Entro 30 giorni dall\'approvazione del bilancio va segnalato all\'ufficio del RUNTS, e l\'anno dopo si deve rientrare. Prima controlla i costi. '
                : 'Basta rispettare una delle due percentuali. ').$lavoro);
    }

    /** @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string} */
    private function lavoratori(string $tipo, ?float $dipendenti): array
    {
        $volontari = VolontarioRegistro::query()->where('sezione', 'stabile')->whereDate('iniziato_il', '<=', today())
            ->where(fn (Builder $q) => $q->whereNull('cessato_il')->orWhereDate('cessato_il', '>', today()))->count();
        $limiti = [$volontari * SoglieDiLegge::LAVORATORI_SU_VOLONTARI / 100];
        $testo = 'I lavoratori non possono superare la metà dei volontari del registro.';
        $dato = 'oggi '.($volontari === 1 ? '1 volontario' : "{$volontari} volontari");
        if ($tipo === 'aps') {
            $soci = Socio::query()->where('stato', Socio::STATO_ATTIVO)->count();
            $limiti[] = $soci * SoglieDiLegge::LAVORATORI_SU_SOCI / 100;
            $testo = 'I lavoratori non possono superare la metà dei volontari del registro o il 20% dei soci. Qui basta rispettare uno dei due limiti.';
            $dato .= ", {$soci} soci";
        }
        if ($dipendenti === null) {
            return $this->voce('lavoratori_'.$tipo, 'Lavoratori e volontari', self::DATI_MANCANTI, $dato, $testo.' Scrivi qui sotto i dipendenti medi.');
        }
        $limite = max($limiti);

        return $this->voce('lavoratori_'.$tipo, 'Lavoratori e volontari', $dipendenti <= 0 ? self::OK : $this->stato($limite > 0 ? $dipendenti / $limite : INF),
            rtrim(rtrim(number_format($dipendenti, 2, ',', '.'), '0'), ',').' lavoratori, '.$dato, $testo.' Contano anche i collaboratori, che qui non ci sono.');
    }

    /** @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string} */
    private function soci(string $tipo): array
    {
        $soci = Socio::query()->where('stato', Socio::STATO_ATTIVO)->count();
        $minimo = SoglieDiLegge::SOCI_MINIMI;

        return $this->voce('soci_'.$tipo, 'Numero minimo di soci', $soci < $minimo ? self::SUPERATA : ($soci <= $minimo + 1 ? self::VICINA : self::OK),
            "{$soci} soci attivi oggi, minimo {$minimo}",
            'Servono almeno 7 persone o 3 associazioni dello stesso tipo. Se scendi sotto hai un anno per tornare al minimo, poi l\'ente viene cancellato dal RUNTS salvo passaggio a un\'altra sezione.');
    }

    /**
     * @param  array{0: string, 1: string}  $giorni
     * @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string}
     */
    private function contanti(array $giorni, bool $sport): array
    {
        $limite = $sport ? SoglieDiLegge::CONTANTI_SPORT : SoglieDiLegge::CONTANTI;
        $numero = Movimento::query()->delPeriodo(...$giorni)
            ->where('importo', '>=', $limite)->where(fn (Builder $q) => $q->where('metodo', 'like', '%contant%')->orWhere('metodo', 'like', '%cash%'))->count();

        return $this->voce($sport ? 'contanti_sport' : 'contanti', 'Pagamenti in contanti', $numero > 0 ? self::SUPERATA : self::OK,
            $numero === 1 ? '1 movimento in contanti da '.$this->euro($limite).' in su' : "{$numero} movimenti in contanti da ".$this->euro($limite).' in su',
            $sport
                ? 'Per le associazioni sportive incassi e pagamenti da 1.000 € in su devono passare dal conto o da altri mezzi tracciabili. Un movimento che riunisce gli incassi di più persone va bene, se ognuna ha pagato meno.'
                : 'Da 5.000 € in su non si può pagare né incassare in contanti, nemmeno dividendo la somma. Un movimento che riunisce gli incassi di più persone va bene, se ognuna ha pagato meno.');
    }

    private function stato(float $quota): string
    {
        // 2,4 / 3 in virgola mobile fa 0,79999…
        $quota = round($quota, 12);

        return $quota > 1 ? self::SUPERATA : ($quota >= self::AVVISO ? self::VICINA : self::OK);
    }

    private function euro(float|int $importo): string
    {
        return number_format($importo, floor($importo) == $importo ? 0 : 2, ',', '.').' €';
    }

    /** @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string} */
    private function voce(string $codice, string $nome, string $stato, string $dato, string $testo): array
    {
        return ['codice' => $codice, 'nome' => $nome, 'stato' => $stato, 'dato' => $dato, 'testo' => ucfirst($testo)] + SoglieDiLegge::norma($codice);
    }
}
