<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Carica;
use App\Models\Evento;
use App\Models\PreferenzaRiepilogo;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RendicontoCassa;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Adempimenti\ControlloSoglie;
use App\Services\Backup\ArchiviBackup;
use App\Services\Backup\FuoriServer\CopiaFuoriServer;
use App\Services\Dashboard\PanoramicaDashboard;
use App\Services\Email\ControlloDominioPosta;
use App\Services\Sistema\StatoCron;
use App\Services\Tessere\AnnoSociale;
use App\Support\AccessoCheckin;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * Dashboard con statistiche.
     *
     * Vista tenant (utente con associazione o super_admin con tenant selezionato)
     * oppure vista globale (super_admin senza tenant): lo scoping è demandato
     * al global scope BelongsToAssociazione, che in vista globale non filtra.
     */
    public function index(Request $request, PanoramicaDashboard $panoramica, StatoCron $statoCron, ArchiviBackup $archivi, CopiaFuoriServer $copia): View
    {
        /** @var Utente $utente */
        $utente = $request->user();

        $oggi = OraItaliana::adesso()->startOfDay();

        $stats = [
            'total_soci' => Socio::query()->where('stato', '!=', Socio::STATO_NON_AMMESSO)->count(),
            'soci_attivi' => Socio::query()->where('stato', 'Attivo')->count(),
            'eventi_mese' => Evento::query()->nonAnnullati()
                ->whereBetween('data_evento', [$oggi->startOfMonth(), $oggi->endOfMonth()])
                ->count(),
            'quote_pagate' => Quota::query()
                ->whereNotNull('data_pagamento')
                ->where('anno', AnnoSociale::delTenant()->corrente())
                ->count(),
            'scadenze_imminenti' => Tessera::query()
                ->where('stato', 'Attiva')
                ->whereBetween('data_scadenza', [$oggi, $oggi->addDays(30)->endOfDay()])
                ->count(),
        ];

        // Null = riquadro nascosto a chi non ha niente a che fare con gli eventi
        $vedeEventi = $utente->can('viewAny', Evento::class);
        $prossimiEventi = $vedeEventi || AccessoCheckin::puoVedere($utente)
            ? Evento::query()->nonAnnullati()
                ->where('data_evento', '>=', $oggi)
                ->orderBy('data_evento')
                ->limit(5)
                ->get(['id', 'titolo', 'data_evento'])
            : null;

        // Card di context switch per il super_admin (associazioni attive)
        $associazioni = $utente->isSuperAdmin()
            ? Associazione::query()->where('attiva', true)->orderBy('nome')->get(['id', 'nome'])
            : collect();

        // Il cron è della piattaforma: lo vede (e lo può sistemare) solo il super admin
        $cronFermo = $utente->isSuperAdmin() && $statoCron->fermo();

        return view('dashboard.index', [
            'utente' => $utente,
            'stats' => $stats,
            'prossimiEventi' => $prossimiEventi,
            'associazioni' => $associazioni,
            'vistaGlobale' => $utente->isSuperAdmin() && blank(session('associazione_id')),
            'kpiPrenotazioni' => $vedeEventi ? $this->kpiPrenotazioni() : null,
            'caricheInScadenza' => $utente->can('viewAny', Carica::class) ? $this->caricheInScadenza() : null,
            'soglie' => $this->soglie($utente),
            'proponiRiepilogo' => PreferenzaRiepilogo::currentAssociazioneId() !== null && PreferenzaRiepilogo::query()->where('utente_id', $utente->id)->doesntExist(),
            'panoramica' => $panoramica->calcola($utente),
            'cronFermo' => $cronFermo,
            'avvisoBackup' => $utente->isSuperAdmin() ? $archivi->avviso() ?? $copia->avviso() : null,
            'dominioPostaCambiato' => $this->dominioPostaCambiato($utente),
            'cronUltimoBattito' => $cronFermo ? $statoCron->ultimoBattito() : null,
            'comandoCron' => $cronFermo ? $statoCron->comando() : null,
            'guidaCron' => StatoCron::GUIDA,
            'associazioniGlobali' => $utente->isSuperAdmin() && blank(session('associazione_id')) ? $panoramica->associazioni() : collect(),
        ]);
    }

    /**
     * Che cosa è cambiato nei record del dominio di posta all'ultimo controllo mensile.
     *
     * @return list<string>
     */
    private function dominioPostaCambiato(Utente $utente): array
    {
        if (blank(session('associazione_id')) || $utente->cannot('viewAny', SmtpSetting::class)) {
            return [];
        }
        $posta = SmtpSetting::query()->whereNotNull('controllo_dominio_il')->first();

        return $posta === null ? [] : (app(ControlloDominioPosta::class)->esito($posta)['cambiati'] ?? []);
    }

    /**
     * Soglie di legge vicine o superate, per chi vede il rendiconto.
     *
     * @return list<array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string, esercizio: string|null}>
     */
    private function soglie(Utente $utente): array
    {
        $associazione = Associazione::query()->find(session('associazione_id'));

        return $associazione !== null && $utente->can('viewAny', RendicontoCassa::class)
            ? app(ControlloSoglie::class)->daSeguire($associazione)
            : [];
    }

    /**
     * Mandati degli organi sociali in scadenza nei prossimi 90 giorni
     * (f.16 del piano vita sociale). Solo in vista tenant: in vista
     * globale super_admin la sezione non viene mostrata (null).
     *
     * @return Collection<int, Carica>|null
     */
    private function caricheInScadenza(): ?Collection
    {
        if (Carica::currentAssociazioneId() === null) {
            return null;
        }

        return Carica::query()
            ->inScadenza()
            ->with(['socio' => fn ($q) => $q->withTrashed()])
            ->orderBy('fine')
            ->get();
    }

    /**
     * KPI del sistema di prenotazione pubblico (docs/PIANO-PRENOTAZIONI.md,
     * sezione Admin). Calcolati SOLO in vista tenant e SOLO se il tenant
     * ha il frontend pubblico attivo; altrimenti null (sezione nascosta).
     *
     * @return array<string, mixed>|null
     */
    private function kpiPrenotazioni(): ?array
    {
        $tenantId = Evento::currentAssociazioneId();

        if ($tenantId === null) {
            return null; // vista globale super_admin: nessun KPI prenotazioni
        }

        $associazione = Associazione::query()->find($tenantId);

        if ($associazione === null || ! $associazione->frontend_pubblico_attivo) {
            return null;
        }

        // Riempimento dei prossimi 5 eventi pubblicati (posti confermati / capienza)
        $riempimento = Evento::query()->nonAnnullati()
            ->pubblicati()
            ->where('data_evento', '>=', OraItaliana::adesso())
            ->orderBy('data_evento')
            ->limit(5)
            ->get(['id', 'titolo', 'data_evento', 'capienza'])
            ->map(function (Evento $evento): array {
                $confermati = (int) Prenotazione::query()
                    ->where('evento_id', $evento->id)
                    ->confermate()
                    ->sum('posti');

                return [
                    'evento' => $evento,
                    'confermati' => $confermati,
                    'capienza' => $evento->capienza,
                    'percentuale' => $evento->capienza !== null && $evento->capienza > 0
                        ? (int) round(min(100, $confermati * 100 / $evento->capienza))
                        : null,
                ];
            });

        return [
            'confermate_30gg' => Prenotazione::query()
                ->confermate()
                ->where('created_at', '>=', now()->subDays(30))
                ->count(),
            'incasso_mese' => Prenotazione::incassato(Prenotazione::query(), [now()->startOfMonth(), now()->endOfMonth()]),
            'in_lista_attesa' => Prenotazione::query()
                ->where('stato', Prenotazione::STATO_LISTA_ATTESA)
                ->count(),
            'account_registrati' => Account::query()->count(),
            'riempimento' => $riempimento,
        ];
    }
}
