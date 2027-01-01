<?php

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Socio;
use App\Models\Tutela;
use App\Services\Asd\SchedeMinori;
use App\Support\OraItaliana;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TutelaAdminController extends Controller
{
    use AuthorizesRequests;

    public function index(Account $account): View
    {
        $this->authorize('gestisci', $account);

        return view('accounts.tutele', [
            'account' => $account,
            'tutele' => Tutela::forAssociazione($account->associazione_id)->where('account_id', $account->id)
                ->with('socio')->latest()->paginate(25),
            'minori' => Socio::forAssociazione($account->associazione_id)
                ->whereDate('data_nascita', '>', OraItaliana::giorno()->subYearsNoOverflow(18)->toDateString())
                ->whereDate('data_nascita', '<=', OraItaliana::oggi()->toDateString())
                ->where('id', '!=', $account->socio_id ?? '')
                ->orderBy('cognome')->orderBy('nome')->get(['id', 'nome', 'cognome', 'numero_socio']),
        ]);
    }

    public function store(Request $request, Account $account, SchedeMinori $schede): RedirectResponse
    {
        $this->authorize('gestisci', $account);

        $dati = $request->validate([
            'socio_id' => ['required', 'uuid'],
            'valida_dal' => ['required', 'date_format:Y-m-d'],
            'valida_al' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valida_dal'],
            'verificata' => ['accepted'],
        ]);

        DB::transaction(function () use ($request, $account, $dati, $schede): void {
            $account = Account::forAssociazione($account->associazione_id)->lockForUpdate()->findOrFail($account->id);
            $socio = Socio::forAssociazione($account->associazione_id)->lockForUpdate()->findOrFail($dati['socio_id']);

            // Il tutore apre la scheda riservata: chi non la può leggere non deve poterci arrivare registrandone uno
            if ($schede->attive($account->associazione) && $request->user()->cannot('leggiSchedaMinore', $socio)) {
                throw ValidationException::withMessages(['socio_id' => 'Con le schede dei minori accese, le tutele le registra chi ha il permesso «Schede riservate dei minori».']);
            }

            if (! $account->isAttivo() || ! $account->hasVerifiedEmail() || $account->socio_id === $socio->id) {
                throw ValidationException::withMessages(['socio_id' => 'Scegli un account attivo, verificato e distinto dal minore.']);
            }

            if (! $socio->isMinorenne() || $socio->data_nascita?->gt(OraItaliana::oggi())) {
                throw ValidationException::withMessages(['socio_id' => 'Il socio deve essere minorenne.']);
            }

            $sovrapposta = Tutela::forAssociazione($account->associazione_id)
                ->where('account_id', $account->id)->where('socio_id', $socio->id)->whereNull('revocata_at')
                ->where(fn ($query) => $query->whereNull('valida_al')->orWhereDate('valida_al', '>=', $dati['valida_dal']))
                ->when($dati['valida_al'] ?? null, fn ($query, $fine) => $query->whereDate('valida_dal', '<=', $fine))
                ->exists();
            if ($sovrapposta) {
                throw ValidationException::withMessages(['valida_dal' => 'Esiste già una tutela con un periodo sovrapposto.']);
            }

            $tutela = Tutela::create([
                'associazione_id' => $account->associazione_id,
                'account_id' => $account->id,
                'socio_id' => $socio->id,
                'valida_dal' => $dati['valida_dal'],
                'valida_al' => $dati['valida_al'] ?? null,
                'verificata_at' => now(),
                'creata_da' => $request->user()->id,
            ]);

            activity()->causedBy($request->user())->performedOn($tutela)->event('tutela_registrata')
                ->withProperties(['account_id' => $account->id, 'socio_id' => $socio->id,
                    'valida_dal' => $dati['valida_dal'], 'valida_al' => $dati['valida_al'] ?? null])
                ->log('Tutela registrata');
        });

        return back()->with('success', 'Tutela registrata.');
    }

    public function revoca(Request $request, Account $account, string $tutela): RedirectResponse
    {
        $this->authorize('gestisci', $account);

        $tutela = Tutela::forAssociazione($account->associazione_id)
            ->where('account_id', $account->id)->findOrFail($tutela);
        $revocate = Tutela::forAssociazione($account->associazione_id)->whereKey($tutela->id)->whereNull('revocata_at')
            ->update(['revocata_at' => now(), 'revocata_da' => $request->user()->id]);

        if ($revocate > 0) {
            activity()->causedBy($request->user())->performedOn($tutela)->event('tutela_revocata')
                ->withProperties(['account_id' => $account->id, 'socio_id' => $tutela->socio_id])
                ->log('Tutela revocata');
        }

        return back()->with('success', 'Tutela revocata.');
    }
}
