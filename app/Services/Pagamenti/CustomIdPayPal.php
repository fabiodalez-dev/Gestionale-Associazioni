<?php

namespace App\Services\Pagamenti;

/**
 * custom_id degli ordini PayPal (massimo 127 caratteri):
 * "[tipo:]{uuid}[|da:{uuid account}]". Senza tipo è una quota; senza
 * suffisso l'account che paga non è noto. Entrambe le forme brevi restano
 * valide per gli ordini aperti prima.
 */
final class CustomIdPayPal
{
    private const SEPARATORE_PAGATORE = '|da:';

    public static function componi(Pagabile $pagabile): string
    {
        $entita = $pagabile->getPagabileTipo() === Pagabile::TIPO_QUOTA
            ? $pagabile->getPagabileId()
            : $pagabile->getPagabileTipo().':'.$pagabile->getPagabileId();
        $pagatore = $pagabile->getPagatoreAccountId();

        return $pagatore === null ? $entita : $entita.self::SEPARATORE_PAGATORE.$pagatore;
    }

    /**
     * Separa l'entità da pagare dall'account che paga.
     *
     * @return array{0: string, 1: string|null}
     */
    public static function separa(string $customId): array
    {
        $parti = explode(self::SEPARATORE_PAGATORE, $customId, 2);

        return [$parti[0], $parti[1] ?? null];
    }
}
