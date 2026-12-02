<?php

use App\Http\Controllers\MidtransNotificationController;
use Illuminate\Support\Facades\Route;

Route::post('/midtrans/notification', MidtransNotificationController::class)->name('midtrans.notification');
