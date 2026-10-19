<?php

namespace App\Modules\Orders\Messaging;

use Illuminate\Support\Facades\Mail;

/**
 * P-376: the buyer's letter. Serves the buyer alone, and only when the buyer left an address (the e-mail of
 * the checkout is optional). Where the letter goes is the application's mailer (`MAIL_MAILER`): on development
 * it is `log`, which writes the letter to the log and sends nothing; the SMTP data live in `.env` only.
 */
final class MailChannel implements Channel
{
    public function name(): string
    {
        return 'пошта';
    }

    public function deliver(Notice $notice): bool
    {
        if ($notice->recipient !== Recipient::Customer) {
            return false;
        }

        $email = trim((string) $notice->order->customer?->email);
        if ($email === '') {
            return false;
        }

        Mail::to($email)->locale($notice->locale)->send(new CustomerLetter($notice));

        return true;
    }
}
