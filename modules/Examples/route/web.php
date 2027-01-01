<?php

use modules\Examples\Controllers\ExamplesController;
use modules\Examples\Controllers\ShopController;
use zFramework\Core\Route;

# /demo and not /examples: XAMPP sends /examples to Tomcat.
Route::get('/demo', [ExamplesController::class, 'index'])->name('examples');
Route::get('/demo/pusher', [ExamplesController::class, 'pusher'])->name('pusher.examples');
Route::post('/demo/pusher/send', [ExamplesController::class, 'pusherSend'])->name('pusher.examples.send');
Route::get('/demo/push-notification', [ExamplesController::class, 'pushNotification'])->name('push-notification.examples');
Route::post('/demo/push-notification/send', [ExamplesController::class, 'pushNotificationSend'])->name('push-notification.examples.send');

# The shop. Its pages create tables, so they answer only while debug is on.
Route::get('/demo/slow-query', [ShopController::class, 'slowQuery'])->name('examples.slow-query');
Route::post('/demo/slow-query/fill', [ShopController::class, 'fill'])->name('examples.slow-query.fill');
Route::post('/demo/slow-query/search', [ShopController::class, 'search'])->name('examples.slow-query.search');
Route::post('/demo/slow-query/index', [ShopController::class, 'index'])->name('examples.slow-query.index');

Route::get('/demo/table', [ShopController::class, 'table'])->name('examples.table');
Route::post('/demo/table/{step}', [ShopController::class, 'tableStep'])->name('examples.table.step');

Route::get('/demo/order', [ShopController::class, 'order'])->name('examples.order');
Route::post('/demo/order', [ShopController::class, 'place'])->name('examples.order.place');
Route::get('/demo/order/{trace}', [ShopController::class, 'trace'])->name('examples.order.trace');

Route::get('/demo/invoices', [ShopController::class, 'invoices'])->name('examples.invoices');
Route::post('/demo/invoices', [ShopController::class, 'invoicesRun'])->name('examples.invoices.run');

Route::get('/demo/coupon', [ShopController::class, 'coupon'])->name('examples.coupon');
# Five tries in twenty seconds, then fifteen seconds of no.
Route::throttle(5, 20, block: 15)->group(function () {
    Route::post('/demo/coupon', [ShopController::class, 'couponTry'])->name('examples.coupon.try');
});

Route::post('/demo/clean', [ShopController::class, 'clean'])->name('examples.clean');
