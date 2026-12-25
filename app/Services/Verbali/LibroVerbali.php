<?php

namespace App\Services\Verbali;

use App\Jobs\PreparaLibroVerbali;
use App\Models\Associazione;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Services\Struttura\LogoAssociazione;
use Barryvdh\DomPDF\Facade\Pdf;
use DOMElement;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Frame;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;

/**
 * Libro dei verbali di un organo per un anno: un PDF solo, con indice e
 * pagine numerate. Può essere lungo: si prepara sulla coda delle stampe, in
 * una cartella che la pulizia dei temporanei cancella dopo un giorno.
 */
class LibroVerbali
{
    private const FILE = 'libro.pdf';

    public function __construct(
        private readonly PdfABlocchi $cartelle,
        private readonly StampaMassivaInCoda $lotti,
        private readonly FirmaVerbale $firme,
    ) {}

    /** @return Builder<Verbale> verbali del libro, in ordine di numero; quelli senza numero in fondo */
    public function verbali(string $associazioneId, string $organo, int $anno): Builder
    {
        return Verbale::allTenants()->where('associazione_id', $associazioneId)->where('tipo_riunione', $organo)
            // I verbali più vecchi non hanno numero né anno
            ->where(fn (Builder $q) => $q->where('anno', $anno)->orWhere(fn (Builder $v) => $v->whereNull('anno')->whereYear('data_riunione', $anno)))
            ->orderByRaw('numero is null')->orderBy('numero')->orderBy('data_riunione')->orderBy('id');
    }

    public function avvia(Utente $utente, string $associazioneId, string $organo, int $anno): void
    {
        $cartella = $this->cartelle->nuovaCartella();
        File::put($cartella.'/'.StampaMassivaInCoda::MANIFESTO, (string) json_encode([
            'utente_id' => $utente->id, 'associazione_id' => $associazioneId, 'organo' => $organo, 'anno' => $anno,
        ]));
        PreparaLibroVerbali::dispatch(basename($cartella), $utente->id)->onQueue(StampaMassivaInCoda::CODA);
    }

    /** @return array{utente_id: string, associazione_id: string, organo: string, anno: int}|null */
    public function manifesto(string $lotto): ?array
    {
        $percorso = $this->lotti->cartella($lotto).'/'.StampaMassivaInCoda::MANIFESTO;
        $dati = is_file($percorso) ? json_decode((string) File::get($percorso), true) : null;

        return is_array($dati) && isset($dati['utente_id'], $dati['associazione_id'], $dati['organo'], $dati['anno'])
            ? ['utente_id' => (string) $dati['utente_id'], 'associazione_id' => (string) $dati['associazione_id'], 'organo' => (string) $dati['organo'], 'anno' => (int) $dati['anno']]
            : null;
    }

    /** Percorso del PDF, null finché non è pronto o se è scaduto. */
    public function file(string $lotto): ?string
    {
        $file = $this->lotti->cartella($lotto).'/'.self::FILE;

        return is_file($file) ? $file : null;
    }

    /** @return string|null il link per scaricarlo, null se la cartella non c'è più */
    public function prepara(string $lotto): ?string
    {
        $manifesto = $this->manifesto($lotto);
        $associazione = $manifesto === null ? null : Associazione::query()->find($manifesto['associazione_id']);
        if ($manifesto === null || $associazione === null) {
            return null;
        }
        File::put($this->lotti->cartella($lotto).'/'.self::FILE, $this->pdf($associazione, $manifesto['organo'], $manifesto['anno']));

        return URL::temporarySignedRoute('verbali.libro.scarica', now()->addHours(PdfABlocchi::ORE_CONSERVAZIONE_TMP), ['lotto' => $lotto]);
    }

    public function pdf(Associazione $associazione, string $organo, int $anno): string
    {
        $verbali = $this->verbali($associazione->id, $organo, $anno)
            ->with(['approvatoDa', 'evento', 'media', 'firmatari.socio', 'firmatari.utente'])->get();
        $pdf = Pdf::loadView('documenti-verbali-scadenze.verbali.libro-pdf', [
            'associazione' => $associazione,
            'organo' => $organo,
            'anno' => $anno,
            'verbali' => $verbali,
            'dettagli' => $verbali->mapWithKeys(fn (Verbale $v): array => [$v->id => $this->firme->perPdf($v)])->all(),
            'daFirmare' => $verbali->mapWithKeys(fn (Verbale $v): array => [$v->id => $v->firmatari->filter(fn (VerbaleFirmatario $f): bool => $f->firmato_at === null)->count()])->all(),
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:60px; width:auto;'),
        ])->setPaper('a4')->setOption('isRemoteEnabled', false)->setOption('defaultFont', 'DejaVu Sans');
        $this->numeraPagine($pdf->getDomPDF());

        return $pdf->output();
    }

    /**
     * La pagina di ogni verbale si sa solo dopo l'impaginazione: durante si
     * segnano pagina di inizio e posto nell'indice, alla fine si scrive il
     * numero, senza impaginare due volte.
     */
    private function numeraPagine(Dompdf $dompdf): void
    {
        $inizio = [];
        $indice = [];
        $dompdf->setCallbacks([
            ['event' => 'begin_frame', 'f' => function (Frame $frame, Canvas $canvas) use (&$inizio, &$indice): void {
                $nodo = $frame->get_node();
                if (! $nodo instanceof DOMElement) {
                    return;
                }
                if ($nodo->hasAttribute('data-inizio')) {
                    $inizio[$nodo->getAttribute('data-inizio')] ??= $canvas->get_page_number();
                } elseif ($nodo->hasAttribute('data-indice')) {
                    $posto = $frame->get_padding_box();
                    $indice[$nodo->getAttribute('data-indice')] = [$canvas->get_page_number(), $posto['x'] + $posto['w'], $posto['y']];
                }
            }],
            ['event' => 'end_document', 'f' => function (int $pagina, int $pagine, Canvas $canvas, FontMetrics $caratteri) use (&$inizio, &$indice): void {
                $font = (string) $caratteri->getFont('DejaVu Sans');
                $scrivi = function (string $testo, float $destra, float $alto) use ($canvas, $caratteri, $font): void {
                    $canvas->text($destra - $caratteri->getTextWidth($testo, $font, 8), $alto, $testo, $font, 8);
                };
                $scrivi("Pagina {$pagina} di {$pagine}", $canvas->get_width() - 40, $canvas->get_height() - 34);
                foreach ($indice as $verbale => [$paginaIndice, $destra, $alto]) {
                    if ($paginaIndice === $pagina && isset($inizio[$verbale])) {
                        $scrivi((string) $inizio[$verbale], $destra - 4, $alto + 4);
                    }
                }
            }],
        ]);
    }
}
