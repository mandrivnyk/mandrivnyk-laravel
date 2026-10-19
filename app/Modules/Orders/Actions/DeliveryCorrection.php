<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Enums\DeliveryMethod;

/**
 * P-269: where the manager says an order of ours goes. A wrapper for the same reason as
 * {@see ChannelCorrection}: "leave the delivery alone" (no wrapper passed) and "it is not
 * recorded" (`method` is null) are two different answers.
 *
 * The fields kept follow the method, so a value typed and then hidden never reaches the row:
 * pickup keeps none, a branch of Nova Poshta keeps city, branch name and branch address, an
 * address delivery keeps city and address. No method keeps nothing (an empty method is
 * "not recorded", never pickup).
 */
final class DeliveryCorrection
{
    public const COLUMNS = ['delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_address'];

    /** P-368: the carrier's keys of a pick from the list; kept only with a branch of Nova Poshta. */
    public const REFS = ['delivery_city_ref', 'delivery_branch_ref'];

    /** Which columns each method carries. */
    private const KEPT = [
        'nova_poshta' => ['delivery_city', 'delivery_branch_name', 'delivery_branch_address', 'delivery_city_ref', 'delivery_branch_ref'],
        'address' => ['delivery_city', 'delivery_address'],
    ];

    public function __construct(
        public readonly ?DeliveryMethod $method = null,
        public readonly ?string $city = null,
        public readonly ?string $branchName = null,
        public readonly ?string $branchAddress = null,
        public readonly ?string $address = null,
        public readonly ?string $cityRef = null,
        public readonly ?string $branchRef = null,
    ) {}

    /** P-368: true when the caller says anything about the keys; a manager's hand edit does not, and then the keys follow the text. */
    public function saysRefs(): bool
    {
        return $this->cityRef !== null || $this->branchRef !== null;
    }

    /** @return array<string, ?string> every delivery column, the ones the method does not carry as null */
    public function columns(): array
    {
        $given = [
            'delivery_city' => $this->city,
            'delivery_branch_name' => $this->branchName,
            'delivery_branch_address' => $this->branchAddress,
            'delivery_address' => $this->address,
            'delivery_city_ref' => $this->cityRef,
            'delivery_branch_ref' => $this->branchRef,
        ];
        $kept = $this->method === null ? [] : (self::KEPT[$this->method->value] ?? []);

        $columns = ['delivery_method' => $this->method?->value];
        foreach ([...self::COLUMNS, ...self::REFS] as $column) {
            $value = in_array($column, $kept, true) ? trim((string) ($given[$column] ?? '')) : '';
            $columns[$column] = $value === '' ? null : $value;
        }

        return $columns;
    }
}
