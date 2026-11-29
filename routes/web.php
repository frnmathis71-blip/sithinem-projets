<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminSecurityController;
use App\Http\Controllers\ArchiveController;
use App\Http\Controllers\CheckoutPhoneVerificationController;
use App\Http\Controllers\DynamicMenuController;
use App\Http\Controllers\OrderPrintController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentSettingsController;
use App\Http\Controllers\PhoneVerificationController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\StaffOrderController;
use App\Http\Controllers\StoreController;
use App\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;

Route::view('/confidentialite', 'restaurant.legal.privacy')->name('privacy');
Route::view('/cgu', 'restaurant.legal.terms')->name('terms');
Route::get('/cgv', [SiteController::class, 'salesTerms'])->name('sales-terms');
Route::view('/cookies', 'restaurant.legal.cookies')->name('cookies');
Route::view('/mentions-legales', 'restaurant.legal.notice')->name('legal-notice');
Route::view('/allergenes', 'restaurant.legal.allergens')->name('allergens');
Route::post('/cookies', [SiteController::class, 'consent'])->middleware('throttle:20,1')->name('cookies.save');
Route::get('/sitemap.xml', [SiteController::class, 'sitemap'])->name('sitemap');
Route::get('/robots.txt', [SiteController::class, 'robots']);
Route::get('/contact', [SiteController::class, 'contact'])->name('contact');

