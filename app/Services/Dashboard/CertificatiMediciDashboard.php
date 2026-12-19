<?php

namespace App\Services\Dashboard;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Models\Utente;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Riquadro della bacheca con i certificati medici scaduti e in scadenza
 * (issue #101). Per ogni socio attivo conta solo l'ultimo certificato (la
 * scadenza più lontana): chi ha già caricato il rinnovo non compare. Sono
 * esclusi i soci esenti perché sotto i 6 anni e senza attività agonistica.
 *
 * Solo in vista tenant e per chi può vedere i documenti dei soci
 * (DocumentoSocioPolicy::viewAny): è un dato che riguarda la salute.
 */
class CertificatiMediciDashboard
{
    /** Righe mostrate nel riquadro; il resto è nel conteggio. */
    private const RIGHE = 6;

    /**
     * Dati del riquadro, null se non va mostrato.
     *
     * @return array{elenco: Collection<int, array{socio: Socio, scadenza: Carbon, giorni: int}>, altri: int, scaduti: int, in_scadenza: int, giorni_preavviso: int}|null
     */
    public function calcola(Utente $utente): ?array
    {
        $tenantId = DocumentoSocio::currentAssociazioneId();
        if ($tenantId === null || ! $utente->can('viewAny', DocumentoSocio::class)) {
            return null;
        }

        // Riquadro dei moduli sportivi: solo per ASD e SSD (#116)
        $associazione = Associazione::query()->find($tenantId);
        if ($associazione === null || ! $associazione->isSportiva()) {
            return null;
        }

        $impostazioni = $associazione->certificatiMedici();
        // La finestra "in scadenza" si apre con il primo promemoria dei certificati
        $giorni = max($impostazioni->promemoria ?: [DocumentoSocio::GIORNI_PREAVVISO_SCADENZA]);
        $oggi = now()->startOfDay();

        // Ultima scadenza per socio, già filtrata sulla finestra: una sola
        // query aggregata, i soci si caricano dopo in blocco (niente N+1).
        // Il confronto con le 23:59:59 regge sia "Y-m-d" sia "Y-m-d H:i:s".
        $scadenze = DocumentoSocio::query()
            ->whereIn('tipo_documento', DocumentoSocio::TIPI_CERTIFICATO_MEDICO)
            ->whereNotNull('data_scadenza')
            ->whereHas('socio', fn ($q) => $q->where('stato', Socio::STATO_ATTIVO))
            ->groupBy('socio_id')
            ->havingRaw('MAX(data_scadenza) <= ?', [$oggi->copy()->addDays($giorni)->format('Y-m-d 23:59:59')])
            ->selectRaw('socio_id, MAX(data_scadenza) as scadenza')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($riga) => [(string) $riga->socio_id => Carbon::parse($riga->scadenza)->startOfDay()]);

        $soci = $scadenze->isEmpty()
            ? collect()
            : Socio::query()->whereIn('id', $scadenze->keys())->get(['id', 'associazione_id', 'nome', 'cognome', 'data_nascita'])->keyBy('id');

        // Soci con un certificato agonistico: fanno attività agonistica e non sono esenti
        $agonisti = $scadenze->isEmpty()
            ? collect()
            : DocumentoSocio::query()
                ->whereIn('socio_id', $scadenze->keys())
                ->where('tipo_documento', DocumentoSocio::TIPO_CERTIFICATO_AGONISTICO)
                ->distinct()
                ->pluck('socio_id')
                ->map(fn ($id) => (string) $id)
                ->flip();

        $elenco = collect();
        foreach ($scadenze as $socioId => $scadenza) {
            $socio = $soci->get($socioId);
            // Esente alla scadenza, o oggi se è già passata (stesso criterio dei promemoria)
            if ($socio === null || $impostazioni->esente($socio, $scadenza->max($oggi), $agonisti->has($socioId))) {
                continue;
            }
            $elenco->push(['socio' => $socio, 'scadenza' => $scadenza, 'giorni' => (int) $oggi->diffInDays($scadenza, false)]);
        }
        $elenco = $elenco->sortBy(fn (array $riga) => $riga['scadenza']->timestamp)->values();

        // Con il controllo al check-in spento e nulla da segnalare il riquadro
        // resta nascosto: le associazioni che non gestiscono certificati non lo vedono
        if ($elenco->isEmpty() && ! $impostazioni->obbligatorio_checkin) {
            return null;
        }

        $scaduti = $elenco->filter(fn (array $riga) => $riga['giorni'] < 0)->count();

        return [
            'elenco' => $elenco->take(self::RIGHE)->values(),
            'altri' => max(0, $elenco->count() - self::RIGHE),
            'scaduti' => $scaduti,
            'in_scadenza' => $elenco->count() - $scaduti,
            'giorni_preavviso' => $giorni,
        ];
    }
}
