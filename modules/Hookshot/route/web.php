<?php

use modules\Hookshot\Controllers\HookshotController;
use zFramework\Core\Route;

Route::pre('/hookshot')->group(function () {
    Route::get('/', [HookshotController::class, 'index'])->name('index');
    Route::any('/assets/{asset}', [HookshotController::class, 'asset'])->name('asset');
});