Route::get('/', [StoreController::class, 'catalog'])->name('home');
Route::get('/menu', [StoreController::class, 'catalog'])->name('menu');
Route::get('/offres', [StoreController::class, 'catalog'])->name('offers');
Route::get('/menus', [DynamicMenuController::class, 'index'])->name('menus.index');
Route::get('/menus/{rule}', [DynamicMenuController::class, 'show'])->whereNumber('rule')->name('menus.show');
Route::get('/panier', [StoreController::class, 'cart'])->name('cart');
Route::post('/panier', [StoreController::class, 'updateCart'])->block()->middleware('throttle:60,1')->name('cart.update');
Route::get('/composer-mon-menu', [DynamicMenuController::class, 'builder'])->name('menus.builder');
Route::post('/composer-mon-menu', [DynamicMenuController::class, 'add'])->block()->middleware('throttle:60,1')->name('menus.add');
Route::post('/panier/proposition', [DynamicMenuController::class, 'proposal'])->block()->middleware('throttle:60,1')->name('menus.proposal');
Route::get('/creneaux', [StoreController::class, 'slots'])->middleware('throttle:120,1')->name('slots');
// Ordering is open to guests (first name, last name and phone). They get no online tracking:
// only a confirmation page, reachable from the browser session that placed the order.
Route::post('/commandes', [StoreController::class, 'place'])->block()->middleware('throttle:20,1')->name('orders.store');
// Customers verify their phone by SMS from the checkout form (with or without an account), to pay on site.
Route::post('/panier/telephone/envoi', [CheckoutPhoneVerificationController::class, 'send'])->block()->middleware('throttle:10,1')->name('checkout-phone.send');
Route::post('/panier/telephone', [CheckoutPhoneVerificationController::class, 'check'])->block()->middleware('throttle:20,1')->name('checkout-phone.check');
Route::get('/commande-confirmee/{order}', [StoreController::class, 'confirmation'])->middleware('throttle:60,1')->name('orders.confirmation');
// Online payment (SumUp hosted checkout), for the account or the guest session that placed the order.
Route::post('/commandes/{order}/paiement', [PaymentController::class, 'pay'])->block()->middleware('throttle:20,1')->name('orders.pay');
Route::get('/commandes/{order}/paiement/retour', [PaymentController::class, 'return'])->middleware('throttle:30,1')->name('orders.payment.return');
Route::get('/commandes/{order}/paiement/statut', [PaymentController::class, 'status'])->middleware('throttle:120,1')->name('orders.payment.status');
Route::middleware('auth')->group(function () {
    Route::get('/verifier-telephone', [PhoneVerificationController::class, 'show'])->name('phone.show');
    Route::post('/verifier-telephone/envoi', [PhoneVerificationController::class, 'send'])->block()->middleware('throttle:20,1')->name('phone.send');
    Route::post('/verifier-telephone', [PhoneVerificationController::class, 'check'])->block()->middleware('throttle:20,1')->name('phone.check');
    Route::get('/commande', [StoreController::class, 'cart'])->name('checkout');
    Route::get('/mes-commandes', [StoreController::class, 'orders'])->name('orders.index');
    Route::get('/suivi-commandes', [StoreController::class, 'liveOrders'])->middleware('throttle:120,1')->name('orders.live');
    Route::get('/mes-commandes/{order}', [StoreController::class, 'show'])->name('orders.show');
    Route::post('/mes-commandes/{order}/recommander', [StoreController::class, 'reorder'])->middleware('throttle:20,1')->name('orders.reorder');
    Route::get('/mes-commandes/{order}/suivi', [StoreController::class, 'tracking'])->middleware('throttle:60,1')->name('orders.tracking');
    Route::get('/mon-compte', [StoreController::class, 'account'])->name('account');
    Route::patch('/mon-compte', [StoreController::class, 'saveAccount'])->name('account.update');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', RequireAdmin::class])->group(function () {
    // Two-factor authentication of the administrator: the only admin page reachable before it is enabled.
    Route::middleware('password.confirm')->group(function () {
        Route::get('/securite', [AdminSecurityController::class, 'show'])->name('security');
        Route::post('/securite/activer', [AdminSecurityController::class, 'enable'])->name('security.enable');
        Route::post('/securite/confirmer', [AdminSecurityController::class, 'confirm'])->middleware('throttle:10,1')->name('security.confirm');
        Route::post('/securite/codes-de-secours', [AdminSecurityController::class, 'recoveryCodes'])->name('security.codes');
        Route::delete('/securite', [AdminSecurityController::class, 'disable'])->name('security.disable');
    });
    Route::get('/menus-personnalisables', [DynamicMenuController::class, 'admin'])->name('menu-rules');
    Route::get('/menus-personnalisables/nouveau', [DynamicMenuController::class, 'editRule'])->name('menu-rules.create');
    Route::get('/menus-personnalisables/{rule}', [DynamicMenuController::class, 'editRule'])->whereNumber('rule')->name('menu-rules.edit');
    Route::post('/menus-personnalisables/{rule?}', [DynamicMenuController::class, 'saveRule'])->whereNumber('rule')->name('menu-rules.save');
    Route::delete('/menus-personnalisables/{rule}', [DynamicMenuController::class, 'archiveRule'])->whereNumber('rule')->name('menu-rules.archive');
    Route::get('/menus-personnalisables/categories/{category}', [DynamicMenuController::class, 'editCategory'])->whereNumber('category')->name('menu-categories.edit');
    Route::post('/menus-personnalisables/categories/{category}', [DynamicMenuController::class, 'saveCategory'])->whereNumber('category')->name('menu-categories.save');
    Route::post('/menus-personnalisables/categories/{category}/deplacer', [DynamicMenuController::class, 'moveCategory'])->whereNumber('category')->name('menu-categories.move');
    Route::delete('/menus-personnalisables/categories/{category}', [DynamicMenuController::class, 'deleteCategory'])->whereNumber('category')->name('menu-categories.delete');
    Route::post('/menus-personnalisables/types/{type?}', [DynamicMenuController::class, 'saveType'])->whereNumber('type')->name('menu-types.save');
    Route::delete('/menus-personnalisables/types/{type}', [DynamicMenuController::class, 'deleteType'])->whereNumber('type')->name('menu-types.delete');
    Route::get('/archives', [ArchiveController::class, 'index'])->name('archives');
    Route::get('/archives/{kind}/{item}', [ArchiveController::class, 'show'])->whereIn('kind', ['product', 'offer', 'formula'])->whereNumber('item')->name('archives.show');
    Route::post('/archives/{kind}/{item}', [ArchiveController::class, 'restore'])->whereIn('kind', ['product', 'offer', 'formula'])->whereNumber('item')->name('archives.restore');

    Route::get('/', [AdminController::class, 'dashboard'])->name('dashboard');
    Route::get('/statistiques', [AdminController::class, 'dashboard'])->name('statistics');
    Route::get('/commandes', [AdminController::class, 'orders'])->name('orders');
    Route::get('/recherche', [AdminController::class, 'search'])->middleware('throttle:120,1')->name('search');
    Route::get('/commandes/flux', [AdminController::class, 'orderFeed'])->name('feed');
    Route::get('/commandes/nouvelle', [StaffOrderController::class, 'create'])->name('orders.create');
    // Quick telephone order: dishes, customer's name and pickup slot on one page, paid on site.
    Route::get('/commandes/telephone', [StaffOrderController::class, 'quick'])->name('orders.phone');
    Route::post('/commandes/telephone', [StaffOrderController::class, 'storeQuick'])->block()->middleware('throttle:30,1')->name('orders.phone.store');
    Route::post('/commandes', [StaffOrderController::class, 'store'])->block()->middleware('throttle:30,1')->name('orders.store');
    Route::get('/commandes/tickets', [OrderPrintController::class, 'today'])->name('orders.tickets');
    Route::post('/commandes/imprimer', [OrderPrintController::class, 'enqueue'])->name('orders.print');
    Route::post('/commandes/{order}/imprimer', [OrderPrintController::class, 'printOne'])->name('orders.print-one');
    Route::put('/impression/imprimante', [OrderPrintController::class, 'choosePrinter'])->name('printing.printer');
    Route::post('/impression/{job}/relancer', [OrderPrintController::class, 'retry'])->whereNumber('job')->name('printing.retry');
    Route::get('/commandes/{order}/ticket', [OrderPrintController::class, 'show'])->name('orders.ticket');
    Route::get('/commandes/{order}/ticket-laotien', [OrderPrintController::class, 'showLao'])->name('orders.ticket-lao');
    Route::get('/commandes/{order}', [StoreController::class, 'show'])->name('orders.show');
    Route::patch('/commandes/{order}/statut', [AdminController::class, 'status'])->name('orders.status');
    Route::post('/commandes/{order}/articles', [AdminController::class, 'addItem'])->name('orders.items.add');
    Route::delete('/commandes/{order}/articles/{item}', [AdminController::class, 'removeItem'])->whereNumber('item')->name('orders.items.remove');
    Route::patch('/commandes/{order}/retrait', [AdminController::class, 'reschedule'])->name('orders.reschedule');
    Route::get('/creneaux', [AdminController::class, 'slots'])->name('slots');
    Route::patch('/creneaux/service', [AdminController::class, 'closeService'])->name('slots.service');
    Route::patch('/creneaux/{slot}', [AdminController::class, 'saveSlot'])->name('slots.update');
    Route::patch('/parametres', [AdminController::class, 'settings'])->name('settings');
    Route::get('/calendrier', [AdminController::class, 'calendar'])->name('calendar');
    Route::get('/paiements', [PaymentSettingsController::class, 'index'])->name('payments');
    Route::patch('/paiements', [PaymentSettingsController::class, 'update'])->name('payments.update');
    Route::post('/paiements/tester', [PaymentSettingsController::class, 'test'])->middleware('throttle:10,1')->name('payments.test');
    Route::post('/paiements/{payment}/verifier', [PaymentSettingsController::class, 'recheck'])->middleware('throttle:30,1')->name('payments.recheck');
    Route::post('/remboursements/{refund}/relancer', [PaymentSettingsController::class, 'retryRefund'])->middleware('throttle:10,1')->name('refunds.retry');
    Route::get('/contact', [AdminController::class, 'contact'])->name('contact');
    Route::patch('/contact', [AdminController::class, 'saveContact'])->name('contact.update');
    Route::post('/horaires', [AdminController::class, 'saveHours'])->name('hours');
    Route::post('/calendrier/{date}/basculer', [AdminController::class, 'toggleDay'])->where('date', '[0-9]{4}-[0-9]{2}-[0-9]{2}')->name('calendar.toggle');
    Route::post('/exceptions', [AdminController::class, 'saveException'])->name('exceptions');
    Route::delete('/exceptions/{exception}', [AdminController::class, 'deleteException'])->name('exceptions.delete');
    Route::get('/categories', [AdminController::class, 'categories'])->name('categories');
    Route::get('/carte', [AdminController::class, 'card'])->name('card');
    Route::post('/carte/ordre', [AdminController::class, 'reorderProducts'])->name('card.reorder');
    Route::patch('/carte/{product}/disponibilite', [AdminController::class, 'productAvailability'])->whereNumber('product')->name('card.availability');
    Route::post('/categories', [AdminController::class, 'saveCategory'])->name('categories.save');
    Route::delete('/categories/{category}', [AdminController::class, 'deleteCategory'])->name('categories.delete');
    Route::post('/categories/onglets/{tab}/deplacer', [AdminController::class, 'moveTab'])->where('tab', 'offers|menus|[0-9]+')->name('tabs.move');
    Route::post('/categories/onglets/{tab}', [AdminController::class, 'placeTab'])->whereIn('tab', ['offers', 'menus'])->name('tabs.place');
    Route::get('/offres-promotionnelles/nouvelle', [PromotionController::class, 'edit'])->name('promotions.create');
    Route::get('/offres-promotionnelles/{promotion}', [PromotionController::class, 'edit'])->whereNumber('promotion')->name('promotions.edit');
    Route::post('/offres-promotionnelles/{promotion?}', [PromotionController::class, 'save'])->whereNumber('promotion')->name('promotions.save');
    Route::delete('/offres-promotionnelles/{promotion}', [PromotionController::class, 'delete'])->whereNumber('promotion')->name('promotions.delete');
    Route::get('/catalogue/{kind}', [AdminController::class, 'catalog'])->whereIn('kind', ['product', 'menu', 'offer'])->name('catalog');
    Route::get('/catalogue/{kind}/nouveau', [AdminController::class, 'editItem'])->whereIn('kind', ['product', 'menu', 'offer'])->name('catalog.create');
    Route::get('/catalogue/{kind}/{item}', [AdminController::class, 'editItem'])->whereIn('kind', ['product', 'menu', 'offer'])->name('catalog.edit');
    Route::post('/catalogue/{kind}/{item?}', [AdminController::class, 'saveItem'])->whereIn('kind', ['product', 'menu', 'offer'])->name('catalog.save');
    Route::delete('/catalogue/{kind}/{item}', [AdminController::class, 'archiveItem'])->whereIn('kind', ['product', 'menu', 'offer'])->name('catalog.archive');
    Route::post('/push', [PushController::class, 'store'])->name('push.store');
    Route::delete('/push', [PushController::class, 'destroy'])->name('push.destroy');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [StoreController::class, 'dashboard'])->name('dashboard');
});

require __DIR__.'/settings.php';
