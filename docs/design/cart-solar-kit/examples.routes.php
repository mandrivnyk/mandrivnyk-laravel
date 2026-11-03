<?php
// Додайте до routes/web.php. Для продакшну передавайте дані з власного сервісу кошика.
use Illuminate\Support\Facades\Route;
Route::get('/demo/cart-solar', function () {
    $data = json_decode(file_get_contents(resource_path('demo/cart.json')), true, 512, JSON_THROW_ON_ERROR);
    return view('mandrivnyk-cart-solar.index', $data);
})->name('demo.cart-solar');
