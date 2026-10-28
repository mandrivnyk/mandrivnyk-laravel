<?php

namespace App\Modules\Orders\Messaging;

use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * P-376: the letter to the buyer, in the language of the order (ADR 0009). It is given the {@see Notice} and
 * takes from it only what the buyer may read: the name, the lines, the delivery. NOT the number (provisional
 * until the cutover: P-217, and P-342 for the same reason shows none on the page "done" - a letter is the
 * same promise, only longer-lived), and nothing of the park (ADR 0010: no "two left", no alternatives).
 * The view receives exactly these values; there is no order object in it to reach a number through.
 */
final class CustomerLetter extends Mailable
{
    public function __construct(private readonly Notice $notice) {}

    public function envelope(): Envelope
    {
        // P-388: the sender is the shop's address from the settings; `MAIL_FROM_ADDRESS` is only the fallback
        // for a shop whose settings row has none.
        $sender = trim((string) RentalShopSetting::current()->sender_email);

        return new Envelope(
            from: $sender === '' ? null : new Address($sender, (string) config('mail.from.name')),
            subject: __('order_mail.'.$this->notice->moment->value.'.subject', [], $this->notice->locale));
    }

    public function content(): Content
    {
        $locale = $this->notice->locale;

        return new Content(view: 'mail.order-customer', with: [
            'locale' => $locale,
            'moment' => $this->notice->moment->value,
            'name' => (string) $this->notice->order->customer?->name,
            'lines' => OrderSummary::lines($this->notice->order, $locale),
            'delivery' => OrderSummary::delivery($this->notice->order, $locale),
        ]);
    }
}
