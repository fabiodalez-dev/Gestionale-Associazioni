<?php

namespace App\Services\Moduli;

use App\Models\Associazione;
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

    /**
     * Nome e impronta dei documenti mostrati adesso, da registrare con i
     * consensi. L'ospite conferma anche due giorni dopo: vale ciò che ha letto.
     *
     * @return array{statuto?: array{nome: string, impronta: ?string}, informativa?: array{nome: string, impronta: ?string}}
     */
    public function istantanea(Associazione $associazione): array
    {
        return array_map(function (Documento $documento): array {
            $percorso = $documento->percorsoAssoluto();

            return ['nome' => $documento->nome_file, 'impronta' => $percorso === null ? null : (hash_file('sha256', $percorso) ?: null)];
        }, array_filter([
            'statuto' => $this->statutoDaAccettare($associazione),
            'informativa' => $this->informativa($associazione),
        ]));
    }

    /**
     * Aggiunge all'email i link dei documenti e, a chi ha già confermato
     * l'indirizzo, i PDF.
     */
    public function nellEmail(MailMessage $messaggio, Associazione $associazione, bool $allega): MailMessage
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
            $messaggio->line($titolo.(isset($allegati[$documento->id]) ? ' (anche in allegato)' : '').': '.$this->link($associazione, $documento));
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
