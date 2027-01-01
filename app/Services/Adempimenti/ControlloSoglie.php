<?php

namespace App\Services\Adempimenti;

use App\Models\Associazione;
use App\Models\Movimento;
use App\Models\RendicontoCassa;
use App\Models\Socio;
use App\Models\VolontarioRegistro;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\EntratePerNatura;
use App\Services\Economia\RendicontoPerCassa;
use App\Services\VolontariTurni\ValoreVolontariato;
use App\Settings\EnteSettings;
use App\Support\ModalitaAsdAttiva;
use App\Support\OraItaliana;
use App\Support\SoglieDiLegge;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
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

    /** Non è un limite ma una scelta da rivedere con il consulente. */
    public const DA_VERIFICARE = 'da_verificare';

    /** Da qui in su la soglia è vicina. */
    private const AVVISO = 0.8;

    private const SEGNALE = 'È un segnale da portare al consulente, non un verdetto.';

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
        $voci = [...$voci, ...$this->fiscali($associazione, $anno)];
        $voci[] = $this->contanti($calendario->giorni($anno), self::sportiva($associazione));

        return $voci;
    }

    /**
     * Segnali fiscali da portare al consulente, secondo il tipo di ente e il
     * regime indicato.
     *
     * @return list<array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string}>
     */
    public function fiscali(Associazione $associazione, int $anno): array
    {
        $ente = $associazione->impostazioni(EnteSettings::class);
        $calendario = CalendarioEsercizi::per($associazione);
        // Prima le regole fiscali del Terzo settore non c'erano, e la 398 si poteva usare
        $terzoSettore = $ente->terzoSettore() && $calendario->dal($anno)->toDateString() > SoglieDiLegge::FISCO_TERZO_SETTORE_DOPO;
        $forfettario = $terzoSettore && $ente->tipo !== 'ets' && $ente->regime_fiscale === 'forfettario';
        $legge398 = $ente->regime_fiscale === 'legge_398';
        if (! $terzoSettore && ! $legge398) {
            return [];
        }

        $entrate = new EntratePerNatura(...$calendario->giorni($anno));
        $prima = fn (): EntratePerNatura => new EntratePerNatura(...$calendario->giorni($anno - 1));
        $voci = [];
        if ($terzoSettore) {
            $voci[] = $this->enteCommerciale($entrate, $ente->regime_fiscale, $calendario->finito($anno));
        }
        if ($forfettario) {
            $voci[] = $this->forfettario($entrate, $prima(), $calendario, $anno);
        }
        if ($legge398) {
            $voci[] = $terzoSettore
                ? $this->voce('legge_398_runts', 'Regime della legge 398', self::DA_VERIFICARE, 'L\'ente è iscritto al RUNTS e ha scelto la legge 398',
                    'I due regimi non stanno insieme: la legge 398 non si applica agli enti del Terzo settore, imprese sociali a parte. Per questo qui non c\'è il conto dei 400.000 €. '.self::SEGNALE)
                : $this->legge398($entrate, $prima(), $calendario, $anno);
        }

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
        $diOggi = fn (array $v): bool => preg_match('/^(soci|lavoratori|contanti|legge_398_runts)/', $v['codice']) === 1;
        $finito = array_filter($this->calcola($associazione, $anno - 1), fn (array $v) => $v['stato'] === self::SUPERATA && ! $diOggi($v)
            // Queste guardano già anche l'anno prima
            && ! in_array($v['codice'], ['forfettario', 'legge_398'], true));
        $corrente = array_filter($this->calcola($associazione, $anno), fn (array $v) => in_array($v['stato'], [self::VICINA, self::SUPERATA, self::DA_VERIFICARE], true));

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
        $volontari = VolontarioRegistro::query()->where('sezione', 'stabile')->whereDate('iniziato_il', '<=', OraItaliana::giorno())
            ->where(fn (Builder $q) => $q->whereNull('cessato_il')->orWhereDate('cessato_il', '>', OraItaliana::giorno()))->count();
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

    /** @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string} */
    private function enteCommerciale(EntratePerNatura $entrate, string $regime, bool $finito): array
    {
        $quota = fn (float $commerciali, float $altre): float => $commerciali <= 0 ? 0.0 : ($altre > 0 ? $commerciali / $altre : INF);
        $testo = 'Se in un periodo d\'imposta le entrate commerciali superano le altre, l\'ente può diventare «commerciale» per il fisco, qualunque cosa dica lo statuto. '
            .'La legge lascia fuori le sponsorizzazioni fatte secondo le regole delle attività diverse, e conta fra le non commerciali anche il valore dei servizi dati gratis: qui non succede. '
            .'Se cambia la qualifica ci sono tre mesi per l\'inventario dei beni (art. 87, comma 7); da quando vale il cambio lo dice il consulente (art. 79, comma 5-ter). '
            .($regime === 'nessuna' && $entrate->commerciali > 0 ? 'Avete indicato «nessuna attività commerciale», ma ci sono entrate segnate come commerciali. ' : '')
            .($finito ? '' : 'L\'esercizio è in corso: il confronto può ancora cambiare. ');

        return $this->voce('ente_commerciale', 'Entrate commerciali e non commerciali',
            $this->statoCon($quota($entrate->commerciali, $entrate->istituzionali + $entrate->daAssegnare), $quota($entrate->commerciali + $entrate->daAssegnare, $entrate->istituzionali)),
            $this->euro($entrate->commerciali).' commerciali, '.$this->euro($entrate->istituzionali).' non commerciali',
            $testo.$this->daAssegnare($entrate).self::SEGNALE);
    }

    /** @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string} */
    private function forfettario(EntratePerNatura $entrate, EntratePerNatura $prima, CalendarioEsercizi $calendario, int $anno): array
    {
        $limite = SoglieDiLegge::FORFETTARIO;
        // Un esercizio più corto o più lungo si riporta a dodici mesi; quello in corso non si stima
        $annuo = fn (float $ricavi, int $a): float => $this->mesi($calendario, $a) === 12 ? $ricavi : round($ricavi * 12 / $this->mesi($calendario, $a), 2);
        [$precedente, $corrente] = [$annuo($prima->commerciali, $anno - 1), $annuo($entrate->commerciali, $anno)];
        $ragguagliati = $this->mesi($calendario, $anno - 1) !== 12 || $this->mesi($calendario, $anno) !== 12 ? ' Gli importi degli esercizi di durata diversa sono riportati a dodici mesi.' : '';

        return $this->voce('forfettario', 'Regime forfettario di ODV e APS',
            $this->statoCon(max($precedente, $corrente) / $limite, max($annuo($prima->commerciali + $prima->daAssegnare, $anno - 1), $annuo($entrate->commerciali + $entrate->daAssegnare, $anno)) / $limite),
            "Ricavi commerciali del {$calendario->etichetta($anno - 1)}, che contano per il {$calendario->etichetta($anno)}: ".$this->euro($precedente).', limite '.$this->euro($limite).". Ricavi del {$calendario->etichetta($anno)}, che contano per l'anno dopo: ".$this->euro($corrente),
            match (true) {
                $precedente > $limite => "Con i ricavi del {$calendario->etichetta($anno - 1)} il forfettario potrebbe non valere per il {$calendario->etichetta($anno)}. ",
                $corrente > $limite => 'Il limite dell\'anno è superato: il forfettario potrebbe non valere più dall\'anno prossimo. ',
                default => 'Il forfettario vale se i ricavi commerciali del periodo precedente non superano il limite. Chi lo supera esce dall\'anno dopo. ',
            }.'Chi ha cominciato durante l\'anno deve riportare i ricavi all\'anno intero.'.$ragguagliati.' '.$this->daAssegnare($entrate, $prima).self::SEGNALE);
    }

    /** @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string} */
    private function legge398(EntratePerNatura $entrate, EntratePerNatura $prima, CalendarioEsercizi $calendario, int $anno): array
    {
        $limite = SoglieDiLegge::REGIME_398;
        $nome = fn (string $mese): string => Carbon::parse($mese.'-01')->locale('it')->translatedFormat('F Y');
        $progressivo = 0.0;
        $superato = null;
        $mesi = [];
        foreach ($entrate->mesi as $mese => $importo) {
            $progressivo = round($progressivo + $importo, 2);
            $mesi[] = $nome($mese).' '.$this->euro($progressivo);
            $superato ??= $progressivo > $limite ? $mese : null;
        }

        return $this->voce('legge_398', 'Regime della legge 398',
            $this->statoCon(max($prima->commerciali, $entrate->commerciali) / $limite, max($prima->commerciali + $prima->daAssegnare, $entrate->commerciali + $entrate->daAssegnare) / $limite),
            'Proventi commerciali del '.$calendario->etichetta($anno).': '.$this->euro($entrate->commerciali).', limite '.$this->euro($limite).". Nel {$calendario->etichetta($anno - 1)}: ".$this->euro($prima->commerciali),
            match (true) {
                $superato !== null => 'Il limite risulta superato in '.$nome($superato).': da '.$nome(Carbon::parse($superato.'-01')->addMonth()->format('Y-m')).' il regime potrebbe non valere più. ',
                $prima->commerciali > $limite => "Nel {$calendario->etichetta($anno - 1)} il limite risulta superato: per il {$calendario->etichetta($anno)} il regime potrebbe non valere. ",
                default => 'Chi supera il limite durante l\'anno esce dal regime dal mese dopo. ',
            }.($mesi === [] ? '' : 'Totale mese per mese: '.implode(', ', $mesi).'. ').$this->daAssegnare($entrate, $prima).self::SEGNALE);
    }

    /** Mesi dell'esercizio: dodici, tranne quando cambia il mese di inizio. */
    private function mesi(CalendarioEsercizi $calendario, int $anno): int
    {
        $dopo = $calendario->al($anno)->addDay();

        return ($dopo->year - $calendario->dal($anno)->year) * 12 + $dopo->month - $calendario->dal($anno)->month;
    }

    /** Le entrate senza natura non si contano da nessuna parte: lo si dice. */
    private function daAssegnare(EntratePerNatura ...$periodi): string
    {
        $numero = array_sum(array_map(fn (EntratePerNatura $e) => $e->numeroDaAssegnare, $periodi));
        if ($numero === 0) {
            return '';
        }

        return ($numero === 1 ? '1 movimento' : "{$numero} movimenti").' per '.$this->euro(array_sum(array_map(fn (EntratePerNatura $e) => $e->daAssegnare, $periodi)))
            .' senza una natura scelta: qui non '.($numero === 1 ? 'conta' : 'contano').' da nessuna parte. ';
    }

    /**
     * Stato con ciò che è certo; se le entrate senza natura possono cambiarlo
     * mancano dei dati.
     */
    private function statoCon(float $certa, float $possibile): string
    {
        return $this->stato($certa) === self::OK && $this->stato($possibile) !== self::OK ? self::DATI_MANCANTI : $this->stato($certa);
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
