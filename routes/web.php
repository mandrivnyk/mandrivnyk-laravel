<?php

use App\Access\DevLogin\DevLoginPlace;
use App\Http\Controllers\DevLoginController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// P-247: a way in without a password exists only where both the database and the environment say dev.
// Elsewhere this route is not registered - `route:list` does not show it at all.
if (DevLoginPlace::here()) {
    Route::get('/dev-login', DevLoginController::class)->middleware('throttle:10,1')->name('dev-login');
}
