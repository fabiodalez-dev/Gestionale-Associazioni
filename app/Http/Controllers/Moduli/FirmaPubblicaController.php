<?php

namespace App\Http\Controllers\Moduli;

use App\Http\Controllers\Controller;
use App\Models\FirmaDocumento;
use App\Services\Moduli\FirmaConCodice;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Pagina di firma, aperta dal link personale ricevuto via email.
 */
class FirmaPubblicaController extends Controller
{
    public function __construct(private readonly FirmaConCodice $firme) {}

    public function show(string $firma): View
    {
        $firma = $this->trova($firma);

        // Anche le azioni portano la firma del link, con la stessa scadenza
        $scade = $firma->richiesta?->scade_il->copy()->addDay()->endOfDay() ?? now();

        return view('firma', [
            'firma' => $firma,
            'richiesta' => $firma->richiesta,
            'associazione' => $firma->associazione,
            'telefono' => $this->firme->telefono($firma),
            'documento' => URL::temporarySignedRoute('firma.documento', $scade, ['firma' => $firma->id]),
            'azione' => fn (string $nome) => URL::temporarySignedRoute('firma.'.$nome, $scade, ['firma' => $firma->id]),
        ]);
    }

    public function documento(string $firma): Response
    {
        return response($this->trova($firma)->richiesta?->contenuto() ?? abort(404), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="documento.pdf"', 'Cache-Control' => 'private, no-store']);
    }

    public function codice(Request $request, string $firma): RedirectResponse
    {
        $firma = $this->aperta($firma);
        $canale = $this->conErroriNellaPagina($firma, function () use ($request, $firma): string {
            $dati = $request->validate(['canale' => ['required', 'in:email,sms']]);
            $this->firme->mandaCodice($firma, $dati['canale']);

            return $dati['canale'];
        });

        return redirect()->to($firma->link())->with('success', $canale === 'sms' ? 'Codice inviato per SMS.' : 'Codice inviato per email.');
    }

    public function firma(Request $request, string $firma): RedirectResponse
    {
        $firma = $this->aperta($firma);
        $this->conErroriNellaPagina($firma, function () use ($request, $firma): void {
            /** @var array{codice: string, firmatario: string, in_qualita_di: string} $dati */
            $dati = $request->validate([
                'codice' => ['required', 'digits:6'],
                'firmatario' => ['required', 'string', 'max:150'],
                'in_qualita_di' => ['required', Rule::in(array_keys(FirmaDocumento::QUALITA))],
                'letto' => ['accepted'],
            ], ['letto.accepted' => 'Conferma di aver letto il documento.'], ['firmatario' => 'nome e cognome', 'in_qualita_di' => 'qualità']);
            $this->firme->firma($firma, $dati, $request);
        });

        return redirect()->to($firma->link())->with('success', 'Documento firmato.');
    }

    public function rifiuta(string $firma): RedirectResponse
    {
        $firma = $this->aperta($firma);
        $firma->update(['rifiutato_il' => now(), 'codice' => null]);

        return redirect()->to($firma->link())->with('success', 'Hai rifiutato la firma.');
    }

    /**
     * Gli errori tornano alla pagina della firma. La pagina non manda il
     * referrer, quindi Laravel tornerebbe all'ultima aperta, che è il PDF.
     *
     * @template T
     *
     * @param  Closure(): T  $azione
     * @return T
     */
    private function conErroriNellaPagina(FirmaDocumento $firma, Closure $azione): mixed
    {
        try {
            return $azione();
        } catch (ValidationException $e) {
            throw $e->redirectTo($firma->link());
        }
    }

    /** Il link firmato è la credenziale: la pagina non dipende da chi è collegato. */
    private function trova(string $id): FirmaDocumento
    {
        return FirmaDocumento::allTenants()->with(['richiesta' => fn ($q) => $q->withoutGlobalScopes(), 'socio' => fn ($q) => $q->withoutGlobalScopes(), 'associazione'])->findOrFail($id);
    }

    private function aperta(string $id): FirmaDocumento
    {
        $firma = $this->trova($id);
        abort_unless($firma->aperta(), 404);

        return $firma;
    }
}
