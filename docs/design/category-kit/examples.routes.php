<?php
// Merge into routes/web.php; do not duplicate imports. Local preview only.
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;

Route::get('/category-solar-preview', function (Request $request) {
    $data = json_decode(file_get_contents(resource_path('demo/mandrivnyk-category.json')), true, 512, JSON_THROW_ON_ERROR);
    $rules = [
        'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        'weight_min' => ['nullable', 'numeric', 'min:0', 'max:100'],
        'weight_max' => ['nullable', 'numeric', 'min:0', 'max:100'],
    ];
    foreach ($data['filters'] as $filter) {
        if ($filter['key'] === 'weight') continue;
        if ($filter['key'] === 'skirt') {
            $rules['skirt'] = ['nullable', Rule::in($filter['options'])];
        } else {
            $rules[$filter['key']] = ['sometimes', 'array'];
            $rules[$filter['key'].'.*'] = ['string', Rule::in($filter['options'])];
        }
    }
    $selected = $request->validate($rules);
    if (isset($selected['weight_min'], $selected['weight_max']) && $selected['weight_min'] > $selected['weight_max']) {
        return back()->withErrors(['weight_max' => 'Мінімальна вага не може перевищувати максимальну.'])->withInput();
    }
    $page = (int) ($selected['page'] ?? 1);
    unset($selected['page']);
    $data['selectedFilters'] = $selected;
    $data['links']['category'] = url('/category-solar-preview');
    foreach ($data['products'] as &$product) {
        $product['image'] = asset('vendor/mandrivnyk-category/'.$product['image']);
    }
    unset($product);
    $perPage = 2;
    $total = count($data['products']);
    $data['products'] = array_slice($data['products'], ($page - 1) * $perPage, $perPage);
    $data['nextPageUrl'] = $page * $perPage < $total ? $request->fullUrlWithQuery(['page' => $page + 1]) : null;
    // Demo preserves selected form values only. In production, apply these filters to your query.
    // Set $data['products'], $data['nextPageUrl'] from your filtered, paginated database query.
    return view('mandrivnyk-category.index', $data);
});
