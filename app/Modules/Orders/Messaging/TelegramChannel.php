<?php

namespace App\Modules\Orders\Messaging;

use Illuminate\Support\Facades\Http;

/**
 * P-376: the manager's message, through the Bot API (`sendMessage`) on Laravel's own HTTP client - no library.
 *
 * The token and the chat are SECRETS: they are read from `config('services.telegram')`, which reads `.env`,
 * and nowhere else. The token is part of the address the request goes to, so an exception from the HTTP
 * client can carry it in its message; that is why nothing downstream ever prints the message of what this
 * class throws ({@see OrderNotifier} names the class of the exception and no more).
 *
 * Without a token and a chat id it is not configured and does nothing - which is the state of development
 * and of every test, and the reason nothing leaves the machine from them. It serves the manager alone.
 */
final class TelegramChannel implements Channel
{
    private const TIMEOUT_SECONDS = 5;

    public function name(): string
    {
        return 'Telegram';
    }

    public function deliver(Notice $notice): bool
    {
        if ($notice->recipient !== Recipient::Manager) {
            return false;
        }

        $token = (string) config('services.telegram.token');
        $chat = (string) config('services.telegram.chat_id');
        if ($token === '' || $chat === '') {
            return false;
        }

        Http::timeout(self::TIMEOUT_SECONDS)->post('https://api.telegram.org/bot'.$token.'/sendMessage', [
            'chat_id' => $chat,
            'text' => ManagerText::of($notice->order, $notice->locale),
        ])->throw();

        return true;
    }
}
