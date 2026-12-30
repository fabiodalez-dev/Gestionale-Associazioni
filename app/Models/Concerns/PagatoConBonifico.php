<?php

namespace App\Models\Concerns;

use App\Models\Bonifico;
use App\Models\DistintaBonifici;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Validation\ValidationException;

/**
 * Documento che si può pagare con una distinta di bonifici. Finché è in una
 * distinta aperta non si cambia e non si paga in un altro modo: il file può
 * essere già in banca.
 */
trait PagatoConBonifico
{
    /** @return MorphMany<Bonifico, $this> */
    public function bonifici(): MorphMany
    {
        return $this->morphMany(Bonifico::class, 'documento');
    }

    /** @return MorphOne<Bonifico, $this> */
    public function bonificoInCorso(): MorphOne
    {
        return $this->morphOne(Bonifico::class, 'documento')->where('esito', Bonifico::ESITO_IN_CORSO);
    }

    /** @param  string  $campo  a cui agganciare il messaggio */
    public function fermaSeInDistinta(string $campo): void
    {
        $distinta = $this->bonificoInCorso()->first()?->distinta;
        if ($distinta instanceof DistintaBonifici) {
            throw ValidationException::withMessages([$campo => 'È nella distinta dei bonifici del '.$distinta->esecuzione_il->format('d/m/Y').': registra lì se è stato pagato o respinto, oppure elimina la distinta.']);
        }
    }

    /**
     * Il pagamento registrato è quello del bonifico in corso, se c'è.
     *
     * @return string|null conto da cui è partito
     */
    protected function eseguiBonifico(string $data): ?string
    {
        $bonifico = $this->bonificoInCorso()->first();
        $bonifico?->update(['esito' => Bonifico::ESITO_ESEGUITO]);
        $distinta = $bonifico?->distinta;
        $distinta?->chiudiSeFinita($data);

        return $distinta?->conto_id;
    }

    /**
     * Prima di registrare il pagamento: ferma chi paga a mano un documento
     * già in distinta, segna eseguito il bonifico se lo dice la banca.
     *
     * @return string|null conto da cui è partito il bonifico
     */
    public function pagamentoDi(string $data, bool $conBonifico, string $campo): ?string
    {
        if ($conBonifico) {
            return $this->eseguiBonifico($data);
        }
        $this->fermaSeInDistinta($campo);

        return null;
    }

    /** Annullato il pagamento, il suo bonifico non conta più come eseguito. */
    public function annullaBonifico(): void
    {
        $this->bonifici()->where('esito', Bonifico::ESITO_ESEGUITO)->get()->each->update(['esito' => Bonifico::ESITO_ANNULLATO]);
    }
}
