<?php

namespace App\Services\Attestati;

use App\Models\Associazione;
use App\Models\AttestatoPartecipazione;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Socio;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Email\EmailService;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Verifica\DocumentoVerificaService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Attestati di partecipazione a un evento o a un corso, solo ai soci che
 * risultano presenti. Presente a un evento è chi sta tra i partecipanti
 * «Confermato» (i check-in dei soci finiscono lì); per un corso contano le
 * lezioni svolte, con il minimo che scrive l'associazione.
 */
class AttestatiPartecipazione
{
    /** Attestati in un solo scarico: oltre, la pagina li divide in gruppi. */
    public const PER_SCARICO = 500;

    private const PER_BLOCCO = 50;

    private const GIORNI_LINK = 30;

    public function __construct(
        private readonly DocumentoVerificaService $verifiche,
        private readonly PdfABlocchi $pdf,
        private readonly EmailService $email,
    ) {}

    /**
     * Lezioni già svolte di un corso; per un evento, l'evento stesso se è finito.
     * Ciò che è stato annullato non si è svolto, anche se la data è passata.
     *
     * @return Builder<Evento>
     */
    public function svolti(Evento|Corso $attivita): Builder
    {
        // Gli orari degli eventi sono scritti in ora italiana, senza fuso
        $adesso = now('Europe/Rome')->toDateTimeString();

        return Evento::query()->withoutGlobalScope('sede')->nonAnnullati()
            ->where('associazione_id', $attivita->associazione_id)
            ->where($attivita instanceof Corso ? 'corso_id' : 'id', $attivita->id)
            ->when($attivita instanceof Corso, fn (Builder $q) => $q->where('stato_pubblicazione', '!=', Evento::STATO_BOZZA))
            ->whereRaw('COALESCE(data_fine, data_evento) < ?', [$adesso]);
    }

    /**
     * Soci che hanno diritto all'attestato, nel perimetro di chi guarda.
     *
     * @return Builder<Socio>
     */
    public function presenti(Evento|Corso $attivita): Builder
    {
        $minimo = $attivita instanceof Corso ? max(1, (int) ($attivita->attestato['minimo'] ?? 1)) : 1;

        return Socio::query()->where('soci.associazione_id', $attivita->associazione_id)->whereIn('soci.id', EventoPartecipante::query()->withoutGlobalScopes()
            ->where('associazione_id', $attivita->associazione_id)
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->whereIn('evento_id', $this->svolti($attivita)->select('id'))
            ->groupBy('socio_id')
            ->havingRaw('COUNT(DISTINCT evento_id) >= '.$minimo)
            ->select('socio_id'));
    }

    /**
     * Presenti che non hanno ancora un attestato valido.
     *
     * @return Builder<Socio>
     */
    public function daRilasciare(Evento|Corso $attivita): Builder
    {
        return $this->presenti($attivita)->whereNotIn('soci.id', AttestatoPartecipazione::query()->withoutGlobalScopes()
            ->where($this->chiave($attivita), $attivita->id)->where('valido', true)->select('socio_id'));
    }

    /**
     * Attestati di un evento o di un corso, anche annullati, nel perimetro di chi guarda.
     *
     * @return Builder<AttestatoPartecipazione>
     */
    public function rilasciati(Evento|Corso $attivita): Builder
    {
        return AttestatoPartecipazione::query()->where($this->chiave($attivita), $attivita->id)->whereHas('socio');
    }

