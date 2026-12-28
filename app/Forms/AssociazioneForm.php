<?php

namespace App\Forms;

use App\Models\Associazione;
use App\Models\Tessera;
use App\Services\Accesso\SoloSso;
use App\Support\PasswordPolicy;
use Metalogico\Formello\FormelloField;

/**
 * Creazione e modifica di un'associazione dal super_admin, compreso il nuovo admin.
 * Regole: Store/UpdateAssociazioneRequest. Logo, collegamento di un admin esistente,
 * sede e clonazione restano nella pagina perché hanno logica JS dedicata.
 *
 * Gruppi di campi per la pagina: GRUPPO_ANAGRAFICA, GRUPPO_CONFIGURAZIONE, GRUPPO_ADMIN.
 */
class AssociazioneForm extends ModuloFormello
{
    /**
     * Letta dalla vista struttura/associazioni/index.
     *
     * @api
     */
    public const GRUPPO_ANAGRAFICA = ['nome', 'email', 'slug', 'partita_iva', 'codice_fiscale', 'telefono', 'indirizzo', 'citta', 'provincia', 'cap'];

    /**
     * Letta dalla vista struttura/associazioni/index.
     *
     * @api
     */
    public const GRUPPO_CONFIGURAZIONE = ['tipo_scadenza_default', 'giorni_notifica_scadenza', 'costo_tessera', 'attiva', 'frontend_pubblico_attivo'];

    /**
     * Letta dalla vista struttura/associazioni/index.
     *
     * @api
     */
    public const GRUPPO_ADMIN = ['admin_nome', 'admin_cognome', 'admin_email', 'admin_password'];

    /**
     * Campi del form associazione, compreso l'interruttore del mini-sito
     * pubblico /a/{slug}.
     */
    protected function fields(): array
    {
        $nuova = $this->isCreating();
        $slug = $this->model->getAttribute('slug');

        $giorni = FormelloField::make('giorni_notifica_scadenza')->label('Giorni preavviso notifica')->type('number')->columns(4)
            ->attributes(['min' => 1, 'max' => 365]);
        $tipiScadenza = ['solare' => 'Anno Solare (31 Dicembre)', 'annuale' => 'Annuale (365 giorni da iscrizione)'];
        // Stagione sportiva: solo per un'associazione in modalità ASD/SSD (issue #83)
        if (! $nuova && $this->model instanceof Associazione && $this->model->stagioneSceglibile()) {
            $tipiScadenza['stagione'] = $this->model->asd()->attiva ? 'Stagione sportiva' : 'Stagione sportiva (vale con la modalità ASD/SSD attiva)';
        }
        // Anno sociale: giorno e mese stanno nelle configurazioni, con l'avviso del cambio (issue #220)
        $sociale = ! $nuova && $this->model instanceof Associazione && $this->model->tesseramento()->tipo_scadenza_default === Tessera::TIPO_SCADENZA_SOCIALE;
        if ($sociale) {
            $tipiScadenza = [Tessera::TIPO_SCADENZA_SOCIALE => 'Anno sociale'];
        }
        $tipoScadenza = FormelloField::make('tipo_scadenza_default')->label('Tipo scadenza tessere')->widget('select')->columns(4)
            ->choices($tipiScadenza)
            ->help($sociale ? 'Si cambia in Configurazioni → Tesseramento dell\'associazione.' : '');
        $attiva = FormelloField::make('attiva')->label('Associazione attiva')->widget('consenso')->columns(4)
            ->extra('interruttore', true);
        // Mini-sito pubblico /a/{slug} (iscrizioni, eventi, prenotazioni)
        $miniSito = FormelloField::make('frontend_pubblico_attivo')->label('Mini-sito pubblico attivo')->widget('consenso')->columns(4)
            ->extra('interruttore', true);
        if ($nuova) {
            $giorni->value(30);
            $tipoScadenza->value('solare');
            $attiva->value(true);
        }

        return [
            FormelloField::make('nome')->label('Nome')->columns(6)->required()->attributes(['maxlength' => 255]),
            FormelloField::make('email')->label('Email')->type('email')->columns(6)->required()->attributes(['maxlength' => 255]),
            FormelloField::make('slug')->label('Slug mini-sito pubblico')
                ->attributes([
                    'maxlength' => 100,
                    'pattern' => '[a-z0-9]+(-[a-z0-9]+)*',
                    'placeholder' => filled($slug) ? $slug : 'generato dal nome se vuoto',
                ])
                ->extra('prefix', url('/a').'/')
                ->help('Solo minuscole, numeri e trattini (kebab-case).'),
            FormelloField::make('partita_iva')->label('Partita IVA')->columns(4)->attributes(['maxlength' => 20]),
            FormelloField::make('codice_fiscale')->label('Codice fiscale')->columns(4)->attributes(['maxlength' => 16]),
            FormelloField::make('telefono')->label('Telefono')->type('tel')->columns(4)->attributes(['maxlength' => 20]),
            FormelloField::make('indirizzo')->label('Indirizzo')->columns(6)->attributes(['maxlength' => 255]),
            FormelloField::make('citta')->label('Città')->columns(3)->attributes(['maxlength' => 100, 'data-indirizzo' => 'citta', 'data-indirizzi-url' => url('indirizzi')]),
            FormelloField::make('provincia')->label('Prov.')->columns(1)->attributes(['maxlength' => 2, 'data-indirizzo' => 'provincia', 'data-indirizzi-url' => url('indirizzi')]),
            FormelloField::make('cap')->label('CAP')->columns(2)->attributes(['maxlength' => 5, 'inputmode' => 'numeric', 'data-indirizzo' => 'cap', 'data-indirizzi-url' => url('indirizzi')]),

            $tipoScadenza,
            $giorni,
            FormelloField::make('costo_tessera')->label('Costo tessera')->type('number')->columns(4)
                ->attributes(['step' => '0.01', 'min' => 0])
                ->extra('suffix', '€'),
            $attiva,
            $miniSito,

            FormelloField::make('admin_nome')->label('Nome admin')->columns(6)->attributes(['maxlength' => 100]),
            FormelloField::make('admin_cognome')->label('Cognome admin')->columns(6)->attributes(['maxlength' => 100]),
            FormelloField::make('admin_email')->label('Email admin')->type('email')->columns(6)->attributes(['maxlength' => 255]),
            ...(SoloSso::attivo() ? [] : [FormelloField::make('admin_password')->label('Password admin')->widget('password')->columns(6)
                ->help(PasswordPolicy::hint())
                ->extra('campi_utente', ['admin_nome', 'admin_cognome', 'admin_email', 'nome'])]),
        ];
    }
}
