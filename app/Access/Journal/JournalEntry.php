<?php

namespace App\Access\Journal;

use Carbon\CarbonInterface;

/**
 * P-280: one line of the screen of journals, already in words. `url` is null when the subject has no
 * page to open or is gone (the catalogue journal deliberately outlives the product, P-279).
 */
final readonly class JournalEntry
{
    public function __construct(
        public string $source,
        public int $id,
        public ?CarbonInterface $when,
        public string $actor,
        public bool $actorKnown,
        public string $subject,
        public ?string $url,
        public string $text,
        public string $kind,
    ) {}
}
