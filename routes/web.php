<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\BrandingAssetController;
use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientImportController;
use App\Http\Controllers\ClientPortalController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentSignatureController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\MeasurementController;
use App\Http\Controllers\MyposNotificationController;
use App\Http\Controllers\OfflineController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentRequestController;
use App\Http\Controllers\PdfController;
use App\Http\Controllers\PdfViewerController;
use App\Http\Controllers\PhotoController;
use App\Http\Controllers\PlanningController;
use App\Http\Controllers\PortalDocumentController;
use App\Http\Controllers\PortalOpenPaymentController;
use App\Http\Controllers\PortalPagesController;
use App\Http\Controllers\PortalPaymentRequestController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\QuickQuoteController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\QuoteRequestController;
use App\Http\Controllers\QuoteRequestFormController;
use App\Http\Controllers\ReminderController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\Settings;
use App\Http\Controllers\SitePostController;
use App\Http\Controllers\SiteStatsCollectController;
use App\Http\Controllers\SiteStatsController;
use App\Http\Controllers\StatisticsController;
use App\Http\Controllers\TrashController;
use App\Http\Controllers\WixArchiveController;
use App\Http\Controllers\WorkHourController;
use App\Http\Controllers\WorksiteController;
use Illuminate\Support\Facades\Route;

Route::resourceVerbs(['create' => 'nouveau', 'edit' => 'modifier']);

Route::get('/marque/{kind}', [BrandingAssetController::class, 'show'])
    ->whereIn('kind', array_keys(BrandingAssetController::KINDS))
    ->name('branding.image');

// Page de secours du mode hors connexion (mise en cache par le service worker).
Route::get('/hors-ligne', [OfflineController::class, 'page'])->name('offline');

// Lien permanent « montant libre » (code secret donné par l'entreprise). Les deux limites partagent le
// même compteur : l'envoi du formulaire est en pratique limité à 10 par minute et par visiteur.
Route::middleware('throttle:60,1')->where(['code' => '[A-Za-z0-9]{16,40}'])->group(function () {
    Route::get('/payer/{code}', [PortalOpenPaymentController::class, 'show'])->name('portal.pay-open');
    Route::post('/payer/{code}', [PortalOpenPaymentController::class, 'start'])->middleware('throttle:20,1')->name('portal.pay-open.start');
    Route::match(['get', 'post'], '/payer/{code}/merci', [PortalOpenPaymentController::class, 'thanks'])->name('portal.pay-open.thanks');
    Route::match(['get', 'post'], '/payer/{code}/annule', [PortalOpenPaymentController::class, 'cancelled'])->name('portal.pay-open.cancelled');
});

// Agenda d'une personne pour le calendrier du téléphone (lien secret personnel, voir « Mon compte »).
Route::get('/agenda/{token}.ics', [CalendarFeedController::class, 'show'])->where('token', '[A-Za-z0-9]{48}')
    ->middleware('throttle:60,1')->name('calendar.feed');

// Espace client (lien secret, sans compte).
Route::middleware('throttle:60,1')->where(['token' => '[A-Za-z0-9]{32,64}'])->group(function () {
    Route::get('/d/{token}', [ClientPortalController::class, 'quote'])->name('portal.quote');
    Route::get('/d/{token}/pdf', [ClientPortalController::class, 'quotePdf'])->name('portal.quote.pdf');
    Route::post('/d/{token}/accepter', [ClientPortalController::class, 'sign'])->middleware('throttle:10,1')->name('portal.quote.sign');
    Route::post('/d/{token}/refuser', [ClientPortalController::class, 'refuse'])->middleware('throttle:10,1')->name('portal.quote.refuse');
    Route::post('/d/{token}/garder', [ClientPortalController::class, 'keep'])->middleware('throttle:10,1')->name('portal.quote.keep');
    Route::post('/d/{token}/modification', [ClientPortalController::class, 'requestChange'])->middleware('throttle:10,1')->name('portal.quote.change');
    Route::get('/d/{token}/urgence', [ClientPortalController::class, 'urgent'])->name('portal.quote.urgent');
    Route::post('/d/{token}/urgence', [ClientPortalController::class, 'confirmUrgent'])->middleware('throttle:10,1')->name('portal.quote.urgent.confirm');
    Route::get('/d/{token}/photos/{photo}/{variant}', [PortalDocumentController::class, 'quotePhoto'])->whereNumber('photo')->whereIn('variant', ['mini', 'photo'])->name('portal.quote.photo');
    Route::get('/f/{token}', [ClientPortalController::class, 'invoice'])->name('portal.invoice');
    Route::get('/f/{token}/photos/{photo}/{variant}', [PortalDocumentController::class, 'invoicePhoto'])->whereNumber('photo')->whereIn('variant', ['mini', 'photo'])->name('portal.invoice.photo');
    Route::get('/p/{token}', [PortalPaymentRequestController::class, 'show'])->name('portal.payment-request');
    Route::get('/p/{token}/payer', [PortalPaymentRequestController::class, 'pay'])->middleware('throttle:10,1')->name('portal.payment-request.pay');
    Route::match(['get', 'post'], '/p/{token}/paiement-ok', [PortalPaymentRequestController::class, 'paid'])->name('portal.payment-request.paid');
    Route::match(['get', 'post'], '/p/{token}/paiement-annule', [PortalPaymentRequestController::class, 'cancelled'])->name('portal.payment-request.cancelled');
    Route::get('/doc/{token}', [PortalDocumentController::class, 'show'])->name('portal.document');
    Route::get('/doc/{token}/fichier', [PortalDocumentController::class, 'file'])->name('portal.document.file');
    Route::post('/doc/{token}/signer', [PortalDocumentController::class, 'sign'])->middleware('throttle:10,1')->name('portal.document.sign');
    Route::get('/r/{token}', [ClientPortalController::class, 'report'])->name('portal.report');
    Route::get('/f/{token}/pdf', [ClientPortalController::class, 'invoicePdf'])->name('portal.invoice.pdf');
    Route::get('/f/{token}/payer', [ClientPortalController::class, 'pay'])->middleware('throttle:10,1')->name('portal.invoice.pay');
    // Retours du navigateur depuis la page myPOS (POST sans jeton CSRF, voir bootstrap/app.php).
    Route::match(['get', 'post'], '/f/{token}/paiement-ok', [ClientPortalController::class, 'paid'])->name('portal.invoice.paid');
    Route::match(['get', 'post'], '/f/{token}/paiement-annule', [ClientPortalController::class, 'payCancelled'])->name('portal.invoice.pay-cancel');
});

