<?php
// Copy this route into routes/web.php for a LOCAL visual demo only.
// Uses no database, no checkout mutation. Do not replace your existing routes.
use Illuminate\Support\Facades\Route;
Route::get('/cart-design', function () {
    $image = asset('vendor/mandrivnyk-cart/tent-placeholder.svg');
    $items = [
        ['id' => 'rental-1', 'type' => 'rental', 'name' => 'Намет Terra Incognita Alfa 2+1', 'variant' => 'Колір: хакі', 'image' => $image, 'selected' => true, 'quantity' => 2, 'max_quantity' => 10, 'price_minor' => 463000, 'deposit_cash_minor' => 310000, 'deposit_document_minor' => 155000, 'start_label' => '03.11.2026', 'end_label' => '28.12.2026', 'days' => 55, 'edit_url' => null],
        ['id' => 'purchase-1', 'type' => 'purchase', 'name' => 'Намет Terra Incognita Alfa 2', 'variant' => 'Колір: хакі', 'image' => $image, 'selected' => false, 'quantity' => 1, 'max_quantity' => 1, 'price_minor' => 310000],
        ['id' => 'purchase-2', 'type' => 'purchase', 'name' => 'Намет Terra Incognita Alfa 2', 'variant' => 'Новий · Хакі', 'image' => $image, 'selected' => false, 'quantity' => 2, 'max_quantity' => 10, 'price_minor' => 437100],
    ];
    $links = [
        'home' => url('/'), 'catalog' => url('/catalog'), 'search' => url('/search'), 'login' => url('/login'),
        // Replace with YOUR actual locale routes; labels alone do not translate the view.
        'uk' => url('/uk/cart'), 'ru' => url('/ru/cart'),
        'viber' => 'viber://chat?number=%2B380936624936',
        'telegram' => null, // Supply the actual public username URL; do not infer from telephone.
        'whatsapp' => 'https://wa.me/380936624936',
        'checkout' => null, // route('your.checkout.route') after implementing the server contract.
        'share' => null, // A server-created cart share URL, not the generic /cart address.
    ];
    return view('cart.index', compact('items', 'links'));
});
