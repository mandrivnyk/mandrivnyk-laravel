<?php
// Скопіюйте маршрут у routes/web.php. Підключає лише демонстраційну сторінку.
use Illuminate\Support\Facades\Route;
Route::get('/demo/product', function () {
    $data = json_decode(file_get_contents(resource_path('demo/product.json')), true, 512, JSON_THROW_ON_ERROR);
    $data['initialStart'] = old('start_date', '');
    $data['initialEnd'] = old('end_date', '');
    return view('mandrivnyk-product.index', $data);
})->name('demo.product');