// Pages publiques de l'adresse client : accueil, CGV, remboursement, mentions légales, paiement.
Route::get('/accueil', [PortalPagesController::class, 'home'])->name('portal.home');
Route::get('/conditions-generales-de-vente', [PortalPagesController::class, 'cgv'])->name('portal.cgv');
Route::get('/remboursement-et-annulation', [PortalPagesController::class, 'refunds'])->name('portal.refunds');
Route::get('/mentions-legales', [PortalPagesController::class, 'legal'])->name('portal.legal');
Route::get('/paiement-en-ligne', [PortalPagesController::class, 'payment'])->name('portal.payment');
Route::post('/paiement-en-ligne', [PortalPagesController::class, 'findInvoice'])->middleware('throttle:10,1')->name('portal.payment.find');

// Statistiques du site internet : visites et clics envoyés par le script « s.js » (sans cookie).
Route::post('/stats/collect', SiteStatsCollectController::class)->middleware('throttle:120,1')->name('portal.site.collect');

// Demande de devis depuis le site internet (page publique, adresse client).
Route::get('/demande-de-devis', [QuoteRequestFormController::class, 'create'])->name('portal.request');
Route::post('/demande-de-devis', [QuoteRequestFormController::class, 'store'])->middleware('throttle:5,1')->name('portal.request.store');
Route::get('/demande-de-devis/merci', [QuoteRequestFormController::class, 'thanks'])->name('portal.request.thanks');

// Notification de paiement envoyée par myPOS (serveur à serveur, signée).
Route::post('/mypos/notification', MyposNotificationController::class)->middleware('throttle:60,1')->name('portal.mypos.notify');

Route::middleware('guest')->group(function () {
    Route::get('/connexion', [LoginController::class, 'create'])->name('login');
    Route::post('/connexion', [LoginController::class, 'store'])->middleware('throttle:20,1');

    Route::get('/mot-de-passe-oublie', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/mot-de-passe-oublie', [PasswordResetController::class, 'email'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reinitialiser/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reinitialiser', [PasswordResetController::class, 'update'])->middleware('throttle:5,1')->name('password.update');
});

