<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Controller;
use App\Http\Requests\Email\UpdateEmailTemplateRequest;
use App\Models\EmailTemplate;
use App\Services\Email\DefaultEmailTemplates;
use App\Services\Email\EmailHtmlSanitizer;
use App\Services\Email\EmailPlaceholders;
use App\Services\Tessere\InvioTessere;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class EmailTemplateController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', EmailTemplate::class);

        $associazioneId = (string) session('associazione_id');

        // Seed automatico dei default alla prima apertura della pagina
        // Chi usava già i template riceve qui solo quello nuovo della tessera
        DefaultEmailTemplates::seedFor($associazioneId, EmailTemplate::query()->exists() ? [InvioTessere::TEMPLATE] : null);

        $templates = EmailTemplate::query()
            ->get()
            ->sortBy(function (EmailTemplate $t) {
                $pos = array_search($t->codice, DefaultEmailTemplates::ORDER, true);

                return $pos === false ? PHP_INT_MAX : $pos;
            })
            ->values();

        // Template corrente da ?t=<codice>, default: primo della lista
        $requested = (string) $request->query('t', '');
        $current = $templates->firstWhere('codice', $requested) ?? $templates->first();

        $predefinito = $current !== null && $current->aggiornamentoDisponibile()
            ? DefaultEmailTemplates::all()[$current->codice]
            : null;

        return view('email.templates', [
            'templates' => $templates,
            'current' => $current,
            'placeholders' => EmailPlaceholders::forCodice($current?->codice),
            'nuovoPredefinito' => $predefinito,
            'differenze' => $predefinito !== null ? self::differenze((string) $current->corpo_html, $predefinito['corpo_html']) : [],
        ]);
    }

    /**
     * Sostituisce il template con il predefinito attuale (testo, oggetto e
     * nome), su richiesta esplicita. Lo stato attivo resta com'è.
     */
    public function ripristinaPredefinito(string $codice): RedirectResponse
    {
        $template = EmailTemplate::query()
            ->where('codice', $codice)
            ->firstOrFail();

        Gate::authorize('update', $template);

        $predefinito = DefaultEmailTemplates::all()[$template->codice] ?? null;
        abort_if($predefinito === null, 404);

        $template->update([
            'nome' => $predefinito['nome'],
            'oggetto' => $predefinito['oggetto'],
            'corpo_html' => $predefinito['corpo_html'],
            'corpo_json' => null,
            'default_hash' => DefaultEmailTemplates::hash($predefinito),
        ]);

        return redirect()
            ->route('email-templates.index', ['t' => $template->codice])
            ->with('success', 'Template "'.$template->nome.'" riportato al testo predefinito.');
    }

    /**
     * Differenze testuali semplici tra il corpo attuale e il nuovo
     * predefinito: tag tolti, una riga per blocco, righe tolte e aggiunte.
     *
     * @return list<array{tipo: '-'|'+'|' ', testo: string}>
     */
    private static function differenze(string $attuale, string $nuovo): array
    {
        $righe = static function (string $html): array {
            $testo = strip_tags((string) preg_replace('#<(?:br\s*/?|/p|/h[1-6]|/tr|/li|/div)>#i', "\n", $html));
            $testo = html_entity_decode($testo, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return array_values(array_filter(array_map('trim', explode("\n", $testo)), fn (string $r): bool => $r !== ''));
        };

        $prima = $righe($attuale);
        $dopo = $righe($nuovo);
        $out = [];
        foreach ($prima as $r) {
            $out[] = ['tipo' => in_array($r, $dopo, true) ? ' ' : '-', 'testo' => $r];
        }
        foreach ($dopo as $r) {
            if (! in_array($r, $prima, true)) {
                $out[] = ['tipo' => '+', 'testo' => $r];
            }
        }

        return $out;
    }

    public function update(UpdateEmailTemplateRequest $request, string $codice, EmailHtmlSanitizer $sanitizer): RedirectResponse
    {
        $template = EmailTemplate::query()
            ->where('codice', $codice)
            ->firstOrFail();

        Gate::authorize('update', $template);

        $data = $request->validated();

        $template->update([
            'oggetto' => $data['oggetto'],
            // Miglioramento 7: HTML sanitizzato centralmente con purifier
            'corpo_html' => $sanitizer->clean($data['corpo_html']),
            'corpo_json' => $data['corpo_json'] ?? null,
            'attivo' => $request->boolean('attivo'),
        ]);

        return redirect()
            ->route('email-templates.index', ['t' => $template->codice])
            ->with('success', 'Template "'.$template->nome.'" salvato con successo.');
    }
}