    /**
     * Attestati validi di un socio, dal più recente.
     *
     * @return Builder<AttestatoPartecipazione>
     */
    public function delSocio(Socio $socio): Builder
    {
        return AttestatoPartecipazione::query()->withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)->where('socio_id', $socio->id)
            ->where('valido', true)->orderByDesc('data_al')->orderByDesc('id');
    }

    /** Rilascia l'attestato a un socio, o a tutti i presenti che non ce l'hanno. Ritorna quanti. */
    public function rilascia(Evento|Corso $attivita, ?string $socioId = null): int
    {
        return DB::transaction(function () use ($attivita, $socioId): int {
            // Due rilasci insieme si mettono in fila: il secondo trova già gli attestati del primo
            $attivita = $attivita instanceof Corso
                ? Corso::query()->lockForUpdate()->findOrFail($attivita->id)
                : Evento::query()->lockForUpdate()->findOrFail($attivita->id);
            $modello = $attivita->attestato;
            if ($modello === null) {
                throw ValidationException::withMessages(['attestati' => 'Prima prepara il modello dell\'attestato.']);
            }
            $periodo = $this->svolti($attivita)->toBase()->selectRaw('MIN(data_evento) as dal, MAX(COALESCE(data_fine, data_evento)) as al')->first();
            if ($periodo?->dal === null) {
                throw ValidationException::withMessages(['attestati' => $attivita instanceof Corso ? 'Non ci sono ancora lezioni svolte.' : 'L\'evento non è ancora finito.']);
            }

            $rilasciati = 0;
            foreach ($this->daRilasciare($attivita)->when($socioId, fn (Builder $q) => $q->whereKey($socioId))->lazyById(200, 'soci.id', 'id') as $socio) {
                $attestato = AttestatoPartecipazione::create([
                    'associazione_id' => $attivita->associazione_id,
                    'socio_id' => $socio->id,
                    $this->chiave($attivita) => $attivita->id,
                    'titolo' => $modello['titolo'],
                    'ore' => $modello['ore'],
                    'testo' => $modello['testo'],
                    'firmatario' => $modello['firmatario'],
                    'ruolo_firmatario' => $modello['ruolo'],
                    'data_dal' => substr((string) $periodo->dal, 0, 10),
                    'data_al' => substr((string) $periodo->al, 0, 10),
                ]);
                $this->verifiche->perAttestatoPartecipazione($attestato, $socio);
                $rilasciati++;
            }

            return $rilasciati;
        });
    }

    /** L'attestato non vale più: il codice stampato lo dice a chi lo controlla. */
    public function annulla(AttestatoPartecipazione $attestato): void
    {
        DB::transaction(function () use ($attestato): void {
            $attestato = AttestatoPartecipazione::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($attestato->id);
            if ($attestato->valido) {
                $attestato->update(['valido' => null, 'annullato_il' => now()]);
                $this->verifiche->annullaPerOrigine($attestato);
            }
        });
    }

    /**
     * Mette in coda l'email con il link a chi non l'ha ancora ricevuta.
     *
     * @return array{inviate: int, senza_email: int}
     */
    public function invia(Evento|Corso $attivita, Associazione $associazione): array
    {
        if (! $this->email->isConfigured($associazione)) {
            throw ValidationException::withMessages(['attestati' => 'Configura prima il server di posta: le email non possono partire.']);
        }

        $esito = ['inviate' => 0, 'senza_email' => 0];
        foreach ($this->rilasciati($attivita)->where('valido', true)->whereNull('inviato_il')->with('socio')->lazyById(200) as $attestato) {
            $indirizzo = $attestato->socio !== null ? SollecitoQuoteService::indirizzo($attestato->socio) : null;
            if ($indirizzo === null) {
                $esito['senza_email']++;

                continue;
            }
            $esito['inviate'] += DB::transaction(function () use ($attestato, $associazione, $indirizzo): int {
                // La riga la prende un solo invio: due clic non mandano due email
                $presa = AttestatoPartecipazione::query()->whereKey($attestato->id)->where('valido', true)->whereNull('inviato_il')->update(['inviato_il' => now()]);
                if ($presa === 1) {
                    $this->accoda($attestato, $attestato->socio, $associazione, $indirizzo);
                }

                return $presa;
            });
        }

        return $esito;
    }

    private function accoda(AttestatoPartecipazione $attestato, Socio $socio, Associazione $associazione, string $indirizzo): void
    {
        $link = URL::temporarySignedRoute('attestati.scarica', now()->addDays(self::GIORNI_LINK), ['attestato' => $attestato->id]);

        $this->email->queueEmail(
            $associazione->id,
            $indirizzo,
            $indirizzo === $socio->email ? $socio->nome_completo : (string) ($socio->tutore_nome ?: $indirizzo),
            'Attestato di partecipazione: '.$attestato->titolo,
            '<p>Buongiorno,</p>'
                .'<p>è pronto l\'attestato di partecipazione di <strong>'.e($socio->nome_completo).'</strong>: '.e($attestato->titolo).', '.e($attestato->periodo()).'.</p>'
                .'<p><a href="'.e($link).'" style="display:inline-block;padding:10px 18px;background:#0D9488;color:#fff;border-radius:6px;text-decoration:none;">Scarica l\'attestato</a></p>'
                .'<p>Il link vale '.self::GIORNI_LINK.' giorni. Dopo, l\'attestato resta nell\'area riservata.</p>'
                .'<p>'.e($associazione->nome).'</p>',
            $socio->id,
        );
    }

    /**
     * Il PDF di uno o più attestati, uno per pagina; oltre un blocco, uno ZIP.
     *
     * @param  Builder<AttestatoPartecipazione>  $attestati  query ordinata
     */
    public function scarica(Associazione $associazione, Builder $attestati, string $nome): Response
    {
        $comuni = ['associazione' => $associazione, 'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:60px; width:auto;')];
        $righe = $attestati->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])->get();

        $blocchi = function () use ($righe, $comuni) {
            foreach ($righe->chunk(self::PER_BLOCCO) as $blocco) {
                yield $comuni + ['pagine' => $blocco->map(function (AttestatoPartecipazione $attestato): array {
                    $verifica = $this->verifiche->perAttestatoPartecipazione($attestato, $attestato->socio);

                    return [
                        'attestato' => $attestato,
                        'socio' => $attestato->socio,
                        'codice' => $verifica->codice_formattato,
                        'url' => $this->verifiche->url($verifica),
                        'qr' => $this->verifiche->qrPdf($verifica),
                    ];
                })->values()];
            }
        };

        return $this->pdf->rispondi($blocchi(), 'attestati.pdf', $nome, ['orientation' => 'landscape']);
    }

    private function chiave(Evento|Corso $attivita): string
    {
        return $attivita instanceof Corso ? 'corso_id' : 'evento_id';
    }
}
