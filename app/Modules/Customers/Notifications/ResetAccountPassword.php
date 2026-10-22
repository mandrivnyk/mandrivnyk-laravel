<?php

namespace App\Modules\Customers\Notifications;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * P-423: the letter with the link to a new password. The token is the password broker's own (hashed in the
 * table, with a term); the letter never holds a password, only the link.
 */
class ResetAccountPassword extends Notification
{
    public function __construct(public readonly string $token, string $locale)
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
        $minutes = (int) config('auth.passwords.customer_accounts.expire');
        // The address ends with a slash (ADR 0006), the query after it.
        $url = route("prokat.{$l}.account.reset", ['token' => $this->token]).'/?email='.rawurlencode($account->getEmailForPasswordReset());

        $mail = (new MailMessage)
            ->subject(__('account.mail.reset.subject', [], $l))
            ->greeting(__('account.mail.greeting', ['name' => $account->name], $l))
            ->line(__('account.mail.reset.intro', [], $l))
            ->action(__('account.mail.reset.action', [], $l), $url)
            ->line(__('account.mail.reset.term', ['minutes' => $minutes], $l))
            ->line(__('account.mail.ignore', [], $l))
            ->salutation(__('account.mail.signature', [], $l));

        $sender = trim((string) RentalShopSetting::current()->sender_email);

        return $sender === '' ? $mail : $mail->from($sender, (string) config('mail.from.name'));
    }
}
