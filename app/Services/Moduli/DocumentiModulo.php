<?php

namespace App\Services\Moduli;

use App\Models\Associazione;
use App\Models\Consenso;
use App\Models\Documento;
use App\Settings\ModuliSettings;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Statuto e informativa in PDF scelti tra i documenti pubblici (Configurazioni
 * → Moduli pubblici). Un documento tolto dal pubblico o eliminato è come se
 * non fosse scelto: il modulo continua senza.
 */
class DocumentiModulo
{
    /** Peso di tutti gli allegati insieme: oltre, nell'email restano solo i link. */
    public const PESO_ALLEGATI = 5 * 1024 * 1024;

    public function statuto(Associazione $associazione): ?Documento
    {
        return $this->documento($associazione, $associazione->impostazioni(ModuliSettings::class)->documento_statuto);
    }

    public function informativa(Associazione $associazione): ?Documento
    {
        return $this->documento($associazione, $associazione->impostazioni(ModuliSettings::class)->documento_informativa);
    }

    /** Lo statuto, se chi compila il modulo deve accettarlo. */
    public function statutoDaAccettare(Associazione $associazione): ?Documento
    {
        return $associazione->impostazioni(ModuliSettings::class)->accetta_statuto ? $this->statuto($associazione) : null;
    }

    public function link(Associazione $associazione, Documento $documento): string
    {
        return route('pubblico.trasparenza.apri', [$associazione->slug, $documento->id]);
    }

    /** L'informativa scelta o, se non c'è, la pagina di sempre. */
    public function linkInformativa(Associazione $associazione): string
    {
        $documento = $this->informativa($associazione);

        return $documento !== null ? $this->link($associazione, $documento) : route('privacy-policy.show', ['associazione' => $associazione->id]);
    }

    /** La casella dello Statuto, nella lingua di chi legge. */
    public function testoStatuto(): string
    {
        return __('Ho letto e accetto lo Statuto dell\'associazione.');
    }

    /**
     * Nome e impronta dei documenti mostrati adesso, da registrare con i
     * consensi. L'ospite conferma anche due giorni dopo, magari in un'altra
     * lingua: vale ciò che ha letto.
     *
     * @return array{statuto?: array{nome: string, impronta: ?string, testo: string}, informativa?: array{nome: string, impronta: ?string}}
     */
    public function istantanea(Associazione $associazione): array
    {
        $statuto = $this->statutoDaAccettare($associazione);
        $informativa = $this->informativa($associazione);

        return array_filter([
            'statuto' => $statuto === null ? null : ['nome' => $statuto->nome_file, 'impronta' => $this->impronta($statuto), 'testo' => $this->testoStatuto()],
            'informativa' => $informativa === null ? null : ['nome' => $informativa->nome_file, 'impronta' => $this->impronta($informativa)],
        ]);
    }

    private function impronta(Documento $documento): ?string
    {
        $percorso = $documento->percorsoAssoluto();

        return $percorso === null ? null : (hash_file('sha256', $percorso) ?: null);
    }

    /** Lo Statuto da accettare c'è, ma con il mini-sito spento nessuno lo può aprire. */
    public function statutoNonApribile(Associazione $associazione): bool
    {
        $impostazioni = $associazione->impostazioni(ModuliSettings::class);

        return $impostazioni->accetta_statuto && $impostazioni->documento_statuto !== null && ! $associazione->isVisibilePubblicamente();
    }

    /**
     * Aggiunge all'email i link dei documenti e, a chi ha già confermato
     * l'indirizzo, i PDF. Se lo Statuto non è più quello accettato, lo dice.
     */
    public function nellEmail(MailMessage $messaggio, Associazione $associazione, bool $allega, ?Consenso $accettato = null): MailMessage
    {
        $documenti = array_filter([
            'Statuto' => $this->statuto($associazione),
            'Informativa sulla privacy' => $this->informativa($associazione),
        ]);

        $allegati = $allega ? $this->allegati($documenti) : [];
        // Lo stesso PDF scelto due volte si allega una volta sola
        foreach (collect($documenti)->unique('id') as $documento) {
            if (isset($allegati[$documento->id])) {
                $messaggio->attachData($allegati[$documento->id], $documento->nome_file, ['mime' => 'application/pdf']);
            }
        }

        foreach ($documenti as $titolo => $documento) {
            $messaggio->line(__($titolo).(isset($allegati[$documento->id]) ? ' '.__('(anche in allegato)') : '').': '.$this->link($associazione, $documento));
        }
        if (isset($documenti['Statuto']) && $accettato?->documento_impronta !== null && $accettato->documento_impronta !== $this->impronta($documenti['Statuto'])) {
            $messaggio->line(__('Lo Statuto è cambiato dopo l\'invio della tua richiesta: hai accettato la versione precedente (:nome), questa è quella attuale.', ['nome' => $accettato->documento_nome]));
        }

        return $messaggio;
    }

    /**
     * @param  array<string, Documento>  $documenti
     * @return array<string, string> id del documento => contenuto; vuoto se insieme pesano troppo
     */
    private function allegati(array $documenti): array
    {
        $percorsi = [];
        foreach ($documenti as $documento) {
            // Un file mancante non blocca l'invio: resta il link
            if ($documento->tipoApribile() === 'application/pdf') {
                $percorsi[$documento->id] = (string) $documento->percorsoAssoluto();
            }
        }

        if (array_sum(array_map(filesize(...), $percorsi)) > self::PESO_ALLEGATI) {
            return [];
        }

        return array_filter(array_map(fn (string $p): string => (string) file_get_contents($p), $percorsi));
    }

    private function documento(Associazione $associazione, ?string $id): ?Documento
    {
        // Con il mini-sito spento i documenti pubblici non si aprono
        if ($id === null || ! $associazione->isVisibilePubblicamente()) {
            return null;
        }

        return Documento::allTenants()->where('associazione_id', $associazione->id)->pubblici()->find($id);
    }
}
