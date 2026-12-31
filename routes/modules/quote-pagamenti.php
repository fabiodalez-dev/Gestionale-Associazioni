<?php

use App\Http\Controllers\Banca\SepaController;
use App\Http\Controllers\Quote\ImpostazioniPagamentiController;
use App\Http\Controllers\Quote\PagamentiDaVerificareController;
use App\Http\Controllers\Quote\PagamentoQuotaController;
use App\Http\Controllers\Quote\PaginaPagamentoController;
use App\Http\Controllers\Quote\QuotaController;
use App\Http\Controllers\Quote\RicevutaController;
use App\Http\Controllers\Quote\RiduzioneQuotaController;
use App\Http\Controllers\Quote\Webhooks\PayPalWebhookController;
use App\Http\Controllers\Quote\Webhooks\SatispayWebhookController;
use App\Http\Controllers\Quote\Webhooks\StripeWebhookController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modulo: quote-pagamenti
|--------------------------------------------------------------------------
|
| Area amministrativa (auth + tenant), pagina pubblica di pagamento via
| token (nessuna auth: l'autorizzazione è il token stesso) e webhook
| Stripe/PayPal (pubblici, esclusi dal CSRF, verificati via firma).
|
*/

Route::middleware(['auth', 'tenant'])->group(function () {
    // Addebiti SEPA delle quote
    Route::prefix('sepa')->name('sepa.')->group(function (): void {
        Route::get('/', [SepaController::class, 'index'])->name('index');
        Route::post('/', [SepaController::class, 'store'])->name('store');
        Route::put('/impostazioni', [SepaController::class, 'impostazioni'])->name('impostazioni');
        Route::post('/mandati', [SepaController::class, 'mandato'])->name('mandati.store');
        Route::post('/mandati/{mandato}/revoca', [SepaController::class, 'revoca'])->name('mandati.revoca');
        Route::get('/{distinta}', [SepaController::class, 'show'])->name('show')->whereUuid('distinta');
        Route::get('/{distinta}/file', [SepaController::class, 'file'])->name('file');
        Route::post('/{distinta}/esito', [SepaController::class, 'esito'])->name('esito');
        Route::post('/{distinta}/togli', [SepaController::class, 'togli'])->name('togli');
        Route::post('/addebiti/{addebito}/restituito', [SepaController::class, 'contesta'])->name('contesta');
        Route::delete('/{distinta}', [SepaController::class, 'destroy'])->name('destroy');
    });

    Route::get('/quote', [QuotaController::class, 'index'])->name('quote.index');
    Route::post('/quote', [QuotaController::class, 'store'])->name('quote.store');
    Route::put('/quote/{quota}', [QuotaController::class, 'update'])->name('quote.update');
    Route::delete('/quote/{quota}', [QuotaController::class, 'destroy'])->name('quote.destroy');
    Route::post('/quote/{quota}/annulla', [QuotaController::class, 'annulla'])->name('quote.annulla');
    // Fuori dal binding: le annullate di solito non si trovano
    Route::post('/quote/{id}/ripristina', [QuotaController::class, 'ripristina'])->whereUuid('id')->name('quote.ripristina');

    // Riduzioni e codici sconto
    Route::get('/quote/riduzioni', [RiduzioneQuotaController::class, 'index'])->name('quote.riduzioni.index');
    Route::post('/quote/riduzioni', [RiduzioneQuotaController::class, 'store'])->name('quote.riduzioni.store');
    Route::put('/quote/riduzioni/{riduzione}', [RiduzioneQuotaController::class, 'update'])->name('quote.riduzioni.update');
    Route::delete('/quote/riduzioni/{riduzione}', [RiduzioneQuotaController::class, 'destroy'])->name('quote.riduzioni.destroy');

    Route::get('/quote/soci-search', [QuotaController::class, 'sociSearch'])->name('quote.soci-search');
    Route::get('/quote/export', [QuotaController::class, 'export'])->name('quote.export');

    // Pagamenti doppi da verificare (issue #62)
    Route::get('/quote/da-verificare', [PagamentiDaVerificareController::class, 'index'])->name('quote.da-verificare');
    Route::post('/quote/da-verificare/{pagamento}/risolvi', [PagamentiDaVerificareController::class, 'risolvi'])->name('quote.da-verificare.risolvi');

    Route::post('/quote/{quota}/pagamento', [PagamentoQuotaController::class, 'store'])->name('quote.pagamento');
    Route::post('/soci/{socio}/quote/incassa', [PagamentoQuotaController::class, 'insieme'])->name('soci.quote.incassa');
    Route::post('/quote/{quota}/payment-link', [PagamentoQuotaController::class, 'paymentLink'])->name('quote.payment-link');

    Route::get('/quote/{quota}/ricevuta', [RicevutaController::class, 'show'])->name('quote.ricevuta');

    Route::get('/impostazioni-pagamenti', [ImpostazioniPagamentiController::class, 'edit'])->name('quote.impostazioni.edit');
    Route::put('/impostazioni-pagamenti', [ImpostazioniPagamentiController::class, 'update'])->name('quote.impostazioni.update');
});

// Pagina pubblica di pagamento: token 64 char esadecimali
Route::get('/pagamento/{token}', [PaginaPagamentoController::class, 'show'])
    ->where('token', '[a-fA-F0-9]{64}')
    ->name('pagamento.show');

Route::post('/pagamento/{token}/checkout', [PaginaPagamentoController::class, 'checkout'])
    ->where('token', '[a-fA-F0-9]{64}')
    ->middleware('throttle:10,1')
    ->name('pagamento.checkout');

Route::post('/pagamento/{token}/codice', [PaginaPagamentoController::class, 'codice'])
    ->where('token', '[a-fA-F0-9]{64}')
    ->middleware('throttle:10,1')
    ->name('pagamento.codice');

Route::get('/pagamento/{token}/ricevuta', [PaginaPagamentoController::class, 'ricevuta'])
    ->where('token', '[a-fA-F0-9]{64}')
    ->name('pagamento.ricevuta');

// Webhook gateway: pubblici, senza CSRF (sicurezza = verifica firma / capture
// server-side) e con rate limit per IP contro il flooding dell'endpoint
Route::post('/webhooks/stripe', StripeWebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:60,1')
    ->name('webhooks.stripe');

Route::post('/webhooks/paypal', PayPalWebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:60,1')
    ->name('webhooks.paypal');

// Satispay notifica con una GET senza firma: lo stato si legge dalla sua API
Route::get('/webhooks/satispay/{associazione}', SatispayWebhookController::class)
    ->whereUuid('associazione')
    ->middleware('throttle:60,1')
    ->name('webhooks.satispay');
