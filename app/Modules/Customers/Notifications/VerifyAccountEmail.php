<?php

namespace App\Modules\Customers\Notifications;

use App\Modules\Customers\Models\CustomerAccount;
use App\Modules\Rental\Models\RentalShopSetting;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * P-423: the letter that confirms the address. The link is the framework's own signed URL with a term; the
 * letter holds no password. Sent at once (not queued), so the language is the one of the page.
 */
class VerifyAccountEmail extends Notification
{
    public const TERM_MINUTES = 60;

    public function __construct(string $locale)
    {
        $this->locale($locale);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public static function urlFor(CustomerAccount $account, string $locale): string
    {
        return URL::temporarySignedRoute(
            "prokat.{$locale}.account.verify",
            now()->addMinutes(self::TERM_MINUTES),
            ['id' => $account->getKey(), 'hash' => sha1($account->getEmailForVerification())],
        );
    }

    public function toMail(CustomerAccount $account): MailMessage
    {
        $l = $this->locale;
        $mail = (new MailMessage)
            ->subject(__('account.mail.verify.subject', [], $l))
            ->greeting(__('account.mail.greeting', ['name' => $account->name], $l))
            ->line(__('account.mail.verify.intro', [], $l))
            ->action(__('account.mail.verify.action', [], $l), self::urlFor($account, $l))
            ->line(__('account.mail.verify.term', ['minutes' => self::TERM_MINUTES], $l))
            ->line(__('account.mail.ignore', [], $l))
            ->salutation(__('account.mail.signature', [], $l));

        $sender = trim((string) RentalShopSetting::current()->sender_email);

        return $sender === '' ? $mail : $mail->from($sender, (string) config('mail.from.name'));
    }
}
