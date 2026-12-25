<?php

namespace App\Services\Prenotazioni;

use App\Models\CategoriaMovimento;
use App\Models\EstrattoContoRiga;
use App\Models\Movimento;
use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use App\Models\Ricevuta;
use App\Models\RimborsoPrenotazione;
use App\Models\Utente;
use App\Services\Economia\EstrattoContoService;
use App\Services\Economia\PrimaNotaService;
use App\Services\Verifica\DocumentoVerificaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rimborsi degli eventi annullati o rinviati. Il gestionale tiene l'elenco e
 * le scritture; il denaro lo restituisce l'associazione, a mano o chiedendolo
 * al gateway (RimborsiOnline). L'incasso non si tocca: il rimborso è un'uscita
 * con la sua data, così un esercizio già chiuso resta com'è.
 */
class RimborsiPrenotazioni
{
    public function __construct(
        private readonly PrimaNotaService $primaNota,
        private readonly EstrattoContoService $estrattoConto,
        private readonly DocumentoVerificaService $verifiche,
    ) {}

    /**
     * Mette fra i rimborsi da fare ciò che la prenotazione ha versato e non è
     * ancora in elenco. Da chiamare sotto il lock della prenotazione.
     *
     * @return int rimborsi aggiunti
     */
    public function prepara(Prenotazione $prenotazione, string $motivo): int
    {
        $parziali = $prenotazione->pagamenti()->withoutGlobalScopes()->get();
        $versamenti = $parziali->isNotEmpty()
            ? $parziali->whereNotNull('pagato_at')
            : collect($prenotazione->pagata_at !== null ? [$prenotazione] : []);

        return $versamenti->filter(function (Prenotazione|PagamentoPrenotazione $versamento) use ($prenotazione, $motivo): bool {
            if ($versamento->getImporto() <= 0) {
                return false;
            }

            return RimborsoPrenotazione::query()->withoutGlobalScopes()->firstOrCreate(['versamento_id' => $versamento->getKey()], [
                'associazione_id' => $prenotazione->associazione_id,
                'sede_id' => $prenotazione->evento()->withoutGlobalScopes()->value('sede_id'),
                'evento_id' => $prenotazione->evento_id,
                'prenotazione_id' => $prenotazione->id,
                'pagamento_prenotazione_id' => $versamento instanceof PagamentoPrenotazione ? $versamento->id : null,
                'importo' => $versamento->getImporto(),
                'motivo' => $motivo,
            ])->wasRecentlyCreated;
        })->count();
    }

    /**
     * Segna restituito un rimborso, una volta sola: uscita in prima nota alla
     * data indicata (oggi, se quell'esercizio è chiuso), storno del pagamento
     * nell'estratto conto del socio e ricevuta non più valida alla verifica.
     *
     * @throws ValidationException
     */
    public function segnaFatto(RimborsoPrenotazione $rimborso, string $data, string $metodo, ?string $nota, ?Utente $utente): Movimento
    {
        return DB::transaction(function () use ($rimborso, $data, $metodo, $nota, $utente): Movimento {
            $bloccato = $this->blocca($rimborso);
            if ($bloccato->stato === RimborsoPrenotazione::FATTO) {
                throw ValidationException::withMessages(['rimborso' => 'Questo rimborso è già stato segnato come fatto.']);
            }
            if ($bloccato->inMano()) {
                throw ValidationException::withMessages(['rimborso' => 'Il rimborso online è in corso: aspetta di sapere com\'è finito.']);
            }
            $prenotazione = $bloccato->prenotazione()->withoutGlobalScopes()->firstOrFail();
            $evento = $bloccato->evento()->withoutGlobalScopes()->first();
            $this->chiudi($bloccato, RimborsoPrenotazione::FATTO, $nota, $utente, ['metodo' => $metodo, 'rimborsato_il' => $data]);

            $movimento = $this->primaNota->registraDocumento($bloccato, [
                'associazione_id' => $bloccato->associazione_id,
                'tipo' => Movimento::TIPO_USCITA,
                'importo' => (float) $bloccato->importo,
                'data' => $data,
                'pagamento_tardivo' => true,
                'categoria_id' => $this->primaNota->categoria($bloccato->associazione_id, PrimaNotaService::CATEGORIA_RIMBORSI_EVENTI, CategoriaMovimento::TIPO_USCITA)?->id,
                'descrizione' => mb_substr('Rimborso prenotazione '.$prenotazione->codice.($evento !== null ? ' — '.$evento->titolo : ''), 0, 400),
                'metodo' => $metodo,
                'registrato_da' => $utente?->id,
            ]);
            $this->stornaPagamento($bloccato, $prenotazione, $utente);
            $this->annullaRicevuta($bloccato);

            return $movimento;
        });
    }

    /**
     * Rimborso che non si fa: la somma resta come donazione, è stata usata per
     * un'altra data, l'acconto non era rimborsabile. Il motivo è obbligatorio.
     * Se poi si restituisce lo stesso, si può ancora segnare come fatto.
     *
     * @throws ValidationException
     */
    public function nonDovuto(RimborsoPrenotazione $rimborso, string $nota, ?Utente $utente): void
    {
        DB::transaction(function () use ($rimborso, $nota, $utente): void {
            $bloccato = $this->blocca($rimborso);
            if ($bloccato->stato !== RimborsoPrenotazione::DA_FARE) {
                throw ValidationException::withMessages(['rimborso' => 'Questo rimborso è già stato chiuso.']);
            }
            if (in_array($bloccato->online_stato, [RimborsoPrenotazione::ONLINE_IN_CORSO, RimborsoPrenotazione::ONLINE_VERIFICA], true)) {
                throw ValidationException::withMessages(['rimborso' => 'Il rimborso è stato chiesto online: prima controlla com\'è finito.']);
            }
            $this->chiudi($bloccato, RimborsoPrenotazione::NON_DOVUTO, $nota, $utente);
        });
    }

    private function blocca(RimborsoPrenotazione $rimborso): RimborsoPrenotazione
    {
        return RimborsoPrenotazione::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($rimborso->id);
    }

    /** @param array<string, mixed> $altro */
    private function chiudi(RimborsoPrenotazione $rimborso, string $stato, ?string $nota, ?Utente $utente, array $altro = []): void
    {
        $rimborso->update($altro + ['stato' => $stato, 'nota' => $nota, 'chiuso_da' => $utente?->id, 'chiuso_at' => now()]);
    }

    private function stornaPagamento(RimborsoPrenotazione $rimborso, Prenotazione $prenotazione, ?Utente $utente): void
    {
        $origine = $rimborso->pagamento_prenotazione_id !== null ? new PagamentoPrenotazione : new Prenotazione;
        $riga = EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('origine_type', $origine->getMorphClass())
            ->where('origine_id', $rimborso->versamento_id)
            ->where('tipo', EstrattoContoRiga::TIPO_PAGAMENTO)
            ->attive()->first();
        if ($riga !== null) {
            $this->estrattoConto->storna($riga, "rimborso della prenotazione {$prenotazione->codice}", $utente);
        }
    }

    private function annullaRicevuta(RimborsoPrenotazione $rimborso): void
    {
        $colonna = $rimborso->pagamento_prenotazione_id !== null ? 'pagamento_prenotazione_id' : 'prenotazione_id';
        $ricevuta = Ricevuta::allTenants()->where($colonna, $rimborso->versamento_id)->first();
        if ($ricevuta !== null) {
            $this->verifiche->annullaPerOrigine($ricevuta);
        }
    }
}
