<?php

namespace App\Services\Pagamenti;

/**
 * Account che sta avviando il checkout: vive solo in memoria e viaggia nei
 * dati del gateway. Si salva (pagata_da_account_id) quando il webhook
 * conferma l'incasso, così conta chi ha completato il pagamento e non chi
 * ha solo aperto la pagina.
 */
trait ConPagatore
{
    private ?string $pagatoreAccountId = null;

    public function pagataDa(string $accountId): static
    {
        $this->pagatoreAccountId = $accountId;

        return $this;
    }

    public function getPagatoreAccountId(): ?string
    {
        return $this->pagatoreAccountId;
    }
}
