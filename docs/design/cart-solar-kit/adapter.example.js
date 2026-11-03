// Не підключайте без заміни URL на власні маршрути.
// Підключається ПЕРЕД cart.js. У layout додайте <meta name="csrf-token" content="{{ csrf_token() }}">.
async function cartRequest(url, data) {
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!token) throw new Error('Відсутній CSRF-токен. Оновіть сторінку.');
    const response = await fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: {'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN': token},
        body: JSON.stringify(data)
    });
    const body = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(body.message || 'Не вдалося зберегти зміну. Спробуйте ще раз.');
    return body;
}
window.MandrivnykCartAdapter = {
    updateQuantity: payload => cartRequest('/your-cart/quantity', payload),
    updateDates: payload => cartRequest('/your-cart/dates', payload),
    remove: payload => cartRequest('/your-cart/remove', payload),
    restore: payload => cartRequest('/your-cart/restore', payload),
    share: payload => cartRequest('/your-cart/share', payload)
};
