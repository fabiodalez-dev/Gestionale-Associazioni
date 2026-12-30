<?php

namespace App\Services\Operativita;

use App\Models\PassaggioConsegne;
use App\Models\Utente;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Route;

/**
 * Le pagine che una persona può aprire, lette dal suo menu (#378): stesse voci,
 * stessi permessi e stesse condizioni (modalità sportiva, corsi, plugin…), così
 * la ricerca non mostra pagine vietate e non resta indietro quando il menu cresce.
 */
class PagineDelMenu
{
    /** Parole con cui si cerca una pagina e che il menu non scrive. */
    private const SINONIMI = [
        'dashboard' => 'home pannello inizio',
        'attivita-admin.index' => 'attività admin promemoria task da fare todo',
        'soci.index' => 'anagrafica lista membri iscritti',
        'libro-soci.index' => 'registro elenco',
        'tessere.index' => 'tesseramento card',
        'campagna-rinnovi.index' => 'campagna rinnovi rinnovo tessere',
        'quote.index' => 'pagamenti incassi',
        'eventi.index' => 'manifestazioni',
        'calendario-eventi.index' => 'calendario eventi agenda mese',
        'documenti.index' => 'file archivio',
        'fascicolo.index' => 'revisore commercialista consulente zip giustificativi',
        'riunioni.index' => 'assemblee convocazioni consiglio elezioni',
        'scadenzario.index' => 'scadenze promemoria deadline termini',
        'protocollo.index' => 'corrispondenza pec raccomandate posta',
        'banca.index' => 'conto corrente movimenti bonifici riconciliazione',
        'prima-nota.index' => 'contabilità movimenti entrate uscite',
        'registro-volontari.index' => 'assicurazione volontari',
        'registro-modifiche.index' => 'audit log storico activity',
        'comunicazioni.index' => 'invia comunicazione email messaggio',
        'configurazioni.index' => 'configurazione associazione settings',
        'amministratori.index' => 'amministratori operatori admin',
        'export-import.index' => 'excel csv esporta importa',
        'backup.index' => 'copie di sicurezza ripristino',
        'webhook.index' => 'automazioni n8n',
        'api-keys.index' => 'token integrazioni',
    ];

    /** Pagine che si aprono da un'altra pagina e non hanno una voce nel menu: titolo, sezione, parole, permesso (o modello da guardare con la sua policy). */
    private const FUORI_DAL_MENU = [
        'soci.create' => ['Nuovo socio', 'Soci', 'crea iscrizione', 'soci.create'],
        'scadenze.index' => ['Scadenze', 'Attività', 'promemoria deadline', 'scadenze.view'],
        'verbali.index' => ['Verbali', 'Attività', 'assemblee consiglio delibere', 'verbali.view'],
        // Il solo permesso non basta: la policy esclude chi segue alcune sedi
        'passaggi-consegne.index' => ['Passaggi di consegne', 'Struttura', 'cambio cariche accessi incarichi', PassaggioConsegne::class],
    ];

    /** @return list<array{titolo: string, sezione: string, parole: string, url: string}> */
    public function per(Utente $utente): array
    {
        $sinonimi = [];
        foreach (self::SINONIMI as $rotta => $parole) {
            if (Route::has($rotta)) {
                $sinonimi[route($rotta)] = $parole;
            }
        }

        $menu = HTMLDocument::createFromString('<!DOCTYPE html>'.view('layouts.sidebar', ['utente' => $utente])->render(), LIBXML_NOERROR);
        $pagine = [];
        $sezione = '';
        foreach ($menu->querySelectorAll('.sidebar-heading, a.nav-link') as $voce) {
            $titolo = $this->testo($voce);
            if ($voce->classList->contains('sidebar-heading')) {
                $sezione = $titolo;

                continue;
            }
            $url = (string) $voce->getAttribute('href');
            // «#…» apre un gruppo di voci, o segna una pagina che ancora non c'è
            if ($titolo === '' || ! str_starts_with($url, url('/'))) {
                continue;
            }
            $gruppo = $voce->closest('.collapse')?->id;
            $apre = $gruppo === null ? null : $menu->querySelector('a[href="#'.$gruppo.'"]');
            $pagine[$url] ??= ['titolo' => $titolo, 'sezione' => $apre === null ? $sezione : $this->testo($apre), 'parole' => $sinonimi[$url] ?? '', 'url' => $url];
        }

        foreach (filled(session('associazione_id')) ? self::FUORI_DAL_MENU : [] as $rotta => [$titolo, $sezione, $parole, $permesso]) {
            if (Route::has($rotta) && (class_exists($permesso) ? $utente->can('viewAny', $permesso) : $utente->can($permesso))) {
                $pagine[route($rotta)] ??= ['titolo' => $titolo, 'sezione' => $sezione, 'parole' => $parole, 'url' => route($rotta)];
            }
        }

        return array_values($pagine);
    }

    /** Il testo della voce, senza il numero di cose da fare. */
    private function testo(Element $voce): string
    {
        $copia = $voce->cloneNode(true);
        assert($copia instanceof Element);
        foreach ($copia->querySelectorAll('.badge') as $numero) {
            $numero->remove();
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) $copia->textContent));
    }
}
