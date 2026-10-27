<?php

namespace App\Modules\Suppliers\Sync;

/**
 * P-490: what the application actually wrote, beside what the dry run said it would. `plan` is the
 * preview's own report, built by the same code (P-489), so «different from the preview» is not a
 * thing that can happen quietly - the test subtracts one from the other and requires zero.
 */
class ApplyResult
{
    /** @param  array{stock: int, price: int, used: int, zeroed: int}  $written */
    public function __construct(
        public readonly PreviewReport $plan,
        public readonly array $written,
        public readonly int $runId,
        public readonly bool $ok = true,
        public readonly string $error = '',
    ) {}

    /** The difference between what was promised and what was done; every number must be zero. */
    public function drift(): array
    {
        return [
            'stock' => $this->written['stock'] - $this->plan->counters['skus_stock'],
            'price' => $this->written['price'] - $this->plan->counters['skus_price'],
            'used' => $this->written['used'] - $this->plan->counters['skus_used'],
            'zeroed' => $this->written['zeroed'] - $this->plan->counters['skus_zeroed'],
        ];
    }
}
