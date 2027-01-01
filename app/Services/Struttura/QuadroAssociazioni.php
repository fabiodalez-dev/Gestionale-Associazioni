<?php

namespace App\Services\Struttura;

use App\Models\Adempimento;
use App\Models\AdempimentoAnno;
use App\Models\Associazione;
use App\Models\EmailLog;
use App\Models\EmailQueue;
use App\Models\Quota;
use App\Models\Scadenza;
use App\Models\Socio;
use App\Models\TagAssociazione;
use App\Models\Tessera;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Come stanno tutte le associazioni della piattaforma, per il super admin:
 * solo conteggi, mai nomi di persone. Una query per numero, non per associazione.
 */
class QuadroAssociazioni
{
    /** Scadenze da qui a tanti giorni, ed email non partite negli ultimi tanti. */
    public const GIORNI = 30;

    /**
     * Colonne: titolo, pagina dell'associazione che si apre dal numero e se il
     * numero è un problema da guardare.
     */
    public const VOCI = [
        'soci' => ['Soci attivi', 'soci.index', false],
        'scadenze' => ['Scadenze entro 30 giorni', 'scadenze.index', false],
        'scadute' => ['Scadenze passate', 'scadenze.index', true],
        'adempimenti' => ['Adempimenti in ritardo', 'adempimenti.index', true],
        'email' => ['Email non partite in 30 giorni', 'email-log.index', true],
        'ferme' => ['Email ferme in coda da un giorno', 'email-coda.index', true],
        'tessere' => ['Tessere dell\'anno', 'tessere.index', false],
        'pagate' => ['Quote dell\'anno pagate', 'quote.index', false],
        'non_pagate' => ['Quote dell\'anno da pagare', 'quote.index', false],
    ];

    /** @return Collection<int, array{associazione: Associazione, numeri: array<string, int>}> */
    public function righe(?TagAssociazione $tag = null): Collection
    {
        $associazioni = Associazione::query()->where('attiva', true)
            ->when($tag !== null, fn (Builder $q) => $q->whereHas('tagAssociazione', fn (Builder $t) => $t->whereKey($tag?->getKey())))
            ->orderBy('nome')->get();
        $numeri = array_map(fn (Builder $query): Collection => $this->conta($query, $associazioni->modelKeys()), $this->query());

        return $associazioni->toBase()->map(fn (Associazione $a): array => [
            'associazione' => $a,
            'numeri' => array_map(fn (Collection $c): int => (int) ($c[$a->id] ?? 0), $numeri),
        ]);
    }

    /** @return array<string, Builder<covariant Model>> una query per ogni voce, nello stesso ordine */
    private function query(): array
    {
        $oggi = OraItaliana::adesso()->startOfDay();
        $anno = $oggi->year;
        $attive = fn (): Builder => Scadenza::allTenants()->where('stato', Scadenza::STATO_ATTIVA);
        $quote = fn (): Builder => Quota::allTenants()->withoutGlobalScope('sede')->associative()->senzaCestinati()->where('anno', $anno);

        return [
            'soci' => Socio::allTenants()->withoutGlobalScope('sede')->where('stato', Socio::STATO_ATTIVO),
            'scadenze' => $attive()->whereDate('data_scadenza', '>=', $oggi)->whereDate('data_scadenza', '<=', $oggi->addDays(self::GIORNI)),
            'scadute' => $attive()->whereDate('data_scadenza', '<', $oggi),
            // Un adempimento scade alla fine del suo mese; quelli scritti dopo quel mese valgono dall'anno prossimo
            'adempimenti' => Adempimento::allTenants()->attivi()->where('mese_scadenza', '<', $oggi->month)
                ->where(function (Builder $q) use ($oggi): void {
                    foreach (range(1, 12) as $mese) {
                        $q->orWhere(fn (Builder $m) => $m->where('mese_scadenza', $mese)
                            ->where('created_at', '<=', OraItaliana::periodo($oggi, $oggi->setDate($oggi->year, $mese, 1)->endOfMonth())[1]));
                    }
                })
                ->whereNotIn('id', AdempimentoAnno::allTenants()->dellAnno($anno)->whereNotNull('completato_at')->select('adempimento_id')),
            'email' => EmailLog::allTenants()->where('status', EmailLog::STATUS_FAILED)->where('sent_at', '>=', now()->subDays(self::GIORNI)),
            'ferme' => EmailQueue::allTenants()->where('status', EmailQueue::STATUS_PENDING)->whereRaw('COALESCE(next_attempt_at, created_at) < ?', [now()->subDay()->toDateTimeString()]),
            'tessere' => Tessera::allTenants()->withoutGlobalScope('sede')->where('anno_validita', $anno)->where('stato', '!=', Tessera::STATO_ANNULLATA),
            'pagate' => $quote()->whereNotNull('data_pagamento'),
            'non_pagate' => $quote()->whereNull('data_pagamento'),
        ];
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  array<int, mixed>  $associazioni
     * @return Collection<array-key, mixed>
     */
    private function conta(Builder $query, array $associazioni): Collection
    {
        return $query->whereIn('associazione_id', $associazioni)->toBase()->selectRaw('associazione_id, count(*) as n')->groupBy('associazione_id')->pluck('n', 'associazione_id');
    }
}
