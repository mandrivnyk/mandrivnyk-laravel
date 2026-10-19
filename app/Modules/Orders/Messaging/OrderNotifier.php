<?php

namespace App\Modules\Orders\Messaging;

use App\Modules\Orders\Enums\OrderEventType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * P-376: the one place that sends. Given an order and the moment, it builds a {@see Notice} per recipient of
 * the moment ({@see OrderMoment::recipients()}) and hands each to every channel in `config('orders.channels')`;
 * a channel decides for itself whether the notice is its own. This class knows no channel by name, so a third
 * (SMS, say) is a class and a line in the config, and this file is not touched.
 *
 * It NEVER throws. The request of the storefront is already written and ADR 0010 says the checkout refuses
 * nothing, so a channel that fails (Telegram does not answer, the mail server is down) costs the order nothing.
 * What it leaves is a trace for the manager, who otherwise would not know he was not told: a `comment` event of
 * the order with no actor (the journal shows it as the site's, like the conclusion of a request), saying which
 * channel failed for whom. It names the CLASS of the exception and never its message: the message of a failed
 * HTTP call to Telegram may contain the address, and the token is in the address.
 *
 * P-382: the RESULT is a fact of its own, {@see NoticeLedger}: promised when the order is written, settled here for
 * every recipient as handed (the call did not throw), failed, or unserved. The `comment` above stays as the word for
 * the manager who opens the order; it is not the state and nothing counts it.
 *
 * A channel that is not configured (no token) is not a failure and leaves no trace: development and the tests
 * are in that state on purpose. If NO channel served a recipient the log says so once, with no data in it.
 *
 * The language of the notice is the language of the order (ADR 0009); an order with none recorded (a manager's
 * own, a migrated one) gets the default one.
 *
 * Deviation from legacy, named for the register of ADR 0014: legacy tied row 1 (the letter to the buyer) to the
 * Ukrainian storefront `/ua/*`, so a buyer on the Russian pages got nothing; here the letter goes in the language of
 * the order, both equal. `order.pay` is not carried over (the system has no payments), nor are the eleven
 * notifications legacy keeps switched off.
 */
final class OrderNotifier
{
    /** @return list<string> "channel:recipient" for every notice handed on, in the order done; for tests and the log */
    public function __invoke(Order $order, OrderMoment $moment): array
    {
        $done = [];

        try {
            $order->loadMissing('customer');
            $locale = self::localeOf($order);

            foreach ($moment->recipients() as $recipient) {
                $notice = new Notice($moment, $recipient, $order, $locale);
                $served = false;
                $threw = null;
                $servedBy = null;

                foreach ($this->channels() as $channel) {
                    try {
                        if ($channel->deliver($notice)) {
                            $served = true;
                            $servedBy ??= $channel->name();
                            $done[] = $channel->name().':'.$recipient->value;
                        }
                    } catch (Throwable $e) {
                        $threw ??= [$channel->name(), class_basename($e)];
                        $this->leaveTrace($order, $channel, $recipient, $e);
                    }
                }

                // P-382: the result is recorded for every recipient, the good one too. Only the CALL is known to have not
                // thrown; that is "handed", not "delivered".
                $this->record($order, $moment, $recipient, match (true) {
                    $threw !== null => [NoticeState::Failed, $threw[0], $threw[1]],
                    $served => [NoticeState::Handed, $servedBy, null],
                    default => [NoticeState::Unserved, null, null],
                });

                if (! $served && $recipient === Recipient::Manager) {
                    Log::warning('P-376: no channel told the manager of order '.$order->id.' (none configured).');
                }
            }
        } catch (Throwable $e) {
            Log::error('P-376: notifying about order '.$order->id.' failed: '.class_basename($e));
        }

        return $done;
    }

    public static function localeOf(Order $order): string
    {
        return self::known($order->locale);
    }

    /** A locale the storefront has, or the default one. */
    public static function known(?string $locale): string
    {
        return in_array($locale, array_keys((array) config('sites.locales')), true) ? (string) $locale : (string) config('sites.default_locale');
    }

    /** @return list<Channel> */
    private function channels(): array
    {
        return array_map(fn (string $class): Channel => app($class), (array) config('orders.channels'));
    }

    /** @param array{0: NoticeState, 1: ?string, 2: ?string} $result */
    private function record(Order $order, OrderMoment $moment, Recipient $recipient, array $result): void
    {
        try {
            NoticeLedger::settle($order, $moment, $recipient, $result[0], $result[1], $result[2]);
        } catch (Throwable $e) {
            // Left pending, which reads as "not tried": the honest side to err on. The log is the second trace.
            Log::error('P-382: the result of telling order '.$order->id.' was not recorded: '.class_basename($e));
        }
    }

    private function leaveTrace(Order $order, Channel $channel, Recipient $recipient, Throwable $e): void
    {
        $note = 'Не вдалося повідомити '.$recipient->word().' ('.$channel->name().'): '.class_basename($e).'. Заявку створено, повідомте вручну.';
        Log::warning('P-376: order '.$order->id.': '.$note);

        try {
            OrderEvent::create([
                'order_id' => $order->id,
                'type' => OrderEventType::Comment,
                'actor_id' => null,
                'note' => mb_substr($note, 0, 255),
                'occurred_at' => now(),
            ]);
        } catch (Throwable) {
            // The journal is the second trace; the log above is the first. Neither may fail the order.
        }
    }
}
