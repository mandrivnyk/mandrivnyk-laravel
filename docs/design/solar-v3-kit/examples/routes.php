<?php
// Copy this route into routes/web.php for preview. No production route is replaced.
use Illuminate\Support\Facades\Route;
Route::get('/solar-home-preview', function () {
    $data = json_decode(file_get_contents(resource_path('demo/home.json')), true, 512, JSON_THROW_ON_ERROR);
    foreach (['categories', 'products', 'kits', 'articles'] as $group) {
        foreach ($data[$group] as &$item) {
            if (!empty($item['image']) && !str_starts_with($item['image'], 'https://')) {
                $item['image'] = asset('vendor/mandrivnyk-home/' . $item['image']);
            }
        }
        unset($item);
    }
    return view('mandrivnyk-home.home', $data);
});
