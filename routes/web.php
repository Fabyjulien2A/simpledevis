<?php

use App\Http\Controllers\BillingController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientDirectoryController;
use App\Http\Controllers\CompanySettingController;
use App\Http\Controllers\CreditNoteController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EReportingAssessmentController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\InvoiceCiiDownloadController;
use App\Http\Controllers\InvoiceCiiPreparationRequestController;
use App\Http\Controllers\InvoiceElectronicPreparationController;
use App\Http\Controllers\InvoiceElectronicEmissionController;
use App\Http\Controllers\InvoiceOutgoingStatusController;
use App\Http\Controllers\InvoiceDestinationVerificationController;
use App\Http\Controllers\InvoicePartyVerificationController;
use App\Http\Controllers\InvoiceFinalizationSummaryController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\SandboxPartyVerificationController;
use App\Http\Controllers\ScheduleController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\SuperPdpController;
use App\Http\Controllers\SupplierInvoiceController;
use App\Http\Controllers\TricatelDraftPreviewController;
use Illuminate\Support\Facades\Route;
use Laravel\Cashier\Http\Controllers\PaymentController;

/*
|--------------------------------------------------------------------------
| Routes publiques
|--------------------------------------------------------------------------
*/

Route::view('/', 'welcome')->name('home');

Route::view('/tarifs', 'pricing')
    ->name('pricing');

Route::view('/reforme-facturation', 'reforme')
    ->name('reforme');

Route::view('/contact', 'contact')
    ->name('contact');

Route::view('/mentions-legales', 'legal.mentions')
    ->name('legal.mentions');

Route::view('/confidentialite', 'legal.confidentialite')
    ->name('legal.confidentialite');

Route::view('/cgv', 'legal.cgv')
    ->name('legal.cgv');

/*
|--------------------------------------------------------------------------
| Authentification Laravel Breeze
|--------------------------------------------------------------------------
*/

require __DIR__.'/auth.php';

Route::prefix(config('cashier.path'))->name('cashier.')->group(function () {
    Route::get('payment/{id}', [PaymentController::class, 'show'])->name('payment');
    Route::post('webhook', [StripeWebhookController::class, 'handleWebhook'])
        ->withoutMiddleware('web')->name('webhook');
});

/*
|--------------------------------------------------------------------------
| Routes protégées
|--------------------------------------------------------------------------
*/

