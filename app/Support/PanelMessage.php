<?php

namespace App\Support;

/**
 * P-680: an exception whose message must stay Ukrainian whatever the locale is (a test, a log and a journal read
 * it) and which a screen of the panel says in the panel's language.
 *
 * `$key` is the Ukrainian sentence with `:name` holes, exactly as `lang/admin/uk.json` keys it; the holes carry
 * what is data (an inventory number, a product name, a count) and are never translated.
 */
trait PanelMessage
{
    /** @param  array<string, string|int|float>  $replace */
    private function __construct(private readonly string $key, private readonly array $replace = [])
    {
        parent::__construct(__($key, $replace, 'uk'));
    }

    /** The sentence in the language of the panel, for a notification or a form error. */
    public function translated(): string
    {
        return __($this->key, $this->replace);
    }
}
