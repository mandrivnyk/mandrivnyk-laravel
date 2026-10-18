<?php

namespace App\Modules\Orders\Enums;

/** docs/architecture/order-schema.md, "orders": where the order came from. */
enum OrderChannel: string
{
    case Site = 'site';
    case Phone = 'phone';
    case WalkIn = 'walk_in';

    /** P-226: the words live with the list itself, not on a screen (P-221, P-223). */
    private const WORDS = [
        'site' => 'Сайт',
        'phone' => 'Телефон',
        'walk_in' => 'Особисто',
    ];

    /** The channels as the create form offers them: code => words. */
    public static function options(): array
    {
        return self::WORDS;
    }

    /** The words of a channel; a dash for none. */
    public static function labelOf(?self $channel): string
    {
        return $channel === null ? '—' : self::WORDS[$channel->value];
    }

    /**
     * P-342: the only channel whose order may have no person behind it - the visitor of the storefront is no user.
     * A method, not a constant named in the action: the action guesses no channel (P-221).
     */
    public function mayHaveNoActor(): bool
    {
        return $this === self::Site;
    }
}