Route::middleware(['auth'])->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Tableau de bord
    |--------------------------------------------------------------------------
    */

    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->middleware('verified')
        ->name('dashboard');

    Route::get(
        '/echeancier',
        [ScheduleController::class, 'index']
    )->name('schedule.index');

    // Création d'un avoir total depuis une facture définitive
    Route::post('/invoices/{invoice}/credit-notes', [CreditNoteController::class, 'store'])
        ->name('credit-notes.store');

    Route::get('/credit-notes/{creditNote}/pdf', [CreditNoteController::class, 'pdf'])
        ->name('credit-notes.pdf');

    Route::post('/credit-notes/{creditNote}/refund', [CreditNoteController::class, 'markAsRefunded'])
        ->name('credit-notes.refund');

    /*
    |--------------------------------------------------------------------------
    | Profil utilisateur
    |--------------------------------------------------------------------------
    */

    Route::get('/profile', [ProfileController::class, 'edit'])
        ->name('profile.edit');
    Route::get('/profile/donnees', [ProfileController::class, 'export'])
        ->middleware('throttle:5,1')->name('profile.export');

    Route::patch('/profile', [ProfileController::class, 'update'])
        ->name('profile.update');

    Route::delete('/profile', [ProfileController::class, 'destroy'])
        ->name('profile.destroy');

    /*
    |--------------------------------------------------------------------------
    | Clients
    |--------------------------------------------------------------------------
    */

    Route::resource('clients', ClientController::class);

    Route::post('/clients/{client}/annuaire', ClientDirectoryController::class)
        ->middleware('throttle:client-directory')
        ->name('clients.directory');

    /*
    |--------------------------------------------------------------------------
    | Devis
    |--------------------------------------------------------------------------
    */

    Route::resource('quotes', QuoteController::class);

    Route::post(
        '/quotes/{quote}/duplicate',
        [QuoteController::class, 'duplicate']
    )->name('quotes.duplicate');

    Route::post(
        '/quotes/{quote}/convert-to-invoice',
        [QuoteController::class, 'convertToInvoice']
    )->name('quotes.convertToInvoice');

    Route::get(
        '/quotes/{quote}/pdf',
        [QuoteController::class, 'pdf']
    )->name('quotes.pdf');

    /*
    |--------------------------------------------------------------------------
    | Factures clients
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/invoices',
        [InvoiceController::class, 'index']
    )->name('invoices.index');

    Route::get(
        '/invoices/create',
        [InvoiceController::class, 'create']
    )->name('invoices.create');

    Route::post(
        '/invoices',
        [InvoiceController::class, 'store']
    )->name('invoices.store');

    Route::post('/invoices/electronic-summary', InvoiceFinalizationSummaryController::class)
        ->name('invoices.electronic-summary');

    Route::get(
        '/invoices/{invoice}',
        [InvoiceController::class, 'show']
    )->name('invoices.show');

    Route::get('/invoices/{invoice}/electronic-preparation', InvoiceElectronicPreparationController::class)
        ->name('invoices.electronic-preparation');
    Route::post('/invoices/{invoice}/electronic-preparation/sandbox-parties', [SandboxPartyVerificationController::class, 'seller'])
        ->middleware('throttle:sandbox-party-verification')->name('invoices.sandbox-parties.seller');
    Route::get('/invoices/{invoice}/sandbox-parties/tricatel/{challenge}', [SandboxPartyVerificationController::class, 'buyer'])
        ->whereUuid('challenge')->middleware('signed')->name('invoices.sandbox-parties.tricatel');
    Route::post('/invoices/{invoice}/sandbox-parties/tricatel/{challenge}', [SandboxPartyVerificationController::class, 'confirmBuyer'])
        ->whereUuid('challenge')->middleware(['signed', 'throttle:sandbox-party-verification']);
    Route::post('/invoices/{invoice}/electronic-emission', InvoiceElectronicEmissionController::class)
        ->middleware('throttle:electronic-emission-request')->name('invoices.request-electronic-emission');
    Route::post('/invoices/{invoice}/electronic-emission/france/{operation}', \App\Http\Controllers\ProductionInvoiceEmissionController::class)
        ->whereIn('operation', ['reserve', 'confirm', 'refresh'])->middleware('throttle:production-emission')
        ->name('invoices.production-emission');
    Route::post('/invoices/{invoice}/electronic-statuses/sync', InvoiceOutgoingStatusController::class)
        ->whereNumber('invoice')->name('invoices.sync-electronic-statuses');
    Route::post('/invoices/{invoice}/electronic-emission/revalidate-cii', [InvoiceElectronicEmissionController::class, 'revalidate'])
        ->middleware('throttle:cii-preparation-request')->name('invoices.revalidate-emission-cii');

    Route::post('/invoices/{invoice}/electronic-preparation/prepare-cii', InvoiceCiiPreparationRequestController::class)
        ->middleware('throttle:cii-preparation-request')
        ->name('invoices.request-cii-preparation');

    Route::get('/invoices/{invoice}/electronic-preparation/cii/{reservation}', InvoiceCiiDownloadController::class)
        ->where('reservation', '[a-f0-9]{64}')
        ->name('invoices.cii-download');

    Route::get('/invoices/{invoice}/sandbox-electronic-preview', TricatelDraftPreviewController::class)
        ->name('invoices.sandbox-electronic-preview');

    Route::post('/invoices/{invoice}/electronic-preparation/verify-destination', InvoiceDestinationVerificationController::class)
        ->middleware('throttle:invoice-destination')
        ->name('invoices.verify-destination');
    Route::post('/invoices/{invoice}/electronic-preparation/verify-parties', InvoicePartyVerificationController::class)
        ->middleware('throttle:invoice-destination')
        ->name('invoices.verify-parties');

    Route::get(
        '/invoices/{invoice}/edit',
        [InvoiceController::class, 'edit']
    )->name('invoices.edit');

    Route::put(
        '/invoices/{invoice}',
        [InvoiceController::class, 'update']
    )->name('invoices.update');

    Route::delete(
        '/invoices/{invoice}',
        [InvoiceController::class, 'destroy']
    )->name('invoices.destroy');

    Route::get(
        '/invoices/{invoice}/pdf',
        [InvoiceController::class, 'pdf']
    )->name('invoices.pdf');

    Route::match(['get', 'post'],
        '/invoices/{invoice}/xml',
        [InvoiceController::class, 'xml']
    )->name('invoices.xml');

    Route::post(
        '/invoices/{invoice}/send-email',
        [InvoiceController::class, 'sendByEmail']
    )->name('invoices.sendEmail');

    Route::post(
        '/invoices/{invoice}/action',
        [InvoiceController::class, 'handleAction']
    )->name('invoices.action');

    Route::post(
        '/invoices/{invoice}/duplicate',
        [InvoiceController::class, 'duplicate']
    )->name('invoices.duplicate');

    Route::post(
        '/invoices/{invoice}/mark-as-paid',
        [InvoiceController::class, 'markAsPaid']
    )->name('invoices.markAsPaid');

    Route::post(
        '/invoices/{invoice}/mark-as-unpaid',
        [InvoiceController::class, 'markAsUnpaid']
    )->name('invoices.markAsUnpaid');

    Route::post(
        '/invoices/{invoice}/add-payment',
        [InvoiceController::class, 'addPayment']
    )->name('invoices.addPayment');

    Route::post(
        '/invoices/{invoice}/finalize',
        [InvoiceController::class, 'finalize']
    )->name('invoices.finalize');

    /*
    |--------------------------------------------------------------------------
    | Facturation électronique / SUPER PDP
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/facturation-electronique',
        [SuperPdpController::class, 'index']
    )->name('electronic-invoicing.index');

    Route::get('/facturation-electronique/e-reporting', [EReportingAssessmentController::class, 'show'])
        ->name('electronic-invoicing.reporting.show');
    Route::post('/facturation-electronique/e-reporting', [EReportingAssessmentController::class, 'assess'])
        ->name('electronic-invoicing.reporting.assess');
    Route::get('/facturation-electronique/e-reporting/periode', [EReportingAssessmentController::class, 'period'])
        ->name('electronic-invoicing.reporting.period');
    Route::get('/invoices/{invoice}/reporting-assessment', [EReportingAssessmentController::class, 'showInvoice'])
        ->name('invoices.reporting-assessment');
    Route::post('/invoices/{invoice}/reporting-assessment', [EReportingAssessmentController::class, 'saveInvoice'])
        ->name('invoices.save-reporting-assessment');
    Route::get('/invoices/{invoice}/reporting-assessment/payments/{payment}', [\App\Http\Controllers\PaymentReportingAllocationController::class, 'show'])
        ->name('invoices.reporting-payment');
    Route::post('/invoices/{invoice}/reporting-assessment/payments/{payment}', [\App\Http\Controllers\PaymentReportingAllocationController::class, 'save'])
        ->name('invoices.save-reporting-payment');

    Route::post(
        '/facturation-electronique/connect',
        [SuperPdpController::class, 'connect']
    )->name('electronic-invoicing.connect');

    Route::post(
        '/facturation-electronique/renouveler',
        [SuperPdpController::class, 'refreshConnection']
    )->middleware('throttle:superpdp-oauth-refresh')->name('electronic-invoicing.refresh');

    Route::get(
        '/facturation-electronique/callback',
        [SuperPdpController::class, 'callback']
    )->name('electronic-invoicing.callback');

    Route::post(
        '/facturation-electronique/synchroniser',
        [SuperPdpController::class, 'syncInvoices']
    )->middleware('throttle:6,1')->name('electronic-invoicing.sync');

    Route::post(
        '/facturation-electronique/disconnect',
        [SuperPdpController::class, 'disconnect']
    )->name('electronic-invoicing.disconnect');

    /*
    |--------------------------------------------------------------------------
    | Factures fournisseurs reçues
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/factures-recues',
        [SupplierInvoiceController::class, 'index']
    )->name('supplier-invoices.index');

    Route::get(
        '/factures-recues/{supplierInvoice}',
        [SupplierInvoiceController::class, 'show']
    )->name('supplier-invoices.show');

    Route::get(
        '/factures-recues/{supplierInvoice}/xml',
        [SupplierInvoiceController::class, 'downloadXml']
    )->name('supplier-invoices.xml');

    Route::post('/factures-recues/{supplierInvoice}/statuts', [SupplierInvoiceController::class, 'synchronizeEvents'])
        ->middleware('throttle:6,1')
        ->name('supplier-invoices.events.sync');

    Route::get(
        '/factures-recues/{supplierInvoice}/json',
        [SupplierInvoiceController::class, 'downloadJson']
    )->name('supplier-invoices.json');

    Route::get(
        '/supplier-invoices/{supplierInvoice}/pdf',
        [SupplierInvoiceController::class, 'downloadPdf']
    )->name('supplier-invoices.pdf');

    Route::post(
        '/factures-recues/{supplierInvoice}/paiements',
        [SupplierInvoiceController::class, 'storePayment']
    )->name('supplier-invoices.payments.store');

    Route::put(
        '/factures-recues/{supplierInvoice}/paiements/{payment}',
        [SupplierInvoiceController::class, 'updatePayment']
    )->name('supplier-invoices.payments.update');

    Route::delete(
        '/factures-recues/{supplierInvoice}/paiements/{payment}',
        [SupplierInvoiceController::class, 'destroyPayment']
    )->name('supplier-invoices.payments.destroy');

    /*
    |--------------------------------------------------------------------------
    | Paramètres de l'entreprise
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/company',
        [CompanySettingController::class, 'edit']
    )->name('company.edit');

    Route::post(
        '/company',
        [CompanySettingController::class, 'update']
    )->name('company.update');

    /*
    |--------------------------------------------------------------------------
    | Abonnement et facturation
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/billing',
        [SubscriptionController::class, 'index']
    )->name('billing.index');

    Route::post(
        '/subscribe/{plan}',
        [SubscriptionController::class, 'subscribe']
    )->name('billing.subscribe');

    Route::get(
        '/subscribe/success',
        [SubscriptionController::class, 'success']
    )->name('billing.success');

    Route::get(
        '/subscribe/cancel',
        [SubscriptionController::class, 'cancel']
    )->name('billing.cancel');

    Route::post(
        '/billing/portal',
        [BillingController::class, 'portal']
    )->name('billing.portal');
});
