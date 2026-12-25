<?php

namespace App\Forms;

use App\Models\Associazione;
use App\Services\Moduli\DocumentiModulo;
use App\Support\PasswordPolicy;
use Metalogico\Formello\FormelloField;

/**
 * Registrazione di un account pubblico (frontend /a/{slug}/registrazione).
 * Regole: App\Http\Requests\FrontendPubblico\RegistrazioneAccountRequest.
 *
 * Contesto: 'associazione' (Associazione) per il link all'informativa privacy.
 */
class RegistrazioneAccountForm extends ModuloFormello
{
    protected function fields(): array
    {
        /** @var Associazione $associazione */
        $associazione = $this->contesto['associazione'];

        return [
            FormelloField::make('nome')->label(__('Nome'))->columns(6)->required()
                ->attributes(['maxlength' => 100, 'autocomplete' => 'given-name']),
            FormelloField::make('cognome')->label(__('Cognome'))->columns(6)->required()
                ->attributes(['maxlength' => 100, 'autocomplete' => 'family-name']),
            FormelloField::make('email')->label(__('Email'))->type('email')->columns(6)->required()
                ->attributes(['maxlength' => 255, 'autocomplete' => 'email']),
            FormelloField::make('telefono')->label(__('Telefono'))->type('tel')->columns(6)
                ->attributes(['maxlength' => 30, 'autocomplete' => 'tel']),
            FormelloField::make('password')->label(__('Password'))->widget('password')->columns(6)->required()
                ->help(PasswordPolicy::hint())
                ->extra('campi_utente', ['nome', 'cognome', 'email']),
            FormelloField::make('password_confirmation')->label(__('Conferma password'))->widget('password')->columns(6)->required()
                ->extra('misuratore', false),
            FormelloField::make('privacy')->label(__('Ho letto e accetto'))->widget('consenso')->required()
                ->extra('link_url', app(DocumentiModulo::class)->linkInformativa($associazione))
                ->extra('link_testo', __('l\'informativa sulla privacy')),
        ];
    }
}
