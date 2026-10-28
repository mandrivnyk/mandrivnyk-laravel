<?php

namespace App\Modules\Delivery\NovaPoshta;

use RuntimeException;

/**
 * P-343: the directory could not be loaded. The message is one of a fixed few and never repeats anything
 * the carrier or the transport said: a log line made from it cannot carry the key (the key travels in the
 * body of the request, and an echo of it would be the carrier's, not ours - so nothing is echoed).
 */
final class LoadFailed extends RuntimeException
{
    public const REASONS = [
        'no_key' => 'The key of Nova Poshta is not set (services.nova_poshta.key).',
        'key_expired' => 'The carrier says the key has expired.',
        'transport' => 'The carrier did not answer.',
        'bad_answer' => 'The carrier answered with something that is not a list.',
        'empty' => 'The carrier gave no working branch; the directory was kept as it was.',
        'too_many_pages' => 'The carrier gave more pages than the limit; the directory was kept as it was.',
    ];

    /**
     * @param  array{stage?: string, cities?: int, branches?: int, page?: int}  $progress  P-358: how far the load had got when it failed (the
     *                                                                                     call that failed and the numbers read before it), for the command to say as numbers
     * @param  string  $detail  P-367: why a PAGE did not answer, finer than the reason - `timeout`, `connection`, `http_<code>` (`http_429` is the
     *                          service limiting us), `refused`, `not_a_list`. Of a fixed shape, never a word of what the carrier said.
     */
    public function __construct(public readonly string $reason, public readonly array $progress = [], public readonly string $detail = '')
    {
        parent::__construct(self::REASONS[$reason] ?? 'The directory was not loaded.');
    }
}