Route::middleware(['auth', 'auth.session'])->group(function () {
    Route::post('/deconnexion', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('/recherche', SearchController::class)->name('search');
    Route::get('/guide', GuideController::class)->name('guide');
    // Bouton « Documents » : réouvre la dernière liste consultée (devis ou factures).
    Route::get('/documents', [QuoteController::class, 'documents'])->name('documents');
    Route::get('/apercu-pdf', PdfViewerController::class)->name('pdf.view');
    Route::get('/hors-ligne/jeton', [OfflineController::class, 'token'])->name('offline.token');
    Route::get('/hors-ligne/pages', [OfflineController::class, 'pages'])->name('offline.pages');
    Route::get('/statistiques', StatisticsController::class)->name('statistics');
    Route::prefix('statistiques/site')->name('site-stats.')->group(function () {
        Route::get('/', [SiteStatsController::class, 'index'])->name('index');
        Route::put('/wordpress', [SiteStatsController::class, 'saveApp'])->name('wpcom.app');
        Route::get('/wordpress/connexion', [SiteStatsController::class, 'connect'])->name('wpcom.connect');
        Route::get('/wordpress/retour', [SiteStatsController::class, 'callback'])->name('wpcom.callback');
        Route::post('/wordpress/actualiser', [SiteStatsController::class, 'sync'])->middleware('throttle:10,1')->name('wpcom.sync');
        Route::delete('/wordpress', [SiteStatsController::class, 'disconnect'])->name('wpcom.disconnect');
    });

    Route::get('/clients/importer', [ClientImportController::class, 'create'])->name('clients.import');
    Route::post('/clients/importer/apercu', [ClientImportController::class, 'preview'])->middleware('throttle:20,1')->name('clients.import.preview');
    Route::post('/clients/importer', [ClientImportController::class, 'store'])->name('clients.import.store');

    Route::resource('clients', ClientController::class)
        ->parameters(['clients' => 'client'])
        ->names('clients')
        ->whereNumber('client');

    Route::get('/clients/{client}/chantiers/nouveau', [WorksiteController::class, 'create'])->name('worksites.create');
    Route::post('/clients/{client}/chantiers', [WorksiteController::class, 'store'])->name('worksites.store');
    Route::get('/chantiers/{worksite}/modifier', [WorksiteController::class, 'edit'])->name('worksites.edit');
    Route::put('/chantiers/{worksite}', [WorksiteController::class, 'update'])->name('worksites.update');
    Route::delete('/chantiers/{worksite}', [WorksiteController::class, 'destroy'])->name('worksites.destroy');

    Route::get('/devis/express', [QuickQuoteController::class, 'create'])->name('quotes.express');
    Route::post('/devis/express/apercu', [QuickQuoteController::class, 'preview'])->name('quotes.express.preview');
    Route::post('/devis/express', [QuickQuoteController::class, 'store'])->name('quotes.express.store');

    Route::resource('devis', QuoteController::class)
        ->parameters(['devis' => 'quote'])
        ->names('quotes')
        ->whereNumber('quote');
    Route::prefix('devis/{quote}')->whereNumber('quote')->name('quotes.')->group(function () {
        Route::post('/envoye', [QuoteController::class, 'send'])->name('send');
        Route::post('/accepte', [QuoteController::class, 'accept'])->name('accept');
        Route::post('/refuse', [QuoteController::class, 'refuse'])->name('refuse');
        Route::post('/nouvelle-version', [QuoteController::class, 'revise'])->name('revise');
        Route::post('/dupliquer', [QuoteController::class, 'duplicate'])->name('duplicate');
        Route::post('/autre-proposition', [QuoteController::class, 'addProposal'])->name('proposal.add');
        Route::put('/proposition', [QuoteController::class, 'renameProposal'])->name('proposal.update');
        Route::post('/reproposer', [QuoteController::class, 'reopenProposal'])->name('proposal.reopen');
        Route::post('/garder-le-choix', [QuoteController::class, 'keepProposal'])->name('proposal.keep');
        Route::post('/facturer', [InvoiceController::class, 'fromQuote'])->name('invoice');
        Route::get('/pdf', [PdfController::class, 'quote'])->name('pdf');
        Route::get('/signature', [QuoteController::class, 'signature'])->name('signature');
        Route::get('/signer-sur-place', [QuoteController::class, 'onSite'])->name('on-site');
        Route::post('/signer-sur-place', [QuoteController::class, 'signOnSite'])->middleware('throttle:10,1')->name('on-site.sign');
        Route::get('/urgence', [QuoteController::class, 'urgent'])->name('urgent');
        Route::post('/urgence', [QuoteController::class, 'confirmUrgent'])->middleware('throttle:10,1')->name('urgent.confirm');
        Route::get('/urgence/signature', [QuoteController::class, 'urgentSignature'])->name('urgent-signature');
        // Secteur protégé (Bâtiments de France) autour du chantier : service public de l'IGN, à la demande.
        Route::post('/secteur-protege', [QuoteController::class, 'urbanism'])->middleware('throttle:10,1')->name('urbanism');
    });

    Route::resource('factures', InvoiceController::class)
        ->parameters(['factures' => 'invoice'])
        ->names('invoices')
        ->whereNumber('invoice');
    Route::prefix('factures/{invoice}')->whereNumber('invoice')->name('invoices.')->group(function () {
        Route::post('/envoyee', [InvoiceController::class, 'send'])->name('send');
        Route::post('/corriger', [InvoiceController::class, 'correct'])->name('correct');
        Route::post('/annuler', [InvoiceController::class, 'cancel'])->name('cancel');
        Route::get('/pdf', [PdfController::class, 'invoice'])->name('pdf');
        Route::post('/pdf/mettre-a-jour', [PdfController::class, 'refreshInvoice'])->middleware('throttle:20,1')->name('pdf.refresh');
    });

    Route::get('/prestations/depuis-mes-devis', [CatalogController::class, 'harvest'])->name('catalog.harvest');
    Route::post('/prestations/depuis-mes-devis', [CatalogController::class, 'harvestStore'])->middleware('throttle:10,1')->name('catalog.harvest.store');
    Route::post('/prestations/depuis-mes-devis/retirer', [CatalogController::class, 'harvestDismiss'])->middleware('throttle:60,1')->name('catalog.harvest.dismiss');
    Route::post('/prestations/depuis-mes-devis/remettre', [CatalogController::class, 'harvestRestore'])->middleware('throttle:60,1')->name('catalog.harvest.restore');
    Route::get('/prestations/doublons', [CatalogController::class, 'duplicates'])->name('catalog.duplicates');
    Route::post('/prestations/doublons', [CatalogController::class, 'duplicatesMerge'])->middleware('throttle:10,1')->name('catalog.duplicates.merge');
    Route::resource('prestations', CatalogController::class)
        ->except('show')
        ->parameters(['prestations' => 'item'])
        ->names('catalog')
        ->whereNumber('item');
    Route::post('/prestations/categories', [CatalogController::class, 'storeCategory'])->name('catalog.categories.store');
    Route::put('/prestations/categories/{category}', [CatalogController::class, 'updateCategory'])->name('catalog.categories.update');

    Route::get('/archives-wix', [WixArchiveController::class, 'index'])->name('archives.index');
    Route::post('/archives-wix', [WixArchiveController::class, 'store'])->middleware('throttle:10,1')->name('archives.store');
    Route::get('/archives-wix/{archive}', [WixArchiveController::class, 'show'])->whereNumber('archive')->name('archives.show');

    Route::get('/relances', [ReminderController::class, 'index'])->name('reminders.index');
    Route::get('/factures/{invoice}/relancer', [ReminderController::class, 'show'])->whereNumber('invoice')->name('reminders.show');
    Route::post('/factures/{invoice}/relance', [ReminderController::class, 'track'])->whereNumber('invoice')->middleware('throttle:30,1')->name('reminders.track');

    Route::resource('planning', PlanningController::class)
        ->parameters(['planning' => 'intervention'])
        ->names('planning')
        ->whereNumber('intervention');
    Route::get('/planning/{intervention}/agenda.ics', [PlanningController::class, 'ics'])->whereNumber('intervention')->name('planning.ics');
    Route::put('/planning/{intervention}/provenance', [PlanningController::class, 'source'])->whereNumber('intervention')->name('planning.source');
    Route::post('/planning/{intervention}/fait', [PlanningController::class, 'done'])->whereNumber('intervention')->name('planning.done');
    Route::post('/planning/{intervention}/voirie', [PlanningController::class, 'roadPermit'])->whereNumber('intervention')->name('planning.road-permit');
    Route::get('/planning/{intervention}/fiche', [PlanningController::class, 'sheet'])->whereNumber('intervention')->name('planning.sheet');
    Route::get('/planning/{intervention}/fiche.pdf', [PlanningController::class, 'sheetPdf'])->whereNumber('intervention')->name('planning.sheet.pdf');

    Route::resource('rapports', ReportController::class)->except('index')
        ->parameters(['rapports' => 'report'])->names('reports')->whereNumber('report');
    Route::prefix('rapports/{report}')->whereNumber('report')->name('reports.')->group(function () {
        Route::get('/pdf', [ReportController::class, 'pdf'])->name('pdf');
        Route::post('/email', [ReportController::class, 'email'])->middleware('throttle:10,1')->name('email');
        Route::post('/partage', [ReportController::class, 'shared'])->middleware('throttle:30,1')->name('shared');
        Route::post('/devis', [ReportController::class, 'repairQuote'])->name('quote');
        Route::post('/photos', [PhotoController::class, 'attachToReport'])->name('photos');
        Route::post('/photos/ajout', [PhotoController::class, 'uploadToReport'])->middleware('throttle:60,1')->name('photos.upload');
    });

    // Frais d'une facture (visibles par le gérant seul).
    Route::get('/frais', [ExpenseController::class, 'index'])->name('expenses.index');
    Route::get('/frais/nouveau', [ExpenseController::class, 'create'])->name('expenses.create');
    Route::post('/frais', [ExpenseController::class, 'storeAny'])->name('expenses.store.any');
    Route::get('/frais/generaux', [ExpenseController::class, 'general'])->name('expenses.general');
    Route::post('/frais/generaux', [ExpenseController::class, 'storeGeneral'])->name('expenses.general.store');
    Route::get('/frais/chantier/{project}', [ExpenseController::class, 'project'])->whereNumber('project')->name('expenses.project');
    Route::post('/frais/chantier/{project}', [ExpenseController::class, 'storeForProject'])->whereNumber('project')->name('expenses.project.store');
    Route::put('/frais/chantier/{project}', [ExpenseController::class, 'renameProject'])->whereNumber('project')->name('expenses.project.rename');
    Route::get('/frais/devis/{quote}', [ExpenseController::class, 'quote'])->whereNumber('quote')->name('expenses.quote');
    Route::post('/frais/devis/{quote}', [ExpenseController::class, 'storeForQuote'])->whereNumber('quote')->name('expenses.quote.store');
    Route::post('/devis/{quote}/chantier', [ExpenseController::class, 'attachQuote'])->whereNumber('quote')->name('expenses.attach.quote');
    Route::post('/factures/{invoice}/chantier', [ExpenseController::class, 'attachInvoice'])->whereNumber('invoice')->name('expenses.attach.invoice');
    Route::get('/frais/facture/{invoice}', [ExpenseController::class, 'invoice'])->whereNumber('invoice')->name('expenses.invoice');
    Route::post('/factures/{invoice}/frais', [ExpenseController::class, 'store'])->whereNumber('invoice')->name('expenses.store');
    Route::delete('/frais/{expense}', [ExpenseController::class, 'destroy'])->whereNumber('expense')->name('expenses.destroy');
    // Heures passées sur un chantier (gérant seul, comme les frais).
    Route::post('/frais/chantier/{project}/heures', [WorkHourController::class, 'store'])->whereNumber('project')->name('expenses.hours.store');
    Route::delete('/frais/heures/{workHour}', [WorkHourController::class, 'destroy'])->whereNumber('workHour')->name('expenses.hours.destroy');
    Route::get('/frais/{expense}/ticket', [ExpenseController::class, 'receipt'])->whereNumber('expense')->name('expenses.receipt');

    Route::get('/demandes', [QuoteRequestController::class, 'index'])->name('requests.index');
    Route::get('/demandes/{quoteRequest}', [QuoteRequestController::class, 'show'])->whereNumber('quoteRequest')->name('requests.show');
    Route::post('/demandes/{quoteRequest}/traitee', [QuoteRequestController::class, 'toggle'])->whereNumber('quoteRequest')->name('requests.toggle');

    Route::get('/avis', [ReviewController::class, 'index'])->name('reviews.index');
    Route::get('/avis/{review}', [ReviewController::class, 'show'])->whereNumber('review')->name('reviews.show');
    Route::post('/avis/{review}/email', [ReviewController::class, 'email'])->whereNumber('review')->middleware('throttle:10,1')->name('reviews.email');
    Route::post('/avis/{review}/envoye', [ReviewController::class, 'track'])->whereNumber('review')->middleware('throttle:30,1')->name('reviews.track');
    Route::post('/avis/{review}/ignorer', [ReviewController::class, 'skip'])->whereNumber('review')->name('reviews.skip');
    Route::post('/factures/{invoice}/avis', [ReviewController::class, 'store'])->whereNumber('invoice')->name('reviews.store');

    Route::get('/entretiens', [MaintenanceController::class, 'index'])->name('maintenance.index');
    Route::post('/entretiens/analyser', [MaintenanceController::class, 'scan'])->middleware('throttle:5,1')->name('maintenance.scan');
    Route::get('/entretiens/{reminder}', [MaintenanceController::class, 'show'])->whereNumber('reminder')->name('maintenance.show');
    Route::post('/entretiens/{reminder}/relance', [MaintenanceController::class, 'track'])->whereNumber('reminder')->middleware('throttle:30,1')->name('maintenance.track');
    Route::put('/entretiens/{reminder}', [MaintenanceController::class, 'update'])->whereNumber('reminder')->name('maintenance.update');
    Route::post('/clients/{client}/entretiens', [MaintenanceController::class, 'store'])->whereNumber('client')->name('maintenance.store');

    Route::get('/paiements', [PaymentController::class, 'index'])->name('payments.index');
    Route::get('/paiements/encaisser', [PaymentRequestController::class, 'create'])->name('payments.requests.create');
    Route::post('/paiements/encaisser', [PaymentRequestController::class, 'store'])->middleware('throttle:30,1')->name('payments.requests.store');
    Route::get('/paiements/demandes/{paymentRequest}', [PaymentRequestController::class, 'show'])->whereNumber('paymentRequest')->name('payments.requests.show');
    Route::delete('/paiements/demandes/{paymentRequest}', [PaymentRequestController::class, 'cancel'])->whereNumber('paymentRequest')->name('payments.requests.cancel');
    Route::post('/paiements/demandes/{paymentRequest}/email', [PaymentRequestController::class, 'email'])->whereNumber('paymentRequest')->middleware('throttle:10,1')->name('payments.requests.email');
    Route::post('/factures/{invoice}/paiements', [PaymentController::class, 'store'])->whereNumber('invoice')->name('payments.store');
    Route::delete('/paiements/{payment}', [PaymentController::class, 'destroy'])->whereNumber('payment')->name('payments.destroy');
    Route::post('/paiements/{payment}/rattacher', [PaymentController::class, 'attach'])->whereNumber('payment')->name('payments.attach');

    // Métré et calcul des matériaux.
    Route::prefix('metres/{measurement}')->whereNumber('measurement')->name('measurements.')->group(function () {
        Route::post('/devis', [MeasurementController::class, 'toQuote'])->name('quote');
        Route::post('/devis-variantes', [MeasurementController::class, 'toQuoteVariants'])->name('quote.variants');
        Route::get('/comparer', [MeasurementController::class, 'compare'])->name('compare');
        Route::post('/dupliquer', [MeasurementController::class, 'duplicate'])->name('duplicate');
        Route::get('/commande', [MeasurementController::class, 'order'])->name('order');
        Route::get('/commande.pdf', [MeasurementController::class, 'orderPdf'])->name('order.pdf');
        Route::post('/commande/envoyer', [MeasurementController::class, 'sendOrder'])->middleware('throttle:10,1')->name('order.send');
        Route::put('/reel', [MeasurementController::class, 'actuals'])->name('actuals');
        Route::put('/maison', [MeasurementController::class, 'saveHouse'])->name('house');
        Route::post('/corriger', [MeasurementController::class, 'fix'])->name('fix');
        Route::post('/photos', [PhotoController::class, 'uploadToMeasurement'])->middleware('throttle:60,1')->name('photos.upload');
    });
    Route::put('/devis/{quote}/metre', [MeasurementController::class, 'annex'])->whereNumber('quote')->name('quotes.measurement');
    Route::resource('metres', MeasurementController::class)->parameters(['metres' => 'measurement'])->names('measurements')->whereNumber('measurement');

    Route::get('/photos', [PhotoController::class, 'index'])->name('photos.index');
    // Simulation de couleur directe : la photo est prise ou choisie sur la page.
    Route::get('/photos/simulation', [PhotoController::class, 'simulator'])->name('photos.simulator');
    Route::post('/photos/simulation', [PhotoController::class, 'storeSimulator'])->middleware('throttle:30,1')->name('photos.simulator.store');
    // Simulation de couleur : « Mes couleurs » partagées par l'équipe.
    Route::post('/photos/couleurs', [PhotoController::class, 'storeColor'])->middleware('throttle:30,1')->name('photos.colors.store');
    Route::delete('/photos/couleurs/{index}', [PhotoController::class, 'destroyColor'])->whereNumber('index')->name('photos.colors.destroy');
    // Publier un chantier sur le site (rubrique « Réalisations ») : gérant seulement.
    Route::prefix('publications')->name('site-posts.')->controller(SitePostController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/nouvelle', 'create')->name('create');
        Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
        Route::get('/{sitePost}', 'edit')->whereNumber('sitePost')->name('edit');
        Route::put('/{sitePost}', 'update')->whereNumber('sitePost')->middleware('throttle:30,1')->name('update');
        Route::post('/{sitePost}/en-ligne', 'publish')->whereNumber('sitePost')->middleware('throttle:20,1')->name('publish');
        Route::post('/{sitePost}/retirer', 'unpublish')->whereNumber('sitePost')->middleware('throttle:20,1')->name('unpublish');
        Route::delete('/{sitePost}', 'destroy')->whereNumber('sitePost')->name('destroy');
        Route::get('/{sitePost}/photos/{index}/{variant}', 'image')->whereNumber(['sitePost', 'index'])->whereIn('variant', ['mini', 'photo'])->name('image');
    });
    Route::get('/chantiers/{worksite}/photos', [PhotoController::class, 'worksite'])->whereNumber('worksite')->name('photos.worksite');
    Route::post('/chantiers/{worksite}/photos', [PhotoController::class, 'store'])->whereNumber('worksite')->middleware('throttle:60,1')->name('photos.store');
    Route::prefix('photos/{photo}')->whereNumber('photo')->name('photos.')->group(function () {
        Route::put('/', [PhotoController::class, 'update'])->name('update');
        Route::delete('/', [PhotoController::class, 'destroy'])->name('destroy');
        Route::post('/annotation', [PhotoController::class, 'annotate'])->name('annotate');
        Route::get('/couleur', [PhotoController::class, 'simulate'])->name('simulate');
        Route::post('/couleur', [PhotoController::class, 'storeSimulation'])->middleware('throttle:30,1')->name('simulation');
        Route::get('/{variant}', [PhotoController::class, 'file'])->whereIn('variant', ['mini', 'photo', 'original'])->name('file');
    });
    Route::post('/devis/{quote}/photos', [PhotoController::class, 'attachToQuote'])->whereNumber('quote')->name('quotes.photos');
    Route::post('/factures/{invoice}/photos', [PhotoController::class, 'attachToInvoice'])->whereNumber('invoice')->name('invoices.photos');
    Route::post('/devis/{quote}/photos/ajout', [PhotoController::class, 'uploadToQuote'])->whereNumber('quote')->middleware('throttle:60,1')->name('quotes.photos.upload');
    Route::post('/factures/{invoice}/photos/ajout', [PhotoController::class, 'uploadToInvoice'])->whereNumber('invoice')->middleware('throttle:60,1')->name('invoices.photos.upload');

    Route::post('/clients/{client}/documents', [AttachmentController::class, 'store'])->whereNumber('client')->name('attachments.store');
    Route::post('/devis/{quote}/documents', [AttachmentController::class, 'storeForQuote'])->whereNumber('quote')->middleware('throttle:30,1')->name('attachments.quote.store');
    Route::post('/factures/{invoice}/documents', [AttachmentController::class, 'storeForInvoice'])->whereNumber('invoice')->middleware('throttle:30,1')->name('attachments.invoice.store');
    Route::get('/documents/{attachment}', [AttachmentController::class, 'show'])->whereNumber('attachment')->name('attachments.show');
    Route::delete('/documents/{attachment}', [AttachmentController::class, 'destroy'])->whereNumber('attachment')->name('attachments.destroy');
    Route::get('/documents/faire-signer', [DocumentSignatureController::class, 'create'])->name('attachments.sign.create');
    Route::post('/documents/faire-signer', [DocumentSignatureController::class, 'store'])->middleware('throttle:20,1')->name('attachments.sign.store');
    Route::prefix('documents/{attachment}')->whereNumber('attachment')->name('attachments.sign.')->group(function () {
        Route::post('/signature', [DocumentSignatureController::class, 'request'])->name('request');
        Route::delete('/signature', [DocumentSignatureController::class, 'cancel'])->name('cancel');
        Route::post('/signature/email', [DocumentSignatureController::class, 'email'])->middleware('throttle:10,1')->name('email');
        Route::get('/signer-sur-place', [DocumentSignatureController::class, 'onSite'])->name('on-site');
        Route::post('/signer-sur-place', [DocumentSignatureController::class, 'signOnSite'])->middleware('throttle:10,1')->name('on-site.store');
    });

    Route::post('/notifications/abonnement', [PushController::class, 'subscribe'])->middleware('throttle:20,1')->name('push.subscribe');
    Route::post('/notifications/desabonnement', [PushController::class, 'unsubscribe'])->name('push.unsubscribe');
    Route::post('/notifications/test', [PushController::class, 'test'])->middleware('throttle:5,1')->name('push.test');

    Route::get('/emails', [EmailController::class, 'index'])->name('emails.index');
    Route::get('/emails/nouveau', [EmailController::class, 'create'])->name('emails.create');
    Route::post('/emails', [EmailController::class, 'store'])->middleware('throttle:30,1')->name('emails.store');
    Route::get('/emails/{email}', [EmailController::class, 'show'])->whereNumber('email')->name('emails.show');

    Route::get('/corbeille', [TrashController::class, 'index'])->name('trash.index');
    Route::post('/corbeille/factures/{id}', [TrashController::class, 'restoreInvoice'])->whereNumber('id')->name('trash.invoices.restore');
    Route::post('/corbeille/devis/{id}', [TrashController::class, 'restoreQuote'])->whereNumber('id')->name('trash.quotes.restore');
    Route::post('/corbeille/clients/{id}', [TrashController::class, 'restoreClient'])->whereNumber('id')->name('trash.clients.restore');
    Route::post('/corbeille/chantiers/{id}', [TrashController::class, 'restoreWorksite'])->whereNumber('id')->name('trash.worksites.restore');

    Route::prefix('reglages')->name('settings.')->group(function () {
        Route::redirect('/', '/reglages/entreprise')->name('index');

        Route::get('/entreprise', [Settings\CompanyController::class, 'edit'])->name('company');
        Route::put('/entreprise', [Settings\CompanyController::class, 'update']);

        Route::get('/apparence', [Settings\BrandingController::class, 'edit'])->name('branding');
        Route::post('/apparence', [Settings\BrandingController::class, 'update']);
        Route::post('/apparence/reinitialiser', [Settings\BrandingController::class, 'reset'])->name('branding.reset');
        Route::get('/apparence/cachet', [Settings\BrandingController::class, 'stamp'])->name('branding.stamp');

        Route::get('/tva', [Settings\VatController::class, 'edit'])->name('vat');
        Route::put('/tva/regime', [Settings\VatController::class, 'updateRegime'])->name('vat.regime');
        Route::post('/tva/taux', [Settings\VatController::class, 'storeRate'])->name('vat.rates.store');
        Route::put('/tva/taux/{rate}', [Settings\VatController::class, 'updateRate'])->name('vat.rates.update');
        Route::post('/tva/unites', [Settings\VatController::class, 'storeUnit'])->name('units.store');
        Route::put('/tva/unites/{unit}', [Settings\VatController::class, 'updateUnit'])->name('units.update');

        Route::get('/documents', [Settings\DocumentsController::class, 'edit'])->name('documents');
        Route::put('/documents', [Settings\DocumentsController::class, 'update']);

        Route::get('/assurance', [Settings\InsuranceController::class, 'edit'])->name('insurance');
        Route::put('/assurance', [Settings\InsuranceController::class, 'update']);
        Route::get('/assurance/attestations/{certificate}', [Settings\InsuranceController::class, 'download'])->name('insurance.certificate');
        Route::post('/assurance/attestations/{certificate}/pages', [Settings\InsuranceController::class, 'pages'])->name('insurance.pages');

        Route::get('/emails', [Settings\EmailSettingsController::class, 'edit'])->name('emails');
        Route::put('/emails', [Settings\EmailSettingsController::class, 'update']);
        Route::put('/emails/messages', [Settings\EmailSettingsController::class, 'updateShareTexts'])->name('emails.share');
        Route::put('/emails/avis', [Settings\EmailSettingsController::class, 'updateReviews'])->name('emails.reviews');
        Route::put('/emails/relance-devis', [Settings\EmailSettingsController::class, 'updateQuoteFollowUps'])->name('emails.quote-follow-ups');
        Route::put('/emails/relance-liens', [Settings\EmailSettingsController::class, 'updatePendingReminders'])->name('emails.pending-reminders');
        Route::put('/emails/relances', [Settings\EmailSettingsController::class, 'updateReminders'])->name('emails.reminders');
        Route::post('/emails/test', [Settings\EmailSettingsController::class, 'test'])->middleware('throttle:5,1')->name('emails.test');
        Route::post('/emails/modeles', [Settings\EmailSettingsController::class, 'storeTemplate'])->name('emails.templates.store');
        Route::put('/emails/modeles/{template}', [Settings\EmailSettingsController::class, 'updateTemplate'])->name('emails.templates.update');
        Route::delete('/emails/modeles/{template}', [Settings\EmailSettingsController::class, 'destroyTemplate'])->name('emails.templates.destroy');

        Route::get('/affichage', [Settings\DisplayController::class, 'edit'])->name('display');
        Route::put('/affichage', [Settings\DisplayController::class, 'update']);
        Route::post('/affichage/par-defaut', [Settings\DisplayController::class, 'reset'])->name('display.reset');

        Route::get('/formulaire-site', [Settings\SiteFormController::class, 'edit'])->name('site-form');
        Route::put('/formulaire-site', [Settings\SiteFormController::class, 'update']);
        Route::post('/formulaire-site/apercu', [Settings\SiteFormController::class, 'preview'])->middleware('throttle:10,1')->name('site-form.preview');

        Route::get('/publication-site', [Settings\PublishingController::class, 'edit'])->name('publishing');
        Route::put('/publication-site', [Settings\PublishingController::class, 'update']);
        Route::post('/publication-site/test-wordpress', [Settings\PublishingController::class, 'testWordpress'])->middleware('throttle:10,1')->name('publishing.wordpress');
        Route::post('/publication-site/test-claude', [Settings\PublishingController::class, 'testClaude'])->middleware('throttle:10,1')->name('publishing.claude');
        Route::get('/publication-site/relier', [Settings\PublishingController::class, 'connect'])->middleware('throttle:10,1')->name('publishing.connect');
        Route::get('/publication-site/retour-wordpress', [Settings\PublishingController::class, 'linked'])->middleware('throttle:10,1')->name('publishing.linked');

        Route::get('/paiement', [Settings\PaymentController::class, 'edit'])->name('payments');
        Route::put('/paiement', [Settings\PaymentController::class, 'update']);
        Route::post('/paiement/test-connexion', [Settings\PaymentController::class, 'check'])->middleware('throttle:10,1')->name('payments.check');

        Route::get('/numerotation', [Settings\NumberingController::class, 'edit'])->name('numbering');
        Route::put('/numerotation', [Settings\NumberingController::class, 'update']);

        Route::get('/materiaux', [Settings\MaterialsController::class, 'edit'])->name('materials');
        Route::put('/materiaux', [Settings\MaterialsController::class, 'update']);
        Route::post('/materiaux/reinitialiser', [Settings\MaterialsController::class, 'reset'])->name('materials.reset');
        Route::post('/materiaux/ajuster', [Settings\MaterialsController::class, 'adjust'])->name('materials.adjust');

        Route::get('/main-d-oeuvre', [Settings\LaborController::class, 'edit'])->name('labor');
        Route::put('/main-d-oeuvre', [Settings\LaborController::class, 'update']);

        Route::get('/textes', [Settings\TextTemplateController::class, 'edit'])->name('texts');
        Route::post('/textes', [Settings\TextTemplateController::class, 'store'])->name('texts.store');
        Route::put('/textes/{template}', [Settings\TextTemplateController::class, 'update'])->name('texts.update');
        Route::delete('/textes/{template}', [Settings\TextTemplateController::class, 'destroy'])->name('texts.destroy');

        Route::get('/compte', [Settings\AccountController::class, 'edit'])->name('account');
        Route::put('/compte/profil', [Settings\AccountController::class, 'updateProfile'])->name('account.profile');
        Route::put('/compte/mot-de-passe', [Settings\AccountController::class, 'updatePassword'])->name('account.password');
        Route::post('/compte/deconnecter-appareils', [Settings\AccountController::class, 'logoutOthers'])->middleware('throttle:5,1')->name('account.logout-others');
        Route::post('/compte/agenda', [Settings\AccountController::class, 'calendar'])->middleware('throttle:10,1')->name('account.calendar');
        Route::delete('/compte/agenda', [Settings\AccountController::class, 'calendarOff'])->name('account.calendar.destroy');
        Route::get('/journal', [Settings\AccountController::class, 'journal'])->name('journal');

        Route::get('/acces-claude', [Settings\ApiTokenController::class, 'index'])->name('api');
        Route::post('/acces-claude', [Settings\ApiTokenController::class, 'store'])->middleware('throttle:10,1')->name('api.store');
        Route::delete('/acces-claude/{token}', [Settings\ApiTokenController::class, 'destroy'])->whereNumber('token')->name('api.destroy');

        Route::get('/comptes', [Settings\UserController::class, 'index'])->name('users');
        Route::post('/comptes', [Settings\UserController::class, 'store'])->middleware('throttle:10,1')->name('users.store');
        Route::post('/comptes/{user}/invitation', [Settings\UserController::class, 'resend'])->whereNumber('user')->middleware('throttle:5,1')->name('users.resend');
        Route::post('/comptes/{user}/activation', [Settings\UserController::class, 'toggle'])->whereNumber('user')->name('users.toggle');
        Route::delete('/comptes/{user}', [Settings\UserController::class, 'destroy'])->whereNumber('user')->name('users.destroy');
        Route::delete('/comptes/{user}/agenda', [Settings\UserController::class, 'calendarOff'])->whereNumber('user')->name('users.calendar.destroy');

        Route::get('/sauvegardes', [Settings\BackupController::class, 'index'])->name('backups');
        Route::post('/sauvegardes', [Settings\BackupController::class, 'create'])->middleware('throttle:5,1')->name('backups.create');
        Route::get('/sauvegardes/{name}', [Settings\BackupController::class, 'download'])->name('backups.download');
    });

});
