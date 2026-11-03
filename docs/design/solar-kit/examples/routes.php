<?php
// Add to routes/web.php for a local preview. Keep imports unique.
use Illuminate\Support\Facades\Route;
Route::get('/solar-preview', function () {
    $data = json_decode(file_get_contents(resource_path('demo/solar.json')), true, 512, JSON_THROW_ON_ERROR);
    foreach (['categories', 'products', 'kits', 'articles'] as $group) {
        foreach ($data[$group] as &$item) {
            $item['image'] = asset('vendor/mandrivnyk-solar/' . $item['image']);
        }
        unset($item);
    }
    return view('solar.home', $data);
});
