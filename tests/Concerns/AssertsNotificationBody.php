<?php

namespace Tests\Concerns;

use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Assert;

/**
 * P-211: what the person reads under the title of a notification.
 *
 * `assertNotified('Title')` matches the title only, so the whole text under it can become
 * "Щось не так" and the build stays green (found on P-205). This reads the notification
 * the screen sent and checks the body. The check is by fragments, not by the whole string:
 * it must turn red when the MEANING of the text is replaced, not whenever a comma is edited.
 *
 * It takes the notifications out of the mailbox, so call it once per notification, right
 * after the action, and instead of `assertNotified()` for the same notification.
 *
 * Filament 5.12 (03.12) moved them: a sent notification no longer waits in the SESSION but in
 * `NotificationMailbox`, and the Livewire component's `mount()` - which this used to call - now pulls
 * from it only on a real document GET (`Sec-Fetch-Dest: document`, not a Livewire request). Under a
 * test none of that holds, so `mount()` returned an empty collection and about thirty tests said «no
 * notification titled … was sent» about notifications that were sent. This reads the mailbox itself,
 * which is what the component does on that one path.
 */
trait AssertsNotificationBody
{
    /** @param  string  ...$fragments  every one must stand in the body */
    protected function assertNotificationBody(string $title, string ...$fragments): void
    {
        $sent = $this->sentNotification($title);

        $body = $sent->getBody();
        Assert::assertNotSame('', trim((string) $body), "The notification \"{$title}\" has no body.");
        Assert::assertNotEmpty($fragments, 'Name at least one fragment of the text that carries the decision.');
        foreach ($fragments as $fragment) {
            Assert::assertStringContainsString($fragment, (string) $body, "The body of \"{$title}\" lost: {$fragment}");
        }
    }

    /**
     * For a body that is an exception's own message passed through: the exception is the one home of the
     * words, the screen must show them unchanged. Pairs with a test that pins the exception's text.
     */
    protected function assertNotificationBodyIs(string $title, string $expected): void
    {
        $sent = $this->sentNotification($title);
        Assert::assertNotSame('', trim($expected), 'The expected text is empty: it would pass for a body that says nothing.');
        Assert::assertSame($expected, (string) $sent->getBody(), "The body of \"{$title}\" is not the words of the refusal.");
    }

    /**
     * Every notification the screen has sent since the last read, taken OUT of the mailbox - so a second
     * call sees only what was sent after the first one. That is the behaviour the old session-based reader
     * had, and the tests that count «what it told the person this time» rely on it.
     *
     * @return Collection<int, Notification>
     */
    protected function sentNotifications(): Collection
    {
        $mailbox = app(NotificationMailbox::class);
        $mailbox->flush();

        return Collection::make($mailbox->tryPull() ?? [])
            ->map(fn (array $notification): Notification => Notification::fromArray($notification))
            ->values();
    }

    /** The notification the screen sent under this title, taken out of the mailbox. */
    private function sentNotification(string $title): Notification
    {
        $sent = $this->sentNotifications()
            ->first(fn (Notification $notification): bool => $notification->getTitle() === $title);

        Assert::assertNotNull($sent, "No notification titled \"{$title}\" was sent.");

        return $sent;
    }
}
