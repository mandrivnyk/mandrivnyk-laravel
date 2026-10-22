<?php

namespace App\Modules\Customers\Notifications;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * P-427: somebody registered an address that already has a confirmed account. The form says nothing of it (it answers
 * as for a new address, so addresses cannot be asked one by one); this letter, to the address itself, says it: the
 * account exists, here is the way in and here is the way to a new password. Links only - never a password.
 */
class AccountAlreadyExists extends Notification
{
    public function __construct(string $locale)
    {
        $this->locale($locale);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(CustomerAccount $account): MailMessage
    {
        $l = $this->locale;
        // The addresses end with a slash (ADR 0006).
        $mail = (new MailMessage)
            ->subject(__('account.mail.exists.subject', [], $l))
            ->greeting(__('account.mail.greeting', ['name' => $account->name], $l))
            ->line(__('account.mail.exists.intro', [], $l))
            ->action(__('account.mail.exists.login', [], $l), route("prokat.{$l}.account.login").'/')
            ->line(__('account.mail.exists.forgot', ['url' => route("prokat.{$l}.account.forgot").'/'], $l))
            ->line(__('account.mail.ignore', [], $l))
            ->salutation(__('account.mail.signature', [], $l));

        $sender = trim((string) RentalShopSetting::current()->sender_email);

        return $sender === '' ? $mail : $mail->from($sender, (string) config('mail.from.name'));
    }
}
