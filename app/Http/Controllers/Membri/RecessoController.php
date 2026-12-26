<?php

namespace App\Http\Controllers\Membri;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RichiestaRecesso;
use App\Services\Registro\RecessoOnline;
use App\Settings\RecessoSettings;
use App\Support\SocioInPagina;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * «Lascio l'associazione»: richiesta con password o link via email, e
 * ritiro. L'associazione arriva solo dalle rotte del sito.
 */
class RecessoController extends Controller
{
    /** Tentativi per persona ogni quarto d'ora, tra password e link. */
    private const TENTATIVI = 5;

    public function __construct(private readonly RecessoOnline $recesso) {}

    public function show(Request $request, ?Associazione $associazione = null): View
    {
        $pagina = SocioInPagina::da($request);
        abort_unless($this->recesso->visibile($pagina->socio), 404);
        $aperta = $this->recesso->aperta($pagina->socio);

        return view('membri.recesso', $pagina->vista() + [
            'impostazioni' => $pagina->associazione()->impostazioni(RecessoSettings::class),
            'aperta' => $aperta,
            'mia' => $aperta !== null && $pagina->scrittaDaMe($aperta->account_id, $aperta->da_tutore),
            'puoRitirare' => $aperta !== null && $this->recesso->puoRitirare($pagina, $aperta),
            'puoConfermare' => $pagina->puoConfermare(),
            'conPassword' => filled($this->impronta($pagina)),
            'conEmail' => $this->riceve($pagina),
        ]);
    }

    public function store(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        abort_unless($this->recesso->disponibile($pagina->socio), 404);
        abort_unless($pagina->puoConfermare(), 403);
        $conLink = $request->input('conferma') === 'link';
        $dati = $request->validate([
            'motivo' => ['nullable', 'string', 'max:2000'],
            'password' => [$conLink ? 'nullable' : 'required', 'string', 'max:200'],
        ]);

        $chiave = 'recesso:'.($pagina->account->id ?? $pagina->socio->id);
        if (RateLimiter::tooManyAttempts($chiave, self::TENTATIVI)) {
            throw ValidationException::withMessages(['password' => __('Troppi tentativi: riprova tra qualche minuto.')]);
        }
        RateLimiter::hit($chiave, 900);
        if ($conLink && ! $this->riceve($pagina)) {
            throw ValidationException::withMessages(['password' => __('Per confermare serve un indirizzo email che funziona: scrivi alla segreteria.')]);
        }
        if (! $conLink && ! Hash::check($dati['password'], (string) $this->impronta($pagina))) {
            throw ValidationException::withMessages(['password' => __('La password non è corretta.')]);
        }

        $richiesta = $this->recesso->chiedi($pagina, $dati['motivo'] ?? null, ! $conLink);

        return redirect($pagina->rotta('recesso'))->with(...match (true) {
            $richiesta === null => ['warning', __('C\'è già una richiesta aperta.')],
            $conLink => ['success', __('Ti abbiamo scritto un\'email: apri il link entro un\'ora per confermare.')],
            default => ['success', __('Richiesta inviata alla segreteria.')],
        });
    }

    public function ritira(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        $aperta = $this->recesso->aperta($pagina->socio);
        abort_unless($aperta === null || $this->recesso->puoRitirare($pagina, $aperta), 403);
        $fatto = $aperta !== null && $this->recesso->ritira($aperta);
        $url = $this->recesso->visibile($pagina->socio) ? $pagina->rotta('recesso') : $pagina->rotta('documenti');

        return redirect($url)->with($fatto ? 'success' : 'warning', $fatto ? __('Richiesta ritirata: non è cambiato niente.') : __('Non c\'è nessuna richiesta da ritirare.'));
    }

    /** Il link apre la pagina; a inviare la richiesta è il pulsante. */
    public function link(Request $request, string $richiesta): View
    {
        $richiesta = RichiestaRecesso::query()->withoutGlobalScopes()->findOrFail($richiesta);
        abort_unless($richiesta->autoreValido(), 404);

        return view('membri.recesso-da-link', [
            'richiesta' => $richiesta,
            'associazione' => $richiesta->associazione,
            'nome' => $richiesta->socio()->withoutGlobalScopes()->first()?->nome_completo,
            'indirizzo' => $request->fullUrl(),
        ]);
    }

    public function confermaLink(Request $request, string $richiesta): RedirectResponse
    {
        $fatto = $this->recesso->conferma(RichiestaRecesso::query()->withoutGlobalScopes()->findOrFail($richiesta));

        return redirect($request->fullUrl())->with($fatto ? 'success' : 'warning', $fatto ? __('Richiesta inviata alla segreteria.') : __('Questa richiesta non si può più confermare.'));
    }

    /** Il link parte solo verso un indirizzo che funziona, come in RichiestaRecesso::indirizzo(). */
    private function riceve(SocioInPagina $pagina): bool
    {
        return $pagina->account !== null ? filled($pagina->account->email) : filled($pagina->socio->email) && ! $pagina->socio->emailNonFunziona();
    }

    private function impronta(SocioInPagina $pagina): ?string
    {
        return $pagina->account !== null ? $pagina->account->password : $pagina->socio->password_hash;
    }
}
