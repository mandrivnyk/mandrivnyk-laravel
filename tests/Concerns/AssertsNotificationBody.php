<?php

namespace Tests\Concerns;

use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use PHPUnit\Framework\Assert;

/**
 * P-211: what the person reads under the title of a notification.
 *
 * `assertNotified('Title')` matches the title only, so the whole text under it can become
 * "Щось не так" and the build stays green (found on P-205). This reads the notification
 * the screen sent and checks the body. The check is by fragments, not by the whole string:
 * it must turn red when the MEANING of the text is replaced, not whenever a comma is edited.
 *
 * It takes the notifications out of the session, so call it once per notification, right
 * after the action, and instead of `assertNotified()` for the same notification.
 */
trait AssertsNotificationBody
{
    /** @param  string  ...$fragments  every one must stand in the body */
    protected function assertNotificationBody(string $title, string ...$fragments): void
    {
        $component = new Notifications;
        $component->mount();

        $sent = $component->notifications->first(fn (Notification $n): bool => $n->getTitle() === $title);
        Assert::assertNotNull($sent, "No notification titled \"{$title}\" was sent.");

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
        $component = new Notifications;
        $component->mount();

        $sent = $component->notifications->first(fn (Notification $n): bool => $n->getTitle() === $title);
        Assert::assertNotNull($sent, "No notification titled \"{$title}\" was sent.");
        Assert::assertNotSame('', trim($expected), 'The expected text is empty: it would pass for a body that says nothing.');
        Assert::assertSame($expected, (string) $sent->getBody(), "The body of \"{$title}\" is not the words of the refusal.");
    }
}
