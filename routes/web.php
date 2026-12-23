<?php

use App\Http\Controllers\AccessoryController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AfterSaleController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CashController;
use App\Http\Controllers\CashOperationController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CreditController;
use App\Http\Controllers\CreditDocumentController;
use App\Http\Controllers\CreditWorkflowController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerIdentityController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeductionRuleController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\PhoneModelController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\RecurringExpenseController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportExportController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SaleWorkflowController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\ShopContextController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\SuggestedPriceController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierPaymentController;
use App\Http\Controllers\SupplierReturnController;
use App\Http\Controllers\TradeInController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserPermissionController;
use App\Http\Middleware\EnsureAccountIsUsable;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/connexion', [LoginController::class, 'create'])->name('login');
    Route::post('/connexion', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware(['auth', EnsureAccountIsUsable::class])->group(function () {
    Route::post('/deconnexion', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/', DashboardController::class)->name('dashboard');
    Route::view('/menu', 'menu')->name('menu');
    Route::post('/boutique-consultee', [ShopContextController::class, 'update'])->name('shop-context.update');

    Route::middleware('can:parametres.gerer')->group(function () {
        Route::get('/reglages', [SettingController::class, 'edit'])->name('reglages.edit');
        Route::put('/reglages', [SettingController::class, 'update'])->name('reglages.update');
        Route::get('/reglages/deductions', [DeductionRuleController::class, 'edit'])->name('reglages.deductions.edit');
        Route::put('/reglages/deductions', [DeductionRuleController::class, 'update'])->name('reglages.deductions.update');
    });

    // Rapports : chaque rapport vérifie en plus ses propres droits.
    Route::middleware('can:rapports.voir')->prefix('rapports')->name('rapports.')->group(function () {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::get('/fichiers', [ReportExportController::class, 'index'])->name('exports.index');
        Route::post('/fichiers', [ReportExportController::class, 'store'])->name('exports.store');
        Route::get('/fichiers/{export}', [ReportExportController::class, 'download'])->name('exports.download');
        Route::post('/fichiers/{export}/relancer', [ReportExportController::class, 'retry'])->name('exports.retry');
        Route::get('/{report}', [ReportController::class, 'show'])->name('show');
    });

    // Stock de la boutique consultée (tous les rôles).
    Route::get('/stock', [StockController::class, 'devices'])->name('stock.devices');
    Route::get('/stock/accessoires', [StockController::class, 'accessories'])->name('stock.accessories');
    Route::get('/stock/accessoires/{product}', [ProductController::class, 'show'])->name('accessoires-stock.show');
    Route::patch('/stock/accessoires/{product}', [ProductController::class, 'update'])->name('accessoires-stock.update');
    Route::get('/appareils/{device}', [DeviceController::class, 'show'])->name('appareils.show');
    Route::patch('/appareils/{device}/prix', [DeviceController::class, 'updatePrice'])->name('appareils.prix');
    Route::get('/appareils/{device}/corriger', [DeviceController::class, 'edit'])->name('appareils.edit');
    Route::put('/appareils/{device}/corriger', [DeviceController::class, 'update'])->name('appareils.update');
    Route::post('/appareils/{device}/reparation', [DeviceController::class, 'finishRepair'])->name('appareils.reparation');
    Route::patch('/appareils/{device}/retrouve', [DeviceController::class, 'markFound'])->name('appareils.retrouve');

    // Factures fournisseurs (« arrivages » dans le code et les URL). Liste contrôlée par SupplierAccess.
    Route::get('/arrivages', [PurchaseController::class, 'index'])->name('arrivages.index');
    Route::middleware('can:stock.acheter')->group(function () {
        Route::get('/arrivages/nouveau', [PurchaseController::class, 'create'])->name('arrivages.create');
        Route::post('/arrivages', [PurchaseController::class, 'store'])->name('arrivages.store');
        Route::get('/stock/prix-suggere', SuggestedPriceController::class)->name('prix-suggere');
    });
    Route::get('/arrivages/{purchase}', [PurchaseController::class, 'show'])->name('arrivages.show');
    Route::post('/arrivages/{purchase}/paiements', [PurchaseController::class, 'pay'])->middleware('can:fournisseurs.payer')->name('arrivages.pay');
    Route::post('/arrivages/{purchase}/correction', [PurchaseController::class, 'correct'])->middleware('role:patron')->name('arrivages.correction');

    // Fournisseurs : fiches communes à toutes les boutiques. Lecture contrôlée par SupplierAccess,
    // création par SupplierRequest (fournisseurs.gerer, ou stock.acheter depuis une facture).
    Route::get('/fournisseurs', [SupplierController::class, 'index'])->name('fournisseurs.index');
    Route::post('/fournisseurs', [SupplierController::class, 'store'])->name('fournisseurs.store');
    Route::middleware('can:fournisseurs.gerer')->group(function () {
        Route::get('/fournisseurs/creer', [SupplierController::class, 'create'])->name('fournisseurs.create');
        Route::get('/fournisseurs/{supplier}/modifier', [SupplierController::class, 'edit'])->name('fournisseurs.edit');
        Route::put('/fournisseurs/{supplier}', [SupplierController::class, 'update'])->name('fournisseurs.update');
    });
    Route::get('/fournisseurs/{supplier}', [SupplierController::class, 'show'])->name('fournisseurs.show');
    Route::middleware('can:fournisseurs.payer')->group(function () {
        Route::get('/fournisseurs/{supplier}/paiements/creer', [SupplierPaymentController::class, 'create'])->name('fournisseurs.paiements.create');
        Route::post('/fournisseurs/{supplier}/paiements', [SupplierPaymentController::class, 'store'])->name('fournisseurs.paiements.store');
        Route::get('/fournisseurs/{supplier}/avoir', [SupplierPaymentController::class, 'createRefund'])->name('fournisseurs.avoir.create');
        Route::post('/fournisseurs/{supplier}/avoir', [SupplierPaymentController::class, 'storeRefund'])->name('fournisseurs.avoir.store');
    });
    Route::get('/paiements-fournisseur/{payment}', [SupplierPaymentController::class, 'show'])->name('paiements-fournisseur.show');
    Route::middleware('role:patron')->group(function () {
        Route::patch('/fournisseurs/{supplier}/archiver', [SupplierController::class, 'archive'])->name('fournisseurs.archive');
        Route::patch('/fournisseurs/{supplier}/reactiver', [SupplierController::class, 'restore'])->name('fournisseurs.restore');
        Route::patch('/paiements-fournisseur/{payment}/annuler', [SupplierPaymentController::class, 'cancel'])->name('paiements-fournisseur.cancel');
    });

    // Retours d'articles à un fournisseur. Répondre et annuler : droits contrôlés par les actions.
    Route::middleware('can:fournisseurs.retourner')->group(function () {
        Route::get('/retours-fournisseur', [SupplierReturnController::class, 'index'])->name('retours-fournisseur.index');
        Route::get('/retours-fournisseur/creer', [SupplierReturnController::class, 'create'])->name('retours-fournisseur.create');
        Route::post('/retours-fournisseur', [SupplierReturnController::class, 'store'])->name('retours-fournisseur.store');
        Route::get('/retours-fournisseur/imei', [SupplierReturnController::class, 'lookup'])->name('retours-fournisseur.lookup');
        Route::get('/retours-fournisseur/accessoires', [SupplierReturnController::class, 'accessories'])->name('retours-fournisseur.accessories');
        Route::get('/retours-fournisseur/{supplierReturn}', [SupplierReturnController::class, 'show'])->name('retours-fournisseur.show');
        Route::post('/retours-fournisseur/{supplierReturn}/lignes/{line}/reponse', [SupplierReturnController::class, 'answer'])->scopeBindings()->name('retours-fournisseur.answer');
        Route::patch('/retours-fournisseur/{supplierReturn}/annuler', [SupplierReturnController::class, 'cancel'])->name('retours-fournisseur.cancel');
    });

    // Inventaires de stock.
    Route::middleware('can:inventaires.faire')->group(function () {
        Route::get('/inventaires', [InventoryController::class, 'index'])->name('inventaires.index');
        Route::post('/inventaires', [InventoryController::class, 'store'])->name('inventaires.store');
        Route::get('/inventaires/{inventory}', [InventoryController::class, 'show'])->name('inventaires.show');
        Route::get('/inventaires/{inventory}/comptage', [InventoryController::class, 'count'])->name('inventaires.count');
        Route::post('/inventaires/{inventory}/scans', [InventoryController::class, 'scan'])->name('inventaires.scan');
        Route::delete('/inventaires/{inventory}/scans', [InventoryController::class, 'unscan'])->name('inventaires.scan.destroy');
        Route::post('/inventaires/{inventory}/comptes', [InventoryController::class, 'saveCount'])->name('inventaires.counts');
        Route::get('/inventaires/{inventory}/revue', [InventoryController::class, 'review'])->name('inventaires.review');
        Route::post('/inventaires/{inventory}/valider', [InventoryController::class, 'validateInventory'])->name('inventaires.validate');
        Route::patch('/inventaires/{inventory}/annuler', [InventoryController::class, 'cancel'])->name('inventaires.cancel');
    });

    // Clients : fiches communes à toutes les boutiques
    Route::middleware('can:ventes.vendre')->group(function () {
        Route::get('/clients', [CustomerController::class, 'index'])->name('clients.index');
        Route::get('/clients/recherche', [CustomerController::class, 'search'])->name('clients.search');
        Route::get('/clients/creer', [CustomerController::class, 'create'])->name('clients.create');
        Route::post('/clients', [CustomerController::class, 'store'])->name('clients.store');
        Route::get('/clients/{customer}', [CustomerController::class, 'show'])->name('clients.show');
        Route::get('/clients/{customer}/modifier', [CustomerController::class, 'edit'])->name('clients.edit');
        Route::put('/clients/{customer}', [CustomerController::class, 'update'])->name('clients.update');
        Route::middleware('role:patron')->group(function () {
            Route::patch('/clients/{customer}/archiver', [CustomerController::class, 'archive'])->name('clients.archive');
            Route::patch('/clients/{customer}/reactiver', [CustomerController::class, 'restore'])->name('clients.restore');
        });
    });

    // Ventes au comptant et trocs.
    Route::middleware('can:ventes.vendre')->group(function () {
        Route::get('/ventes', [SaleController::class, 'index'])->name('ventes.index');
        Route::get('/ventes/nouvelle', [SaleController::class, 'create'])->name('ventes.create');
        Route::get('/ventes/articles', [SaleController::class, 'lookup'])->name('ventes.lookup');
        Route::post('/ventes', [SaleController::class, 'store'])->name('ventes.store');
        Route::get('/trocs/nouveau', [TradeInController::class, 'create'])->name('trocs.create');
        Route::post('/trocs', [TradeInController::class, 'store'])->name('trocs.store');
        Route::get('/ventes/{sale}', [SaleController::class, 'show'])->name('ventes.show');
        Route::get('/ventes/{sale}/ticket', [ReceiptController::class, 'ticket'])->name('ventes.ticket');
        Route::get('/ventes/{sale}/pdf', [ReceiptController::class, 'pdf'])->name('ventes.pdf');
        Route::post('/ventes/{sale}/validation', [SaleWorkflowController::class, 'review'])->name('ventes.review');
        Route::patch('/ventes/{sale}/remise', [SaleWorkflowController::class, 'discount'])->name('ventes.discount');
        Route::patch('/ventes/{sale}/reprise', [SaleWorkflowController::class, 'tradePrice'])->name('ventes.trade-price');
        Route::post('/ventes/{sale}/encaissement', [SaleWorkflowController::class, 'collect'])->name('ventes.collect');
        Route::patch('/ventes/{sale}/abandon', [SaleWorkflowController::class, 'abandon'])->name('ventes.abandon');
        Route::patch('/ventes/{sale}/annulation', [SaleWorkflowController::class, 'cancel'])->name('ventes.cancel');
    });

    // Crédits : lire, encaisser et relancer avec ventes.vendre ; le reste est contrôlé par allowed() ou réservé ici.
    Route::middleware('can:ventes.vendre')->group(function () {
        Route::middleware('can:credits.creer')->group(function () {
            Route::get('/credits/nouveau', [CreditController::class, 'create'])->name('credits.create');
            Route::post('/credits', [CreditController::class, 'store'])->name('credits.store');
            Route::get('/clients/{customer}/credit', [CustomerIdentityController::class, 'status'])->name('clients.credit');
            Route::post('/clients/{customer}/pieces', [CustomerIdentityController::class, 'store'])->name('clients.pieces.store');
            Route::get('/pieces/{identity}/photo', [CustomerIdentityController::class, 'photo'])->name('pieces.photo');
            Route::get('/credits/{creditPlan}/contrat', [CreditDocumentController::class, 'contract'])->name('credits.contract');
            Route::get('/credits/{creditPlan}/contrat-signe/{index}', [CreditDocumentController::class, 'signedPhoto'])->whereNumber('index')->name('credits.signed-photo');
        });
        Route::get('/credits', [CreditController::class, 'index'])->name('credits.index');
        Route::get('/credits/{creditPlan}', [CreditController::class, 'show'])->name('credits.show');
        Route::get('/credits/{creditPlan}/modifier', [CreditController::class, 'edit'])->name('credits.edit');
        Route::patch('/credits/{creditPlan}', [CreditController::class, 'update'])->name('credits.update');
        Route::post('/credits/{creditPlan}/accord', [CreditWorkflowController::class, 'review'])->name('credits.review');
        Route::post('/credits/{creditPlan}/contrat-du-jour', [CreditWorkflowController::class, 'refresh'])->name('credits.refresh');
        Route::post('/credits/{creditPlan}/signature', [CreditWorkflowController::class, 'sign'])->name('credits.sign');
        Route::post('/credits/{creditPlan}/paiements', [CreditWorkflowController::class, 'pay'])->name('credits.pay');
        Route::patch('/credits/{creditPlan}/retractation', [CreditWorkflowController::class, 'withdraw'])->name('credits.withdraw');
        Route::post('/credits/{creditPlan}/mise-en-demeure', [CreditWorkflowController::class, 'notice'])->name('credits.notice');
        Route::get('/credits/{creditPlan}/attestation', [CreditDocumentController::class, 'settled'])->name('credits.settled');
        Route::scopeBindings()->group(function () {
            Route::patch('/credits/{creditPlan}/paiements/{creditPayment}/annulation', [CreditWorkflowController::class, 'cancelPayment'])->name('credits.payments.cancel');
            Route::get('/credits/{creditPlan}/paiements/{creditPayment}/ticket', [CreditDocumentController::class, 'ticket'])->name('credits.payments.ticket');
            Route::get('/credits/{creditPlan}/paiements/{creditPayment}/pdf', [CreditDocumentController::class, 'pdf'])->name('credits.payments.pdf');
            Route::patch('/credits/{creditPlan}/echeances/{installment}/penalite', [CreditWorkflowController::class, 'waive'])->name('credits.waive');
        });
    });

    // SAV : lecture et ouverture avec ventes.vendre ; décisions contrôlées par allowed() (sav.valider).
    Route::middleware('can:ventes.vendre')->group(function () {
        Route::get('/sav', [AfterSaleController::class, 'index'])->name('sav.index');
        Route::get('/sav/nouveau', [AfterSaleController::class, 'create'])->name('sav.create');
        Route::post('/sav', [AfterSaleController::class, 'store'])->name('sav.store');
        Route::get('/sav/{afterSale}', [AfterSaleController::class, 'show'])->name('sav.show');
        Route::get('/sav/{afterSale}/ticket', [AfterSaleController::class, 'ticket'])->name('sav.ticket');
        Route::get('/sav/{afterSale}/pdf', [AfterSaleController::class, 'pdf'])->name('sav.pdf');
        Route::post('/sav/{afterSale}/reparation', [AfterSaleController::class, 'startRepair'])->name('sav.repair.start');
        Route::post('/sav/{afterSale}/fin-reparation', [AfterSaleController::class, 'finishRepair'])->name('sav.repair.finish');
        Route::post('/sav/{afterSale}/echange', [AfterSaleController::class, 'exchange'])->name('sav.exchange');
        Route::post('/sav/{afterSale}/remboursement', [AfterSaleController::class, 'refund'])->name('sav.refund');
        Route::post('/sav/{afterSale}/refus', [AfterSaleController::class, 'refuse'])->name('sav.refuse');
    });

    // Caisse de la boutique consultée : droits contrôlés par le contrôleur (l'un des droits de caisse, puis allowed()).
    Route::get('/caisse', [CashController::class, 'index'])->name('caisse.index');
    Route::get('/caisse/comptage', [CashController::class, 'countForm'])->name('caisse.count');
    Route::post('/caisse/comptage', [CashController::class, 'count'])->name('caisse.count.store');
    Route::get('/caisse/clotures/{closing}', [CashController::class, 'show'])->name('caisse.closings.show');
    Route::get('/caisse/clotures/{closing}/verification', [CashController::class, 'reviewForm'])->name('caisse.review');
    Route::post('/caisse/clotures/{closing}/verification', [CashController::class, 'review'])->name('caisse.review.store');
    Route::post('/caisse/clotures/{closing}/cloture', [CashController::class, 'close'])->name('caisse.close');
    Route::get('/caisse/depense', [CashOperationController::class, 'expenseForm'])->name('caisse.expense');
    Route::post('/caisse/depense', [CashOperationController::class, 'expense'])->name('caisse.expense.store');
    Route::get('/caisse/coffre-vers-tiroir', [CashOperationController::class, 'safeMoveForm'])->name('caisse.safe-move');
    Route::post('/caisse/coffre-vers-tiroir', [CashOperationController::class, 'safeMove'])->name('caisse.safe-move.store');
    Route::get('/caisse/collecte', [CashOperationController::class, 'collectForm'])->name('caisse.collect');
    Route::post('/caisse/collecte', [CashOperationController::class, 'collect'])->name('caisse.collect.store');
    Route::get('/caisse/ajustement', [CashOperationController::class, 'adjustForm'])->name('caisse.adjust');
    Route::post('/caisse/ajustement', [CashOperationController::class, 'adjust'])->name('caisse.adjust.store');
    Route::get('/depenses/{expense}/approbation', [RecurringExpenseController::class, 'approveForm'])->name('depenses.approve');
    Route::post('/depenses/{expense}/approbation', [RecurringExpenseController::class, 'approve'])->name('depenses.approve.store');
    Route::post('/depenses/{expense}/saut', [RecurringExpenseController::class, 'skip'])->name('depenses.skip');

    // Transferts de stock entre boutiques.
    Route::middleware('can:transferts.valider')->group(function () {
        Route::get('/transferts', [StockTransferController::class, 'index'])->name('transferts.index');
        Route::get('/transferts/creer', [StockTransferController::class, 'create'])->name('transferts.create');
        Route::post('/transferts', [StockTransferController::class, 'store'])->name('transferts.store');
        Route::get('/transferts/imei', [StockTransferController::class, 'lookup'])->name('transferts.imei');
        Route::get('/transferts/{transfer}', [StockTransferController::class, 'show'])->name('transferts.show');
        Route::patch('/transferts/{transfer}/annuler', [StockTransferController::class, 'cancel'])->name('transferts.cancel');
        Route::get('/transferts/{transfer}/reception', [StockTransferController::class, 'receiveForm'])->name('transferts.reception.create');
        Route::post('/transferts/{transfer}/reception', [StockTransferController::class, 'receive'])->name('transferts.reception.store');
        Route::get('/transferts/{transfer}/reglement', [StockTransferController::class, 'settleForm'])->name('transferts.reglement.create');
        Route::post('/transferts/{transfer}/reglement', [StockTransferController::class, 'settle'])->name('transferts.reglement.store');
    });

    // Création d'un modèle ou d'un accessoire : le patron, ou depuis une facture (droit d'achat).
    Route::post('/catalogue/modeles', [PhoneModelController::class, 'store'])->name('modeles.store');
    Route::post('/catalogue/accessoires', [AccessoryController::class, 'store'])->name('accessoires.store');

    // Écrans réservés au patron.
    Route::middleware('role:patron')->group(function () {
        Route::get('/catalogue', [CatalogController::class, 'index'])->name('catalogue.index');
        Route::resource('catalogue/modeles', PhoneModelController::class)
            ->names('modeles')->parameters(['modeles' => 'phoneModel'])->only(['create', 'edit', 'update']);
        Route::patch('/catalogue/modeles/{phoneModel}/archiver', [PhoneModelController::class, 'archive'])->name('modeles.archive');
        Route::patch('/catalogue/modeles/{phoneModel}/reactiver', [PhoneModelController::class, 'restore'])->name('modeles.restore');
        Route::resource('catalogue/accessoires', AccessoryController::class)
            ->names('accessoires')->parameters(['accessoires' => 'accessory'])->only(['create', 'edit', 'update']);
        Route::patch('/catalogue/accessoires/{accessory}/archiver', [AccessoryController::class, 'archive'])->name('accessoires.archive');
        Route::patch('/catalogue/accessoires/{accessory}/reactiver', [AccessoryController::class, 'restore'])->name('accessoires.restore');

        Route::resource('boutiques', ShopController::class)
            ->parameters(['boutiques' => 'shop'])
            ->except(['show', 'destroy']);
        Route::patch('/boutiques/{shop}/archiver', [ShopController::class, 'archive'])->name('boutiques.archive');
        Route::patch('/boutiques/{shop}/reactiver', [ShopController::class, 'restore'])->name('boutiques.restore');

        Route::get('/boutiques/{shop}/depenses/creer', [RecurringExpenseController::class, 'create'])->name('boutiques.depenses.create');
        Route::post('/boutiques/{shop}/depenses', [RecurringExpenseController::class, 'store'])->name('boutiques.depenses.store');
        Route::get('/boutiques/{shop}/depenses/{expense}/modifier', [RecurringExpenseController::class, 'edit'])->name('boutiques.depenses.edit');
        Route::put('/boutiques/{shop}/depenses/{expense}', [RecurringExpenseController::class, 'update'])->name('boutiques.depenses.update');

        Route::resource('utilisateurs', UserController::class)
            ->parameters(['utilisateurs' => 'user'])
            ->except(['show', 'destroy']);
        Route::patch('/utilisateurs/{user}/activation', [UserController::class, 'toggle'])->name('utilisateurs.toggle');
        Route::get('/utilisateurs/{user}/droits', [UserPermissionController::class, 'edit'])->name('utilisateurs.droits.edit');
        Route::put('/utilisateurs/{user}/droits', [UserPermissionController::class, 'update'])->name('utilisateurs.droits.update');

        Route::get('/journal', [ActivityLogController::class, 'index'])->name('journal.index');
    });
});
